<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Crypto,Decimal,Problem};
use EclissiTests\Fixture;

$checks=[];
function upTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function upEq(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException(json_encode(['actual'=>$actual,'expected'=>$expected]));}
function upTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function upDeny(callable $fn,string $code):Problem {
    try{$fn();}catch(Problem $e){upEq($e->type,$code);return $e;}
    throw new RuntimeException('Expected '.$code);
}
function upFixture():array {
    $f=new Fixture();$a=$f->app;$db=$a->db;
    $a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$db->insert('menu_items',['name'=>'Synthetic Unli package','category'=>'Unli','price'=>44900,'is_unli'=>1,'stock_tracked'=>0]);
    $flavors=[];foreach(['Original','Garlic','Spicy']as $name)$flavors[]=$db->insert('flavors',['name'=>'Synthetic '.$name]);
    $table=$db->insert('dining_tables',['table_number'=>1]);
    return [$f,$menu,$flavors,$table];
}
function upChoices(array $ids,array $pieces=[3,3]):array {
    $out=[];foreach($pieces as $i=>$n)$out[]=['flavor_id'=>$ids[$i],'pieces'=>$n];return $out;
}
function upOrder(Fixture $f,int $menu,int $table,array $choices=[],int $people=1):array {
    $request=['items'=>[['menu_item_id'=>$menu,'quantity'=>$people]],'table_id'=>$table,'first_flavors'=>$choices,'submission_key'=>Crypto::token()];
    return [...$f->app->pos->create($f->actor('cashier'),$request),'request'=>$request];
}
function upPayment(Fixture $f,int $order):array {
    $row=$f->app->db->record('customer_orders',$order);
    return ['target'=>'order','id'=>$order,'version'=>$row['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$row['total_amount']),'submission_key'=>Crypto::token()];
}
function upPay(Fixture $f,int $order):array {return $f->app->pos->pay($f->actor('cashier'),upPayment($f,$order));}
function upBatch(Fixture $f,int $order):array {return $f->app->db->one('SELECT b.* FROM initial_batches b JOIN dining_sessions s ON s.id=b.session_id WHERE s.order_id=?',[$order]);}
function upActivate(Fixture $f,int $order):int {
    $b=upBatch($f,$order);$sid=(int)$b['session_id'];$f->registerDiners($sid);
    foreach(['in_progress','ready']as $status){$b=upBatch($f,$order);$f->app->sessions->updateInitial($f->actor('kitchen'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status]);}
    $s=$f->app->db->record('dining_sessions',$sid);
    $f->app->sessions->handoffDiners($f->actor('kitchen'),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>$f->dinerIds($sid),'handoff_confirmed'=>true]);
    return $sid;
}
function upActive(int $people=1):array {
    [$f,$menu,$flavors,$table]=upFixture();$o=upOrder($f,$menu,$table,upChoices($flavors,[3*$people,3*$people]),$people);upPay($f,$o['id']);
    return [$f,upActivate($f,$o['id']),$flavors,$o['id']];
}
function upRefill(Fixture $f,int $sid,array $choices,?array $ids=null):array {
    return ['session_id'=>$sid,'diner_ids'=>$ids??$f->dinerIds($sid),'flavors'=>$choices,'submission_key'=>Crypto::token()];
}

upTest('One diner selects two three-piece flavors and payment queues them once',function(){
    [$f,$menu,$flavors,$table]=upFixture();$a=$f->app;$choices=upChoices($flavors);$o=upOrder($f,$menu,$table,$choices);
    upEq($a->tableService->plan($o['id'])['first_flavors'],$choices);
    $request=upPayment($f,$o['id']);$a->pos->pay($f->actor('cashier'),$request);$batch=upBatch($f,$o['id']);
    upEq((int)$batch['expected_pieces'],6);upEq($batch['status'],'pending_kitchen');
    $saved=$a->db->rows('SELECT flavor_id,pieces FROM initial_batch_flavors WHERE batch_id=? ORDER BY flavor_id',[$batch['id']]);upEq($saved,$choices);
    upEq($a->pos->pay($f->actor('cashier'),$request)['replayed'],true);upEq((int)$a->db->one('SELECT COUNT(*) AS n FROM initial_batch_flavors')['n'],2);$a->audit->verify();
});
upTest('Four plus two pieces is rejected atomically when saving a new order',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$before=$a->db->one('SELECT COUNT(*) AS n FROM audit_events');
    upDeny(fn()=>upOrder($f,$menu,$table,upChoices($ids,[4,2])),'FLAVOR_PORTIONS');
    foreach(['customer_orders','order_items','table_visits','order_service_plans']as $t)upEq((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$t)['n'],0);
    upEq($a->db->one('SELECT COUNT(*) AS n FROM audit_events'),$before);
});
upTest('A single diner cannot receive both first-serving portions in one flavor',function(){
    [$f,$menu,$ids,$table]=upFixture();upDeny(fn()=>upOrder($f,$menu,$table,upChoices($ids,[6])),'FLAVOR_DINER_LIMIT');
});
upTest('Incomplete first serving is rejected even when its individual portion is valid',function(){
    [$f,$menu,$ids,$table]=upFixture();upDeny(fn()=>upOrder($f,$menu,$table,upChoices($ids,[3])),'FLAVOR_PIECES');
});
upTest('Group totals allow a shared flavor across diners without double portions per diner',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$choices=upChoices($ids,[6,3,3]);$o=upOrder($f,$menu,$table,$choices,2);upPay($f,$o['id']);
    upEq($a->tableService->plan($o['id'])['first_flavors'],$choices);upEq((int)upBatch($f,$o['id'])['expected_pieces'],12);
});
upTest('A group cannot assign more portions of one flavor than it has paid diners',function(){
    [$f,$menu,$ids,$table]=upFixture();upDeny(fn()=>upOrder($f,$menu,$table,upChoices($ids,[9,3]),2),'FLAVOR_DINER_LIMIT');
});
upTest('Repeated flavor entries and malformed piece values cannot bypass the portion rule',function(){
    [$f,$menu,$ids,$table]=upFixture();
    upDeny(fn()=>upOrder($f,$menu,$table,[['flavor_id'=>$ids[0],'pieces'=>3],['flavor_id'=>$ids[0],'pieces'=>3]]),'FLAVORS');
    upDeny(fn()=>upOrder($f,$menu,$table,[['flavor_id'=>$ids[0],'pieces'=>3.0],['flavor_id'=>$ids[1],'pieces'=>3]]),'INPUT');
    upDeny(fn()=>upOrder($f,$menu,$table,['unexpected'=>['flavor_id'=>$ids[0],'pieces'=>6]]),'FLAVORS');
});
upTest('Unavailable flavors remain rejected before sale or first-serving revision',function(){
    [$f,$menu,$ids,$table]=upFixture();$f->app->db->update('flavors',$ids[1],['status'=>'unavailable']);
    upDeny(fn()=>upOrder($f,$menu,$table,upChoices($ids)),'UNAVAILABLE');
});
upTest('Kitchen edits enforce three-piece portions and preserve the original batch on failure',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$o=upOrder($f,$menu,$table,upChoices($ids));upPay($f,$o['id']);$b=upBatch($f,$o['id']);
    $before=$a->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=?',[$b['id']]);
    upDeny(fn()=>$a->sessions->setInitialFlavors($f->actor('kitchen'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>upChoices($ids,[4,2])]),'FLAVOR_PORTIONS');
    upEq($a->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=?',[$b['id']]),$before);upEq(upBatch($f,$o['id']),$b);
    $a->sessions->setInitialFlavors($f->actor('kitchen'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>upChoices([$ids[0],$ids[2]])]);
    upEq(array_column($a->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=? ORDER BY flavor_id',[$b['id']]),'pieces'),[3,3]);
});
upTest('Order and batch writes retain their existing role boundaries',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$o=upOrder($f,$menu,$table,upChoices($ids));
    upDeny(fn()=>$a->tableService->savePlan($f->actor('kitchen'),['order_id'=>$o['id'],'version'=>1,'first_flavors'=>upChoices($ids)]),'FORBIDDEN');
    upPay($f,$o['id']);$b=upBatch($f,$o['id']);$forged=[...$f->actor('admin'),'is_owner'=>1,'role'=>'owner'];
    upDeny(fn()=>$a->sessions->setInitialFlavors($forged,['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>upChoices($ids)]),'FORBIDDEN');
});
upTest('An old unpaid four-plus-two plan requires review before payment without partial records',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$o=upOrder($f,$menu,$table,upChoices($ids));$plan=$a->db->one('SELECT * FROM order_service_plans WHERE order_id=?',[$o['id']]);
    $historical=upChoices($ids,[4,2]);$a->db->update('order_service_plans',(int)$plan['id'],['first_flavors_json'=>Crypto::canonical($historical)]);
    $error=upDeny(fn()=>upPay($f,$o['id']),'FIRST_FLAVORS_REVIEW');upEq($error->status,409);upTrue(str_contains($error->getMessage(),'before payment'));
    upEq($a->tableService->plan($o['id'])['first_flavors'],$historical);upEq($a->db->record('customer_orders',$o['id'])['status'],'pending');
    foreach(['payments','dining_sessions','initial_batches']as $t)upEq((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$t)['n'],0);
    $row=$a->db->record('customer_orders',$o['id']);$a->tableService->savePlan($f->actor('cashier'),['order_id'=>$o['id'],'version'=>$row['record_version'],'first_flavors'=>upChoices($ids)]);
    upPay($f,$o['id']);upEq($a->db->record('customer_orders',$o['id'])['status'],'paid');
});
upTest('Historical paid first servings retain their pieces and can finish without rewriting history',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$o=upOrder($f,$menu,$table,[]);upPay($f,$o['id']);$b=upBatch($f,$o['id']);
    $a->db->insert('initial_batch_flavors',['batch_id'=>$b['id'],'flavor_id'=>$ids[0],'pieces'=>6]);$before=$a->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=?',[$b['id']]);
    $sid=upActivate($f,$o['id']);upEq($a->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=?',[$b['id']]),$before);
    $s=$a->db->record('dining_sessions',$sid);upEq(strtotime($s['deadline'])-strtotime($s['start_time']),7200);
    $served=upBatch($f,$o['id']);upDeny(fn()=>$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$b['id'],'version'=>$served['record_version'],'flavors'=>upChoices($ids)]),'BATCH_STATE');
});
upTest('Large paid groups have the same portion limits in order and kitchen editing',function(){
    [$f,$menu,$ids,$table]=upFixture();$a=$f->app;$choices=upChoices($ids,[1200,1200]);$o=upOrder($f,$menu,$table,$choices,400);upPay($f,$o['id']);$b=upBatch($f,$o['id']);
    $a->sessions->setInitialFlavors($f->actor('kitchen'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>$choices]);
    upEq(array_sum(array_column($a->db->rows('SELECT pieces FROM initial_batch_flavors WHERE batch_id=?',[$b['id']]),'pieces')),2400);
});
upTest('A single three-piece wing refill is allowed and replay creates no second request',function(){
    [$f,$sid,$ids]=upActive();$a=$f->app;$d=upRefill($f,$sid,upChoices($ids,[3]));$r=$a->sessions->logRefill($f->actor('cashier'),$d);
    upEq($r['quantity'],3);upEq($a->sessions->logRefill($f->actor('cashier'),$d)['replayed'],true);upEq((int)$a->db->one('SELECT COUNT(*) AS n FROM refill_requests')['n'],1);
    $audit=$a->db->one("SELECT * FROM audit_events WHERE action='refill.created'");upEq((int)$audit['actor_id'],$f->users['cashier']);
});
upTest('Two selected refill flavors automatically correspond to six pieces for one diner',function(){
    [$f,$sid,$ids]=upActive();$a=$f->app;$r=$a->sessions->logRefill($f->actor('kitchen'),upRefill($f,$sid,upChoices($ids)));
    upEq($r['quantity'],6);upEq(array_column($a->db->rows('SELECT pieces FROM refill_flavors WHERE refill_id=?',[$r['id']]),'pieces'),[3,3]);
});
upTest('New refills reject non-portions, duplicate flavor portions and a third flavor for one diner',function(){
    [$f,$sid,$ids]=upActive();$a=$f->app;
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[4]))),'FLAVOR_PORTIONS');
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[6]))),'FLAVOR_DINER_LIMIT');
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[3,3,3]))),'REFILL_PORTION_LIMIT');
    upEq((int)$a->db->one('SELECT COUNT(*) AS n FROM refill_requests')['n'],0);
});
upTest('Refill limits use only the selected diners rather than the whole group',function(){
    [$f,$sid,$ids]=upActive(3);$a=$f->app;$one=[$f->dinerIds($sid)[0]];
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[6]),$one)),'FLAVOR_DINER_LIMIT');
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[3,3,3]),$one)),'REFILL_PORTION_LIMIT');
    $r=$a->sessions->logRefill($f->actor('cashier'),upRefill($f,$sid,upChoices($ids,[6,3])));upEq($r['quantity'],9);
});
upTest('Expired or held diners cannot use valid portions to bypass service eligibility',function(){
    [$f,$sid,$ids,$order]=upActive();$a=$f->app;$d=upRefill($f,$sid,upChoices($ids,[3]));
    $a->db->update('customer_orders',$order,['service_hold'=>1]);upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),$d),'SESSION_ENDED');
    $a->db->update('customer_orders',$order,['service_hold'=>0]);$f->clock->advance(7201);upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),$d),'DINER_ENDED');
});
upTest('Accepted historical four-piece refills retain exact replay and finish normally',function(){
    [$f,$sid,$ids]=upActive();$a=$f->app;$actor=$f->actor('cashier');$d=upRefill($f,$sid,upChoices($ids,[4]));
    $hash=hash('sha256',Crypto::canonical(['session'=>$sid,'flavors'=>$d['flavors'],'actor'=>(int)$actor['id'],'diner_ids'=>$d['diner_ids']]));
    $rid=$a->db->insert('refill_requests',['session_id'=>$sid,'staff_id'=>$actor['id'],'refill_number'=>1,'submission_key'=>$d['submission_key'],'submission_hash'=>$hash,'created_at'=>$f->clock->now()]);
    $a->db->insert('refill_flavors',['refill_id'=>$rid,'flavor_id'=>$ids[0],'pieces'=>4]);$a->db->insert('refill_service_details',['refill_id'=>$rid,'service_kind'=>'wings','quantity'=>4,'portion_label'=>'wing pieces']);
    $before=$a->db->rows('SELECT * FROM refill_flavors WHERE refill_id=?',[$rid]);upEq($a->sessions->logRefill($actor,$d)['replayed'],true);
    foreach(['in_progress','completed']as $status){$r=$a->db->record('refill_requests',$rid);$a->sessions->updateRefill($f->actor('kitchen'),['id'=>$rid,'version'=>$r['record_version'],'status'=>$status]);}
    upEq($a->db->rows('SELECT * FROM refill_flavors WHERE refill_id=?',[$rid]),$before);upEq($a->db->record('refill_requests',$rid)['status'],'completed');
    $f->clock->advance(7201);upEq($a->sessions->logRefill($f->actor('cashier'),$d)['replayed'],true);
    upDeny(fn()=>$a->sessions->logRefill($f->actor('cashier'),[...$d,'flavors'=>upChoices($ids,[3])]),'IDEMPOTENCY_CONFLICT');
});

$failed=count(array_filter($checks,static fn($r)=>!$r['pass']));
$files=['app/Modules/UnliPortions.php','app/Modules/TableService.php','app/Modules/Sessions.php','tests/unli-portions-v072.php'];
$source=[];foreach($files as $file)$source[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$result=['suite'=>'v0.7.2 Unli wing portions and historical continuity','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual services with native PHP/PDO SQLite synthetic fixtures. No installed database, browser, live payment or MySQL concurrency was exercised.','source_sha256'=>$source,'checks'=>$checks];
file_put_contents(__DIR__.'/unli-portions-v072-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$result['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
