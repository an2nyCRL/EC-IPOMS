<?php
declare(strict_types=1);
/** R01/R10/R11/R14/R17 regression checks. Synthetic SQL fixtures, not live cafe data. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Problem};
use EclissiTests\Fixture;
$results=[];
function checkFix(string $name,callable $fn):void {
    global $results;
    try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function sameFix(mixed $value,mixed $expected):void {if($value!==$expected)throw new RuntimeException(json_encode(['expected'=>$expected,'actual'=>$value]));}
function errorFix(callable $fn,string $code):void {try{$fn();}catch(Problem $e){sameFix($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
$f=new Fixture();$a=$f->app;$db=$a->db;$now=$f->clock->now();
$day=$a->reports->open($f->actor('owner1'),['opening_float'=>'1000.00'])['id'];
$table=$db->insert('dining_tables',['table_number'=>1]);
$flavor=$db->insert('flavors',['name'=>'Regression Garlic']);
function orderFixture(Fixture $f,int $day,int $number):int {
    return $f->app->db->insert('customer_orders',['cashier_id'=>$f->users['cashier'],'business_day_id'=>$day,'status'=>'paid','subtotal'=>29900,'total_amount'=>29900,'tax_json'=>'{}','billing_profile'=>'{}','billing_version'=>'demo-1','submission_key'=>'regression-order-'.$number,'submission_hash'=>hash('sha256',(string)$number),'created_at'=>$f->clock->now()]);
}
$oldOrder=orderFixture($f,$day,1);
$oldSession=$db->insert('dining_sessions',['order_id'=>$oldOrder,'table_id'=>$table,'participants'=>1,'started_by'=>$f->users['cashier'],'status'=>'active','start_time'=>$now,'deadline'=>$f->clock->after(7200)]);
$db->insert('initial_batches',['session_id'=>$oldSession,'status'=>'served','expected_pieces'=>6,'recorded_by'=>$f->users['cashier'],'prepared_at'=>$now,'served_at'=>$now]);
for($n=1;$n<=201;$n++){
    $rid=$db->insert('refill_requests',['session_id'=>$oldSession,'staff_id'=>$f->users['cashier'],'refill_number'=>$n,'status'=>$n===1?'pending_kitchen':'completed','submission_key'=>'refill-'.$n,'submission_hash'=>hash('sha256',(string)$n),'created_at'=>$now]);
    $db->insert('refill_flavors',['refill_id'=>$rid,'flavor_id'=>$flavor,'pieces'=>1]);
}
for($n=2;$n<=121;$n++){
    $o=orderFixture($f,$day,$n);
    $sid=$db->insert('dining_sessions',['order_id'=>$o,'table_id'=>$table,'participants'=>1,'status'=>'ended','start_time'=>$now,'deadline'=>$now,'end_time'=>$now,'released_at'=>$now]);
    $db->insert('initial_batches',['session_id'=>$sid,'status'=>'served','expected_pieces'=>6,'recorded_by'=>$f->users['cashier']]);
}
checkFix('R01: older pending refill survives 200 newer completed requests',function()use($f,$a){$r=$a->sessions->refills($f->actor('kitchen'));sameFix($r['total'],1);sameFix((int)$r['items'][0]['id'],1);});
checkFix('R01: older occupied table survives 120 newer released sessions',function()use($f,$a,$oldSession){$r=$a->sessions->list($f->actor('cashier'));sameFix($r['total'],1);sameFix((int)$r['items'][0]['id'],$oldSession);});
checkFix('R01: completed refill history has explicit reachable pages',function()use($f,$a){$r=$a->sessions->refills($f->actor('kitchen'),0,['view'=>'history','page'=>3]);sameFix($r['total'],200);sameFix(count($r['items']),50);sameFix($r['has_more'],false);});
checkFix('R01: operational queue spanning three pages loses no pending records',function()use($f,$a,$db,$now,$oldSession){
    for($n=202;$n<=305;$n++)$db->insert('refill_requests',['session_id'=>$oldSession,'staff_id'=>$f->users['cashier'],'refill_number'=>$n,'status'=>'pending_kitchen','submission_key'=>'refill-'.$n,'submission_hash'=>hash('sha256',(string)$n),'created_at'=>$now]);
    $ids=[];for($p=0;$p<3;$p++){$r=$a->sessions->refills($f->actor('cashier'),0,['page'=>$p]);sameFix($r['total'],105);$ids=array_merge($ids,array_column($r['items'],'id'));}
    sameFix(count(array_unique($ids)),105);
});
checkFix('R10: order history reports total and distinct pages',function()use($f,$a){$p=$a->pos->history($f->actor('cashier'));$q=$a->pos->history($f->actor('cashier'),['page'=>1]);sameFix($p['total'],121);sameFix($p['has_more'],true);sameFix(count(array_intersect(array_column($p['items'],'id'),array_column($q['items'],'id'))),0);});
checkFix('R10: date range, status, invalid page and size constraints',function()use($f,$a){
    sameFix($a->pos->history($f->actor('cashier'),['from'=>$f->clock->date(),'to'=>$f->clock->date(),'status'=>'paid'])['total'],121);
    sameFix($a->pos->history($f->actor('cashier'),['from'=>'2099-01-01'])['total'],0);
    errorFix(fn()=>$a->pos->history($f->actor('cashier'),['from'=>'2099-01-01','to'=>'2020-01-01']),'DATE_RANGE');
    foreach([['page'=>-1],['page_size'=>101]]as $bad){try{$a->pos->history($f->actor('cashier'),$bad);throw new RuntimeException('Bad page accepted');}catch(Problem){}}
});
for($n=1;$n<=111;$n++)$db->insert('leftover_penalties',['session_id'=>$oldSession,'recorded_by'=>$f->users['lead'],'penalty_amount'=>2500,'pieces'=>1,'violation_details'=>'Synthetic fixture','status'=>$n===1?'assessed':'voided','submission_key'=>'penalty-'.$n,'submission_hash'=>hash('sha256',(string)$n),'created_at'=>$now]);
checkFix('R01: unpaid penalty survives 110 newer terminal assessments',function()use($f,$a){$r=$a->penalties->list($f->actor('cashier'));sameFix($r['total'],1);sameFix((int)$r['items'][0]['id'],1);});
checkFix('R12: penalty details expose payment summary without submission secrets',function()use($f,$a){$r=$a->penalties->detail($f->actor('cashier'),1);sameFix(isset($r['penalty']['submission_key']),false);sameFix($r['payment'],null);});
$pay=$db->insert('payments',['order_id'=>$oldOrder,'cashier_id'=>$f->users['cashier'],'business_day_id'=>$day,'method'=>'cash','amount_paid'=>30000,'change_amount'=>100,'settled_amount'=>29900,'billing_profile'=>'{}','submission_key'=>str_repeat('a',48),'submission_hash'=>hash('sha256','payment'),'created_at'=>$now]);
for($n=1;$n<=121;$n++){
    $pid=$db->insert('approval_requests',['requested_by'=>$f->users['cashier'],'action'=>'payment.refund','target_id'=>$pay,'target_version'=>1,'payload'=>'{"amount":"299.00"}','payload_hash'=>hash('sha256','{"amount":"299.00"}'),'reason'=>'Synthetic review fixture','quorum'=>1,'status'=>$n===1?'pending':'consumed','not_before'=>$now,'expires_at'=>$f->clock->after(600),'created_at'=>$now]);
    $db->insert('financial_adjustments',['payment_id'=>$pay,'approval_id'=>$pid,'kind'=>'full_refund','status'=>$n===1?'reconciliation_required':'failed','amount'=>29900,'from_method'=>'cash','recorded_by'=>$f->users['cashier'],'business_day_id'=>$day,'reason'=>'Fixture only','created_at'=>$now]);
}
checkFix('R01: unresolved adjustment is not masked by failed history',function()use($f,$a){$r=$a->finance->list($f->actor('owner1'));sameFix($r['total'],1);sameFix($r['items'][0]['status'],'reconciliation_required');});
checkFix('R01: pending approval is separated from terminal history',function()use($f,$a){$r=$a->governance->list($f->actor('cashier'));sameFix($r['total'],1);sameFix($r['items'][0]['can_execute'],false);sameFix($r['items'][0]['can_decide'],false);});
checkFix('Retry: payment reconciliation returns committed result only to owning cashier',function()use($f,$a,$db,$pay){$r=$a->pos->submissionStatus($f->actor('cashier'),['submission_key'=>str_repeat('a',48)],true);sameFix($r['found'],true);sameFix($r['payment_id'],$pay);sameFix($a->pos->submissionStatus($f->actor('lead'),['submission_key'=>str_repeat('a',48)],true),['found'=>false]);});
checkFix('Retry: missing submission lookup cannot create a payment',function()use($f,$a,$db){$n=(int)$db->one('SELECT COUNT(*) n FROM payments')['n'];sameFix($a->pos->submissionStatus($f->actor('cashier'),['submission_key'=>str_repeat('b',48)],true),['found'=>false]);sameFix((int)$db->one('SELECT COUNT(*) n FROM payments')['n'],$n);});
checkFix('R17: metadata edit preserves valid zero threshold',function()use($f,$a,$db){$cid=$a->inventory->category($f->actor('owner1'),['name'=>'Regression category'])['id'];$id=$a->inventory->create($f->actor('owner1'),['name'=>'Ingredient','category_id'=>$cid,'unit'=>'piece','reorder_level'=>'0'])['id'];$a->inventory->update($f->actor('owner1'),['id'=>$id,'version'=>1,'name'=>'Renamed','reorder_level'=>'0']);sameFix($db->record('inventory_items',$id)['name'],'Renamed');sameFix((int)$db->record('inventory_items',$id)['reorder_level'],0);});
checkFix('R17: zero reorder threshold is consistently valid on create and update',function()use($f,$a,$db){$r=$db->one('SELECT * FROM inventory_items LIMIT 1');$a->inventory->update($f->actor('owner1'),['id'=>$r['id'],'version'=>$r['record_version'],'reorder_level'=>'2']);$new=$db->record('inventory_items',(int)$r['id']);$a->inventory->update($f->actor('owner1'),['id'=>$new['id'],'version'=>$new['record_version'],'reorder_level'=>'0']);sameFix((int)$db->record('inventory_items',(int)$r['id'])['reorder_level'],0);});
checkFix('R12: category update saves name and advances version',function()use($f,$a,$db){$c=$db->one('SELECT * FROM inventory_categories LIMIT 1');$a->inventory->category($f->actor('owner1'),['id'=>$c['id'],'version'=>$c['record_version'],'name'=>'Revised category','description'=>'Revised','status'=>'active']);$r=$db->record('inventory_categories',(int)$c['id']);sameFix($r['name'],'Revised category');sameFix((int)$r['record_version'],2);});
checkFix('R11: owner-only business proposal still forbids self-approval in UI metadata',function()use($f,$a){$p=$a->governance->propose($f->actor('owner1'),['action'=>'catalog.discount','target_id'=>0,'target_version'=>0,'payload'=>['name'=>'Test','kind'=>'fixed','value'=>'10.00','status'=>'active'],'reason'=>'Test proposal']);$r=$a->governance->list($f->actor('owner1'))['items'];$x=array_values(array_filter($r,fn($v)=>(int)$v['id']===(int)$p['id']))[0];sameFix($x['can_decide'],false);sameFix($x['can_execute'],false);});
checkFix('R11: valid independent consent enables only original executor',function()use($f,$a,$oldOrder){$p=$f->approve('cashier','order.cancel',$oldOrder,1,['confirm'=>true]);foreach(['cashier'=>true,'owner2'=>false]as $who=>$expected){$rows=$a->governance->list($f->actor($who))['items'];$x=array_values(array_filter($rows,fn($v)=>(int)$v['id']===(int)$p['id']))[0];sameFix($x['can_execute'],$expected);}});
checkFix('R14: five wrong logins survive window boundary and enforce 15-minute cooldown',function(){
    $f=new Fixture();$a=$f->app;$f->clock->time=intdiv($f->clock->time,300)*300+299;
    for($i=0;$i<5;$i++)errorFix(fn()=>$a->identity->login(['username'=>'cashier','password'=>'wrong'],'context','192.0.2.11'),'INVALID_LOGIN');
    $f->clock->advance(2);errorFix(fn()=>$a->identity->login(['username'=>'cashier','password'=>'wrong'],'context','192.0.2.11'),'LOGIN_THROTTLED');
    $f->clock->advance(898);$r=$a->identity->login(['username'=>'cashier','password'=>'A reliable test passphrase 456!'],'context','192.0.2.11');sameFix($r['scope'],'normal');
});
checkFix('R14: current-password failures share a budget across change-email and change-password',function(){
    $f=new Fixture();$a=$f->app;
    for($i=0;$i<5;$i++)errorFix(fn()=>$a->identity->requestPasswordChange($f->actor('cashier'),['current_password'=>'wrong'],'ctx','192.0.2.12'),'PASSWORD');
    errorFix(fn()=>$a->identity->requestEmailChange($f->actor('cashier'),['current_password'=>'wrong','new_email'=>'other@example.test'],'ctx','192.0.2.12'),'CREDENTIAL_THROTTLED');
    errorFix(fn()=>$a->recovery->startFactorChange($f->actor('cashier'),['current_password'=>'wrong'],'ctx','192.0.2.12'),'CREDENTIAL_THROTTLED');
    sameFix($a->db->record('staff',$f->users['cashier'])['status'],'active');
});
checkFix('R14: code-send limiter cannot reset at wall-clock boundary',function(){ $f=new Fixture();$f->clock->time=intdiv($f->clock->time,60)*60+59;sameFix($f->app->rate->take('send-test',1,60),true);$f->clock->advance(2);sameFix($f->app->rate->take('send-test',1,60),false);$f->clock->advance(58);sameFix($f->app->rate->take('send-test',1,60),true);});
checkFix('R10: operational days and audit log expose paged metadata without financial close content',function()use($f,$a){$days=$a->reports->days($f->actor('cashier'));sameFix($days['total'],1);sameFix(isset($days['items'][0]['snapshot_json']),false);$log=$a->governance->securityOverview($f->actor('owner1'),['page_size'=>2]);sameFix(count($log['audit']),2);sameFix($log['audit_page']['has_more'],true);});
$out=['created_at'=>gmdate(DATE_ATOM),'scope'=>'Actual PHP modules with isolated SQLite adapter and explicit test factor provider. No MySQL concurrency, physical keys or SMTP.','passed'=>count(array_filter($results,fn($r)=>$r['pass'])),'failed'=>count(array_filter($results,fn($r)=>!$r['pass'])),'tests'=>$results];
file_put_contents(__DIR__.'/corrective-results.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo "{$out['passed']}/".count($results)." passed\n";exit($out['failed']?1:0);
