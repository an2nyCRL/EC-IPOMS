<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal,Problem};
use Eclissi\Modules\TableService;
use EclissiTests\Fixture;
$checks=[];$failed=0;
function tsTest(string $name,callable $test):void {global $checks,$failed;try{$test();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$failed++;$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";}}
function tsEq(mixed $a,mixed $b):void {if($a!==$b)throw new RuntimeException(json_encode(['actual'=>$a,'expected'=>$b]));}
function tsTrue(bool $v,string $message='Assertion failed'):void {if(!$v)throw new RuntimeException($message);}
function tsDeny(callable $fn,string $code='FORBIDDEN'):void {try{$fn();}catch(Problem $e){tsEq($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
function tsFixture():array {
    $f=new Fixture();$a=$f->app;$db=$a->db;$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $regular=$db->insert('menu_items',['name'=>'Synthetic 12oz drink','category'=>'Drinks','price'=>8000,'is_unli'=>0,'stock_tracked'=>0]);
    $unli=$db->insert('menu_items',['name'=>'Synthetic Unli wings','category'=>'Unli','price'=>44900,'is_unli'=>1,'stock_tracked'=>0]);
    $flavor=$db->insert('flavors',['name'=>'Synthetic original']);
    $secondFlavor=$db->insert('flavors',['name'=>'Synthetic garlic']);
    $table=$db->insert('dining_tables',['table_number'=>1]);
    return [$f,$regular,$unli,$flavor,$table,$secondFlavor];
}
function tsOrder(Fixture $f,int $menu,int $table,?int $visit=null,array $first=[]):array {
    $d=['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'table_id'=>$table,'submission_key'=>Crypto::token(),'first_flavors'=>$first];if($visit)$d['visit_id']=$visit;
    return [...$f->app->pos->create($f->actor('cashier'),$d),'request'=>$d];
}
function tsPay(Fixture $f,int $id):array {
    $r=$f->app->db->record('customer_orders',$id);
    $d=['target'=>'order','id'=>$id,'version'=>$r['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$r['total_amount']),'submission_key'=>Crypto::token()];
    return [...$f->app->pos->pay($f->actor('cashier'),$d),'request'=>$d];
}
function tsTicketFinish(Fixture $f,int $order):void {
    foreach(['preparing','ready','served']as $status){$k=$f->app->db->one('SELECT * FROM kitchen_order_tickets WHERE order_id=?',[$order]);$f->app->tableService->kitchenStatus($f->actor($status==='served'?'cashier':'kitchen'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>$status]);}
}
function tsClose(Fixture $f,int $table):array {
    $v=$f->app->db->one('SELECT * FROM table_visits WHERE active_table_id=?',[$table]);
    return $f->app->tableService->close($f->actor('cashier'),['id'=>$v['id'],'version'=>$v['record_version'],'confirmed'=>true]);
}
function tsStartUnli(Fixture $f,int $order):int {
    $db=$f->app->db;$sid=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$order])['id'];$f->registerDiners($sid);
    foreach(['in_progress','ready']as $status){$b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$f->app->sessions->updateInitial($f->actor('kitchen'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status]);}
    $s=$db->record('dining_sessions',$sid);$f->app->sessions->handoffDiners($f->actor('kitchen'),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>$f->dinerIds($sid),'handoff_confirmed'=>true]);return $sid;
}

tsTest('Regular order opens one visit and unpaid orders block table release',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$order=tsOrder($f,$regular,$table);
    $v=$a->tableService->orderContext($order['id']);tsEq((int)$v['table_id'],$table);tsEq($a->db->record('dining_tables',$table)['status'],'occupied');
    tsDeny(fn()=>tsClose($f,$table),'TABLE_UNPAID');tsEq($a->db->record('table_visits',(int)$v['id'])['status'],'open');
});
tsTest('Order replay and payment replay do not duplicate visits or kitchen tickets',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$order=tsOrder($f,$regular,$table);
    tsEq($a->pos->create($f->actor('cashier'),$order['request'])['replayed'],true);
    $paid=tsPay($f,$order['id']);tsEq($a->pos->pay($f->actor('cashier'),$paid['request'])['replayed'],true);
    foreach(['customer_orders','table_visits','table_visit_orders','kitchen_order_tickets','payments']as $t)tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$t)['n'],1);
    $wrong=$paid['request'];$wrong['amount']='81.00';tsDeny(fn()=>$a->pos->pay($f->actor('cashier'),$wrong),'IDEMPOTENCY_CONFLICT');$a->audit->verify();
});
tsTest('Regular kitchen must complete before release; actual operators are audited',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$order=tsOrder($f,$regular,$table);tsPay($f,$order['id']);tsDeny(fn()=>tsClose($f,$table),'FOOD_PENDING');
    $k=$a->db->one('SELECT * FROM kitchen_order_tickets');
    tsDeny(fn()=>$a->tableService->kitchenStatus($f->actor('cashier'),['id'=>$k['id'],'version'=>1,'status'=>'preparing']));
    tsDeny(fn()=>$a->tableService->kitchenStatus($f->actor('kitchen'),['id'=>$k['id'],'version'=>1,'status'=>'served']),'KITCHEN_STATE');
    tsTicketFinish($f,$order['id']);$k=$a->db->record('kitchen_order_tickets',(int)$k['id']);tsEq((int)$k['updated_by'],$f->users['cashier']);
    $audit=$a->db->one("SELECT * FROM audit_events WHERE action='kitchen.ready'");tsEq((int)$audit['actor_id'],$f->users['kitchen']);
    tsClose($f,$table);tsEq($a->db->record('dining_tables',$table)['status'],'available');$a->audit->verify();
});
tsTest('Cancelled unpaid order can release a regular table without deleting history',function(){
    [$f,$regular,,,$table]=tsFixture();$order=tsOrder($f,$regular,$table);$a=$f->app;
    $a->pos->cancel($f->actor('lead'),['id'=>$order['id'],'version'=>1,'reason'=>'Synthetic customer left','confirm'=>true]);
    tsClose($f,$table);tsEq($a->db->record('customer_orders',$order['id'])['status'],'cancelled');tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM table_visit_orders')['n'],1);
});
tsTest('Stale visit rejects a new order after the table has been reused',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$first=tsOrder($f,$regular,$table);$old=$a->tableService->orderContext($first['id']);tsPay($f,$first['id']);tsTicketFinish($f,$first['id']);tsClose($f,$table);
    $new=tsOrder($f,$regular,$table);$current=$a->tableService->orderContext($new['id']);tsTrue($current['id']!==$old['id']);
    $count=(int)$a->db->one('SELECT COUNT(*) AS n FROM customer_orders')['n'];tsDeny(fn()=>tsOrder($f,$regular,$table,(int)$old['id']),'TABLE_CHANGED');tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM customer_orders')['n'],$count);
});
tsTest('Preselected first flavors transfer atomically when the order is paid',function(){
    [$f,,$unli,$flavor,$table,$secondFlavor]=tsFixture();$a=$f->app;$order=tsOrder($f,$unli,$table,null,[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);
    tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM initial_batches')['n'],0);$paid=tsPay($f,$order['id']);
    $b=$a->db->one('SELECT * FROM initial_batches');$fs=$a->db->rows('SELECT flavor_id,pieces FROM initial_batch_flavors ORDER BY flavor_id');tsEq($fs,[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);tsEq(array_sum(array_column($fs,'pieces')),6);tsEq($b['status'],'pending_kitchen');
    $s=$a->db->record('dining_sessions',(int)$b['session_id']);tsEq($s['start_time'],null);tsEq($s['deadline'],null);
    $a->pos->pay($f->actor('cashier'),$paid['request']);tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM initial_batch_flavors')['n'],2);
});
tsTest('Invalid first flavors roll back orders and unavailable flavors roll back payment',function(){
    [$f,,$unli,$flavor,$table,$secondFlavor]=tsFixture();$a=$f->app;
    tsDeny(fn()=>tsOrder($f,$unli,$table,null,[['flavor_id'=>$flavor,'pieces'=>5]]),'FLAVOR_PIECES');tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM customer_orders')['n'],0);
    $o=tsOrder($f,$unli,$table,null,[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);$a->db->update('flavors',$flavor,['status'=>'unavailable']);
    tsDeny(fn()=>tsPay($f,$o['id']),'UNAVAILABLE');tsEq($a->db->record('customer_orders',$o['id'])['status'],'pending');tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM payments')['n'],0);tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM dining_sessions')['n'],0);
});
tsTest('Add-on orders share the same visit without resetting existing Unli timers',function(){
    [$f,$regular,$unli,$flavor,$table,$secondFlavor]=tsFixture();$a=$f->app;$o=tsOrder($f,$unli,$table,null,[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);tsPay($f,$o['id']);$sid=tsStartUnli($f,$o['id']);
    $before=$a->db->record('dining_sessions',$sid);$diners=$a->db->rows('SELECT * FROM dining_diners WHERE session_id=?',[$sid]);$original=$a->db->record('customer_orders',$o['id']);$visit=$a->tableService->orderContext($o['id']);$f->clock->advance(600);
    $addon=tsOrder($f,$regular,$table,(int)$visit['id']);tsPay($f,$addon['id']);tsEq((int)$a->tableService->orderContext($addon['id'])['id'],(int)$visit['id']);
    $after=$a->db->record('dining_sessions',$sid);foreach(['start_time','deadline','end_time','participants']as $field)tsEq($after[$field],$before[$field]);tsEq($a->db->rows('SELECT * FROM dining_diners WHERE session_id=?',[$sid]),$diners);tsEq($a->db->record('customer_orders',$o['id']),$original);
    $late=tsOrder($f,$unli,$table,(int)$visit['id'],[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);tsPay($f,$late['id']);tsEq((int)$a->db->one('SELECT COUNT(*) AS n FROM dining_sessions')['n'],2);tsEq($a->db->record('dining_sessions',$sid)['deadline'],$before['deadline']);
});
tsTest('Kitchen role can process service but cannot see financial values or collect payments',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$o=tsOrder($f,$regular,$table);tsPay($f,$o['id']);$kitchen=$f->actor('kitchen');
    $tables=$a->tableService->list($kitchen);tsEq($tables['can_order'],false);tsTrue(!array_key_exists('paid_total',$tables['tables'][0]));tsTrue(!array_key_exists('total_amount',$tables['tables'][0]['orders'][0]));
    tsEq((int)$tables['tables'][0]['orders'][0]['service_hold'],0);
    $a->db->update('customer_orders',$o['id'],['service_hold'=>1]);
    foreach(['cashier','kitchen']as $who)tsEq((int)$a->tableService->list($f->actor($who))['tables'][0]['orders'][0]['service_hold'],1);
    $queue=$a->tableService->kitchen($kitchen);$json=json_encode($queue);foreach(['unit_price','line_total','total_amount','tax_json','billing_profile','amount_paid']as $key)tsTrue(!str_contains($json,'"'.$key.'"'),'Financial field leaked: '.$key);
    tsDeny(fn()=>$a->pos->create($kitchen,$o['request']));tsDeny(fn()=>$a->pos->history($kitchen));tsDeny(fn()=>$a->tableService->close($kitchen,['id'=>1,'version'=>1,'confirmed'=>true]));
});
tsTest('Table release ends expired diners while retaining original start and deadline',function(){
    [$f,,$unli,$flavor,$table,$secondFlavor]=tsFixture();$a=$f->app;$o=tsOrder($f,$unli,$table,null,[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$secondFlavor,'pieces'=>3]]);tsPay($f,$o['id']);$sid=tsStartUnli($f,$o['id']);
    $before=$a->db->one('SELECT * FROM dining_diners WHERE session_id=?',[$sid]);tsDeny(fn()=>tsClose($f,$table),'SESSION_ACTIVE');$f->clock->advance(7201);tsClose($f,$table);
    $after=$a->db->record('dining_diners',(int)$before['id']);tsEq($after['status'],'ended');tsEq($after['start_time'],$before['start_time']);tsEq($after['deadline'],$before['deadline']);tsEq($after['end_time'],$before['deadline']);
});
tsTest('Repeated close does not duplicate release activity or change original records',function(){
    [$f,$regular,,,$table]=tsFixture();$a=$f->app;$o=tsOrder($f,$regular,$table);tsPay($f,$o['id']);tsTicketFinish($f,$o['id']);$v=$a->tableService->orderContext($o['id']);
    $d=['id'=>$v['id'],'version'=>$v['record_version'],'confirmed'=>true];$a->tableService->close($f->actor('cashier'),$d);$before=$a->db->record('table_visits',(int)$v['id']);
    tsEq($a->tableService->close($f->actor('cashier'),$d)['replayed'],true);tsEq($a->db->record('table_visits',(int)$v['id']),$before);tsEq((int)$a->db->one("SELECT COUNT(*) AS n FROM audit_events WHERE action='table_visit.closed'")['n'],1);
});
tsTest('QR settings reject role forgery, invalid image type and stale updates',function(){
    [$f]=tsFixture();$a=$f->app;$owner=$f->actor('owner1');$png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aMn0AAAAASUVORK5CYII=';
    tsEq([$a->paymentQr->view($f->actor('cashier'))['configured'],$a->paymentQr->view($f->actor('cashier'))['source']],[true,'bundled']);
    $d=['recipient_name'=>'Synthetic payee','image'=>['name'=>'synthetic-test-only.png','data_url'=>$png],'version'=>0];
    tsDeny(fn()=>$a->paymentQr->save([...$f->actor('lead'),'is_owner'=>1],$d));
    tsDeny(fn()=>$a->paymentQr->save($owner,[...$d,'image'=>['name'=>'spoof.jpg','data_url'=>str_replace('image/png','image/jpeg',$png)]]),'RECEIPT_IMAGE');
    $a->paymentQr->save($owner,$d);$r=$a->paymentQr->view($f->actor('cashier'));tsEq($r['configured'],true);tsEq($r['image_data_url'],$png);tsEq($r['version'],1);
    $a->paymentQr->save($owner,['recipient_name'=>'Synthetic renamed payee','version'=>1]);tsEq($a->paymentQr->view($owner)['image_data_url'],$png);tsEq($a->paymentQr->view($owner)['version'],2);
    tsDeny(fn()=>$a->paymentQr->save($owner,['recipient_name'=>'Stale label','version'=>1]),'STALE_RECORD');tsDeny(fn()=>$a->paymentQr->view($f->actor('kitchen')));
    $stale=[...$owner,'factor_at'=>gmdate('Y-m-d H:i:s',$f->clock->timestamp()-301)];tsDeny(fn()=>$a->paymentQr->save($stale,['remove'=>true,'version'=>2]),'REAUTH_REQUIRED');
    $a->paymentQr->save($owner,['remove'=>true,'version'=>2]);tsEq($a->paymentQr->view($owner)['configured'],false);$a->audit->verify();
});

$result=['suite'=>'v0.7 table service, initial flavors, kitchen permissions and QR settings','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Native PHP/PDO SQLite with synthetic menus, staff, payments and a one-pixel test image. No live QR or external payment is verified; MySQL concurrent transactions require separate validation.','checks'=>$checks];
file_put_contents(__DIR__.'/table-service-v070-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode($result,JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
