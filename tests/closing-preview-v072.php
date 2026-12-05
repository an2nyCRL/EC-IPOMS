<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Crypto,Decimal,Problem};
use EclissiTests\Fixture;

$checks=[];
function cpTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function cpEq(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException(json_encode(['actual'=>$actual,'expected'=>$expected]));}
function cpTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function cpDeny(callable $fn,string $type):void {
    try{$fn();}catch(Problem $e){cpEq($e->type,$type);return;}
    throw new RuntimeException('Expected '.$type);
}
function cpSetup():array {
    $f=new Fixture();$d=$f->app->reports->open($f->actor('lead'),['opening_float'=>'100.00']);return [$f,$d['id']];
}
function cpClose(Fixture $f,array $preview,string $who='owner1'):array {
    return $f->app->reports->close($f->actor($who),['day_id'=>$preview['current_day']['id'],'version'=>$preview['current_day']['record_version'],
        'confirm'=>true,'counted_cash'=>Decimal::format($preview['expected_cash']),'variance_reason'=>'','snapshot_hash'=>$preview['snapshot_hash']]);
}
function cpPaidMeal(Fixture $f):void {
    $a=$f->app;$id=$a->db->insert('menu_items',['name'=>'Synthetic closing check meal','category'=>'Test','price'=>5000,'is_unli'=>0]);
    $order=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$id,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $paid=$a->pos->pay($f->actor('cashier'),['target'=>'order','id'=>$order['id'],'version'=>1,'method'=>'cash','amount'=>'50.00','submission_key'=>Crypto::token()]);
    $a->pos->invoice($f->actor('cashier'),$paid['payment_id']);
    foreach(['preparing','ready','served']as $status){$k=$a->db->one('SELECT * FROM kitchen_order_tickets WHERE order_id=?',[$order['id']]);$a->tableService->kitchenStatus($f->actor($status==='served'?'cashier':'kitchen'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>$status]);}
}

