<?php
declare(strict_types=1);
/** Disposable PHP/SQLite operational regressions. No live accounts, supplier messages or payments. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal};
use EclissiTests\Fixture;

$checks=[];
function opTest(string $name,callable $run):void {
    global $checks;
    try{$run();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function opAssert(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function opReport(Fixture $f,string $type='activity',?int $employee=null,string $role='owner1'):array {
    return $f->app->reports->report($f->actor($role),['type'=>$type,'from'=>$f->clock->date(),'to'=>$f->clock->date(),...($employee?['employee_id'=>$employee]:[])]);
}
function opAction(array $rows,string $action):array {
    $matching=array_values(array_filter($rows,static fn($r)=>$r['action']===$action));
    opAssert(count($matching)===1,'Expected exactly one '.$action.' in the report, found '.count($matching));
    return $matching[0];
}

opTest('Report staff options label ownership by the owner flag without renaming legacy administrator records',function(){
    $f=new Fixture();$rows=array_column($f->app->reports->options($f->actor('owner1'))['employees'],null,'id');
    foreach(['owner1','owner2']as $name)opAssert($rows[$f->users[$name]]['role_name']==='Business Owner','Owner appears under its legacy administrator role name');
    opAssert($rows[$f->users['admin']]['role_name']==='System Administrator','A non-owner legacy administrator was mislabeled as a Business Owner');
    opAssert($rows[$f->users['lead']]['role_name']==='Lead Operator','Lead Operator label changed');
    opAssert($rows[$f->users['cashier']]['role_name']==='Cashier','Cashier label changed');
});

opTest('Actual purchase requests, review, order placement and delivery appear with each executor',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;
    $item=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic purchasing audit stock','unit'=>'piece','expiry_mode'=>'none'])['id'];
    $supplier=$a->inventory->supplier($f->actor('lead'),['name'=>'Synthetic audit supplier'])['id'];
    $po=$a->purchasing->save($f->actor('lead'),['supplier_id'=>$supplier,'lines'=>[['inventory_id'=>$item,'quantity'=>'4','unit_cost'=>'12.50']],'submission_key'=>Crypto::token()]);
    foreach([['lead','submit'],['owner1','approve'],['lead','order']]as [$name,$action]){
        $saved=$db->record('inventory_purchase_orders',(int)$po['id']);
        $a->purchasing->transition($f->actor($name),['id'=>$po['id'],'version'=>$saved['record_version'],'action'=>$action]);
    }
    $saved=$db->record('inventory_purchase_orders',(int)$po['id']);$line=$db->one('SELECT id FROM inventory_purchase_order_lines WHERE purchase_order_id=?',[$po['id']]);
    $a->purchasing->receive($f->actor('owner2'),['id'=>$po['id'],'version'=>$saved['record_version'],'submission_key'=>Crypto::token(),'purchase_date'=>$f->clock->date(),'supplier_reference'=>'SYNTHETIC-DELIVERY','lines'=>[['order_line_id'=>$line['id'],'quantity'=>'4','no_expiry'=>true]]]);
    $all=opReport($f)['rows'];
    foreach(['draft_saved'=>'lead','submit'=>'lead','approve'=>'owner1','order'=>'lead','received'=>'owner2']as $action=>$actor){
        $row=opAction($all,'purchasing.'.$action);opAssert((int)$row['actor_id']===$f->users[$actor],'Wrong executor for '.$action);
        opAssert($row['target']==='purchase-order:'.$po['id'],'Wrong purchase record target');
    }
    $lead=opReport($f,'activity',$f->users['lead'])['rows'];
    foreach(['draft_saved','submit','order']as $action)opAction($lead,'purchasing.'.$action);
    opAssert(!array_filter($lead,static fn($r)=>in_array($r['action'],['purchasing.approve','purchasing.received'],true)),'Employee filter included another executor');
    $a->audit->verify();
});

opTest('Current menu, flavor and inventory-category actions appear in staff activity',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->inventory->category($f->actor('lead'),['name'=>'Synthetic supplies']);
    $a->catalog->category($owner,['name'=>'Synthetic menu section']);
    $a->catalog->flavor($owner,['name'=>'Synthetic audit flavor']);
    $a->catalog->saveMenu($owner,['name'=>'Synthetic audit tea','price'=>'35.00','section'=>'Drinks','category'=>'Synthetic tea','description'=>'Synthetic test only.','size_label'=>'12 oz']);
    $rows=opReport($f)['rows'];
    foreach(['category.saved','menu-category.saved','flavor.saved','catalog.menu_saved']as $action)opAction($rows,$action);
    $a->audit->verify();
});

opTest('Owner QR changes are reported without exposing the QR image or widening lead access',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');$qr=$a->paymentQr->view($owner);
    $a->paymentQr->save($owner,['recipient_name'=>'Synthetic owner label','version'=>$qr['version']]);
    $qr=$a->paymentQr->view($owner);$a->paymentQr->save($owner,['remove'=>true,'version'=>$qr['version']]);
    $rows=opReport($f)['rows'];opAction($rows,'payment_qr.updated');opAction($rows,'payment_qr.removed');
    opAssert(!str_contains(json_encode($rows,JSON_THROW_ON_ERROR),'image_base64'),'Report exposes image bytes');
    opAssert(!array_filter(opReport($f,'activity',null,'lead')['rows'],static fn($r)=>str_starts_with($r['action'],'payment_qr.')),'Owner configuration activity escaped its owner-only report scope');
    $a->audit->verify();
});

opTest('Individual completion and timed expiry are present in the dining activity section',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$db->insert('menu_items',['name'=>'Synthetic audit Unli','category'=>'Unli','price'=>44900,'is_unli'=>1,'stock_tracked'=>0]);
    $one=$db->insert('flavors',['name'=>'Synthetic Original']);$two=$db->insert('flavors',['name'=>'Synthetic Garlic']);$table=$db->insert('dining_tables',['table_number'=>1]);
    $o=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$menu,'quantity'=>2]],'table_id'=>$table,'first_flavors'=>[['flavor_id'=>$one,'pieces'=>6],['flavor_id'=>$two,'pieces'=>6]],'submission_key'=>Crypto::token()]);
    $saved=$db->record('customer_orders',(int)$o['id']);
    $a->pos->pay($f->actor('cashier'),['target'=>'order','id'=>$o['id'],'version'=>$saved['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$saved['total_amount']),'submission_key'=>Crypto::token()]);
    $sid=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$o['id']])['id'];$f->registerDiners($sid,'Private synthetic diner');
    foreach(['in_progress','ready']as $status){$b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$a->sessions->updateInitial($f->actor('kitchen'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status]);}
    $s=$db->record('dining_sessions',$sid);$ids=$f->dinerIds($sid);$a->sessions->handoffDiners($f->actor('kitchen'),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>$ids,'handoff_confirmed'=>true]);
    $d=$db->record('dining_diners',$ids[0]);$a->sessions->endDiner($f->actor('cashier'),['id'=>$d['id'],'version'=>$d['record_version'],'confirmed'=>true]);
    $f->clock->advance(7201);$a->sessions->expire();
    $report=opReport($f,'session');$sections=array_column($report['sections'],null,'title');$rows=$sections['Kitchen and service activity']['rows'];
    opAssert((int)opAction($rows,'diner.ended')['actor_id']===$f->users['cashier'],'Completion executor is missing');
    $expired=opAction($rows,'diner.expired');opAssert($expired['actor_id']===null&&$expired['actor_name']==='System','Automatic expiry should be System');
    opAssert(!str_contains(json_encode($report,JSON_THROW_ON_ERROR),'Private synthetic diner'),'Diner display names entered the operational report');
    $filtered=opReport($f,'session',$f->users['cashier']);$sections=array_column($filtered['sections'],null,'title');$rows=$sections['Kitchen and service activity']['rows'];opAction($rows,'diner.ended');
    opAssert(!array_filter($rows,static fn($r)=>$r['action']==='diner.expired'),'Staff filter includes a System expiry');
    $a->audit->verify();
});

foreach(['2026-12-05 00:00:01','2026-12-05 07:59:59','2026-12-05 08:00:00']as $localTime)opTest('Seven-day expiry warning uses the Manila date at '.$localTime,function()use($localTime){
    $f=new Fixture();$f->clock->time=(new DateTimeImmutable($localTime,new DateTimeZone('Asia/Manila')))->getTimestamp();$a=$f->app;
    $item=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic date-boundary stock','unit'=>'piece','expiry_mode'=>'required'])['id'];
    foreach(['2026-12-05'=>'1','2026-12-12'=>'2','2026-12-13'=>'4']as $date=>$quantity)$a->inventory->receive($f->actor('lead'),['inventory_id'=>$item,'quantity'=>$quantity,'expires_on'=>$date,'submission_key'=>Crypto::token()]);
    $rows=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id');$stock=$rows[$item];
    opAssert((int)$stock['expiring_stock']===30000,'Expected today + day 7 = 3 pieces; got '.((int)$stock['expiring_stock']/10000));
    opAssert((int)$stock['usable_stock']===70000&&(int)$stock['expired_stock']===0,'Warning calculation changed usable stock');
    $f->clock->time=(new DateTimeImmutable('2026-12-06 00:00:01',new DateTimeZone('Asia/Manila')))->getTimestamp();
    $rows=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id');$stock=$rows[$item];
    opAssert((int)$stock['expiring_stock']===60000&&(int)$stock['expired_stock']===10000,'Next Manila date did not move both expiry boundaries correctly');
});

$root=dirname(__DIR__);$hashes=[];
foreach(['app/Modules/OperationalReports.php','app/Modules/InventoryLots.php','tests/operations-v078.php']as $file)$hashes[$file]=hash_file('sha256',$root.'/'.$file);
$result=['generated_at'=>gmdate('c'),'passed'=>count(array_filter($checks,static fn($r)=>$r['pass'])),'failed'=>count(array_filter($checks,static fn($r)=>!$r['pass'])),'scope'=>'Real PHP services and disposable SQLite database, synthetic data only. No browser layout, live payment, email or supplier delivery assertion.','sha256'=>$hashes,'checks'=>$checks];
$output=getenv('ECIPOMS_OPERATIONS_QA_OUTPUT')?:$root.'/docs/qa/v0.7.8/operations-php-results.json';
if(!is_dir(dirname($output)))mkdir(dirname($output),0777,true);
file_put_contents($output,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$result['passed'],'failed'=>$result['failed'],'output'=>$output],JSON_THROW_ON_ERROR)."\n";
exit($result['failed']?1:0);