cpTest('Open preview exposes current workflow metadata without mutating the business day or audit',function(){
    [$f,$id]=cpSetup();$a=$f->app;$before=$a->db->record('business_days',$id);$audit=$a->db->rows('SELECT * FROM audit_events');
    $preview=$a->reports->previewClose($f->actor('lead'),$id);
    cpEq($preview['current_day'],['id'=>$id,'business_date'=>$before['business_date'],'status'=>'open','record_version'=>1,'closed_at'=>null]);
    cpEq($preview['day'],$before);cpEq($preview['snapshot_hash'],hash('sha256',Crypto::canonical($preview['entries'])));
    cpEq($a->db->record('business_days',$id),$before);cpEq($a->db->rows('SELECT * FROM audit_events'),$audit);
});
cpTest('A second operator sees closed state even when their cached list and historical day say open',function(){
    [$f,$id]=cpSetup();$a=$f->app;$cached=$a->reports->days($f->actor('lead'))['items'][0];$oldPreview=$a->reports->previewClose($f->actor('lead'),$id);
    cpEq($cached['status'],'open');$f->clock->advance(30);cpClose($f,$oldPreview,'owner1');
    $row=$a->db->record('business_days',$id);$saved=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);$fresh=$a->reports->previewClose($f->actor('lead'),$id);
    cpEq($cached['status'],'open');cpEq($fresh['day']['status'],'open');cpEq($fresh['current_day'],['id'=>$id,'business_date'=>$row['business_date'],'status'=>'closed','record_version'=>2,'closed_at'=>$row['closed_at']]);
    cpEq($fresh['day'],$saved['day']);cpEq($fresh['snapshot_hash'],$saved['snapshot_hash']);cpEq($fresh['entries'],$saved['entries']);
    unset($fresh['current_day']);cpEq($fresh,$saved);cpTrue(!array_key_exists('current_day',$saved),'Current workflow metadata was saved inside historical figures.');
    cpEq($a->db->record('business_days',$id),$row);cpEq(hash('sha256',$row['snapshot_json']),$row['snapshot_digest']);$a->audit->verify();
});
cpTest('Refreshing a closed preview never changes its stored snapshot, report log or integrity hashes',function(){
    [$f,$id]=cpSetup();$a=$f->app;cpPaidMeal($f);cpClose($f,$a->reports->previewClose($f->actor('lead'),$id));
    $before=$a->db->record('business_days',$id);$logs=$a->db->rows('SELECT * FROM report_logs');$audit=$a->db->rows('SELECT * FROM audit_events');
    $first=$a->reports->previewClose($f->actor('lead'),$id);$f->clock->advance(90);$again=$a->reports->previewClose($f->actor('owner1'),$id);
    cpEq($again,$first);cpEq($a->db->record('business_days',$id),$before);cpEq($a->db->rows('SELECT * FROM report_logs'),$logs);cpEq($a->db->rows('SELECT * FROM audit_events'),$audit);
    cpEq($first['expected_cash'],15000);cpEq($first['snapshot_hash'],hash('sha256',Crypto::canonical($first['entries'])));
});
cpTest('A ledger change still rejects a stale close and requires refreshed figures',function(){
    [$f,$id]=cpSetup();$a=$f->app;$old=$a->reports->previewClose($f->actor('lead'),$id);cpPaidMeal($f);
    cpDeny(fn()=>cpClose($f,$old,'lead'),'STALE_REPORT');$day=$a->db->record('business_days',$id);cpEq($day['status'],'open');cpEq($day['snapshot_json'],null);cpEq($day['snapshot_digest'],null);
    $fresh=$a->reports->previewClose($f->actor('lead'),$id);cpEq($fresh['current_day']['status'],'open');cpEq($fresh['current_day']['record_version'],1);cpTrue($fresh['snapshot_hash']!==$old['snapshot_hash']);cpEq($fresh['expected_cash'],15000);
    cpClose($f,$fresh,'lead');cpEq($a->reports->previewClose($f->actor('owner1'),$id)['current_day']['status'],'closed');
});
cpTest('A stale operator cannot close the same day twice or rewrite its snapshot',function(){
    [$f,$id]=cpSetup();$a=$f->app;$old=$a->reports->previewClose($f->actor('lead'),$id);cpClose($f,$old,'owner1');$before=$a->db->record('business_days',$id);
    cpDeny(fn()=>cpClose($f,$old,'lead'),'STALE_RECORD');$fresh=$a->reports->previewClose($f->actor('lead'),$id);cpDeny(fn()=>cpClose($f,$fresh,'lead'),'DAY_CLOSED');
    cpEq($a->db->record('business_days',$id),$before);cpEq((int)$a->db->one('SELECT COUNT(*) AS n FROM report_logs')['n'],1);
});
cpTest('Current metadata does not bypass stored snapshot integrity or report authorization',function(){
    [$f,$id]=cpSetup();$a=$f->app;cpClose($f,$a->reports->previewClose($f->actor('lead'),$id));$day=$a->db->record('business_days',$id);
    foreach(['cashier','kitchen']as $who)cpDeny(fn()=>$a->reports->previewClose($f->actor($who),$id),'FORBIDDEN');
    $a->db->update('business_days',$id,['snapshot_json'=>$day['snapshot_json'].' ']);cpDeny(fn()=>$a->reports->previewClose($f->actor('lead'),$id),'REPORT_INTEGRITY');
    cpEq($a->db->record('business_days',$id)['snapshot_digest'],$day['snapshot_digest']);
});

$failed=count(array_filter($checks,static fn($r)=>!$r['pass']));$source=[];
foreach(['app/Modules/Reports.php','tests/closing-preview-v072.php']as $file)$source[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$result=['suite'=>'v0.7.2 current closing-preview state and immutable history','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual services and sequential two-operator scenarios with PHP/PDO SQLite fixtures. This is not a concurrent MySQL or deployed-host test.','source_sha256'=>$source,'checks'=>$checks];
file_put_contents(__DIR__.'/closing-preview-v072-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$result['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
