<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Problem};
use EclissiTests\Fixture;

$checks=[];$failed=0;
function rpTest(string $name,callable $test):void {global $checks,$failed;try{$test();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$failed++;$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function rpEq(mixed $a,mixed $b):void {if($a!==$b)throw new RuntimeException(json_encode(['actual'=>$a,'expected'=>$b]));}
function rpTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function rpDeny(callable $fn,string $code='FORBIDDEN'):void {try{$fn();}catch(Problem $e){rpEq($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
function rpSale(Fixture $f,int $day,int $gross,int $discount,string $creator='lead',string $receiver='cashier'):array {
    $db=$f->app->db;$now=$f->clock->now();$net=$gross-$discount;
    $profile=Crypto::canonical($f->app->billing->profile());
    $tax=Crypto::canonical(['subtotal'=>$gross,'statutory_discount'=>$discount,'promotion_discount'=>0,'total_amount'=>$net,'non_vat_sales'=>$net,'sales_before_statutory_discount_ex_vat'=>$gross]);
    $oid=$db->insert('customer_orders',['cashier_id'=>$f->users[$creator],'business_day_id'=>$day,'status'=>'paid','subtotal'=>$gross,'discount_amount'=>$discount,'total_amount'=>$net,'tax_json'=>$tax,'billing_profile'=>$profile,'billing_version'=>'test-report','submission_key'=>Crypto::token(),'submission_hash'=>hash('sha256',Crypto::token()),'created_at'=>$now]);
    foreach([intdiv($gross,2),$gross-intdiv($gross,2)]as $amount){
        $menu=$db->insert('menu_items',['name'=>'Synthetic report item '.$oid.' '.$amount.' '.Crypto::token(),'category'=>'Food','price'=>$amount]);
        $db->insert('order_items',['order_id'=>$oid,'menu_item_id'=>$menu,'name'=>'Synthetic item','quantity'=>1,'unit_price'=>$amount,'line_total'=>$amount,'is_unli'=>0,'stock_tracked'=>0]);
    }
    $pid=$db->insert('payments',['order_id'=>$oid,'cashier_id'=>$f->users[$receiver],'business_day_id'=>$day,'method'=>'cash','amount_paid'=>$net,'change_amount'=>0,'settled_amount'=>$net,'billing_profile'=>$profile,'submission_key'=>Crypto::token(),'submission_hash'=>hash('sha256',Crypto::token()),'created_at'=>$now]);
    $db->insert('financial_entries',['day_id'=>$day,'payment_id'=>$pid,'type'=>'sale','method'=>'cash','amount'=>$net,'source_key'=>'synthetic-sale:'.$pid,'created_at'=>$now]);
    $db->insert('sales_invoices',['payment_id'=>$pid,'invoice_number'=>'SYNTHETIC-'.$pid,'total_amount_due'=>$net,'issued_at'=>$now]);
    $f->app->audit->record($f->users[$creator],'order.created','order:'.$oid,['total'=>$net]);
    $f->app->audit->record($f->users[$receiver],'payment.completed','payment:'.$pid,['target'=>'order','target_id'=>$oid,'settled'=>$net,'method'=>'cash']);
    return ['order'=>$oid,'payment'=>$pid];
}
function rpInventorySnapshotFixture():array {
    $f=new Fixture();$a=$f->app;$db=$a->db;$lead=$f->actor('lead');$date=$f->clock->date();$ids=[];
    foreach(['wings'=>'required','unknown'=>'unreviewed','packaging'=>'none','changed_tracking'=>'none','unallocated'=>'unreviewed']as $name=>$mode){
        $ids[$name]=$a->inventory->create($lead,['name'=>'Synthetic snapshot '.$name,'unit'=>'piece','reorder_level'=>'10','target_stock'=>'30','expiry_mode'=>$mode])['id'];
    }
    $receive=function(int $id,string $quantity,array $expiry,string $lot)use($a,$f){return $a->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>$quantity,'purchase_date'=>$f->clock->date(),'unit_cost'=>'20','lot_code'=>$lot,'submission_key'=>Crypto::token(),...$expiry]);};
    $receive($ids['wings'],'8',['expires_on'=>$date],'EXPIRING');
    $receive($ids['wings'],'5',['expires_on'=>gmdate('Y-m-d',$f->clock->timestamp()+10*86400)],'USABLE');
    $receive($ids['unknown'],'4',[],'UNKNOWN');
    $receive($ids['packaging'],'10',['no_expiry'=>true],'NO-EXPIRY');
    $receive($ids['changed_tracking'],'4',['no_expiry'=>true],'NEEDS-DATE');
    $db->run("UPDATE inventory_controls SET expiry_mode='required' WHERE inventory_id=?",[$ids['changed_tracking']]);
    // Preserved historical stock without a batch must remain explicitly unallocated.
    $db->update('inventory_items',$ids['unallocated'],['current_stock'=>40000]);
    $db->insert('inventory_transactions',['inventory_id'=>$ids['unallocated'],'type'=>'opening','quantity'=>40000,'quantity_delta'=>40000,'balance_after'=>40000,'source_key'=>'synthetic-unallocated','recorded_by'=>$f->users['lead'],'remarks'=>'Synthetic earlier stock without batch details','created_at'=>$f->clock->now()]);
    $wing=$db->record('inventory_items',$ids['wings']);$packaging=$db->record('inventory_items',$ids['packaging']);
    $count=$a->inventory->count($lead,['inventory_id'=>$ids['wings'],'version'=>$wing['record_version'],'counted_quantity'=>'12','notes'=>'Synthetic observation','submission_key'=>Crypto::token()])['id'];
    $zero=$a->inventory->count($lead,['inventory_id'=>$ids['packaging'],'version'=>$packaging['record_version'],'counted_quantity'=>'10','notes'=>'Synthetic matching observation','submission_key'=>Crypto::token()])['id'];
    $f->clock->advance(2*86400);$owner=$f->actor('owner1');
    $a->inventory->applyCount($owner,['id'=>$count,'version'=>$wing['record_version'],'reason'=>'Synthetic independent correction review']);
    $a->inventory->applyCount($owner,['id'=>$zero,'version'=>$packaging['record_version'],'reason'=>'Synthetic count matched']);
    $supplier=$a->inventory->supplier($owner,['name'=>'Synthetic reorder supplier'])['id'];
    $db->run('UPDATE inventory_controls SET preferred_supplier_id=?,lead_time_days=2 WHERE inventory_id=?',[$supplier,$ids['wings']]);
    foreach([['approved',9,0],['ordered',7,0],['partially_received',12,5],['draft',100,0],['submitted',100,0],['received',50,50],['cancelled',50,0]]as [$status,$ordered,$received]){
        $po=$db->insert('inventory_purchase_orders',['reference'=>'SYNTHETIC-'.$status,'supplier_id'=>$supplier,'supplier_name_snapshot'=>'Synthetic reorder supplier','status'=>$status,'requested_by'=>$f->users['lead'],'requested_at'=>$f->clock->now(),'updated_by'=>$f->users['lead'],'updated_at'=>$f->clock->now(),'submission_key'=>Crypto::token(),'request_hash'=>hash('sha256',Crypto::token())]);
        $db->insert('inventory_purchase_order_lines',['purchase_order_id'=>$po,'inventory_id'=>$ids['wings'],'item_name_snapshot'=>'Synthetic snapshot wings','unit'=>'piece','quantity_ordered'=>$ordered*10000,'quantity_received'=>$received*10000,'unit_cost'=>2000]);
    }
    return [$f,$ids,$count,$zero,$date];
}

$f=new Fixture();$a=$f->app;$db=$a->db;$lead=$f->actor('lead');$owner=$f->actor('owner1');
$day=$a->reports->open($lead,['opening_float'=>'100.00'])['id'];
$sale=rpSale($f,$day,100000,10000);$sale2=rpSale($f,$day,10000,0,'cashier','lead');

rpTest('Multiple order lines do not duplicate sales or discounts',function()use($a,$lead){
    $r=$a->reports->report($lead,['type'=>'sales']);$s=$r['summary'];
    rpEq($s['sale_transaction_count'],2);rpEq($s['gross_sales'],110000);rpEq($s['discounts'],10000);rpEq($s['net_sales'],100000);rpEq($s['net_receipts'],100000);rpEq($s['average_order'],50000);
    rpEq(array_sum(array_map(fn($row)=>(int)$row['gross_amount'],$r['sections'][1]['rows'])),110000);
});
rpTest('Staff sales filter selects receiving cashier and keeps creator distinct',function()use($a,$lead,$f){
    $r=$a->reports->report($lead,['type'=>'sales','employee_id'=>$f->users['cashier']]);rpEq($r['summary']['net_sales'],90000);rpEq($r['summary']['sale_transaction_count'],1);
    $t=$a->reports->report($lead,['type'=>'transactions','employee_id'=>$f->users['cashier']]);rpEq(count($t['rows']),1);rpEq($t['rows'][0]['order_created_by'],'Lead Test');rpEq($t['rows'][0]['payment_received_by'],'Cashier Test');rpEq($t['rows'][0]['action_by'],'Cashier Test');
});
rpTest('Report generation never records additional payments or stock',function()use($a,$db,$lead){
    $before=[$db->rows('SELECT * FROM financial_entries'),$db->rows('SELECT * FROM payments'),$db->rows('SELECT * FROM inventory_transactions')];
    foreach(['sales','transactions','session','activity','flavor_demand']as $type)$a->reports->report($lead,['type'=>$type]);
    rpEq([$db->rows('SELECT * FROM financial_entries'),$db->rows('SELECT * FROM payments'),$db->rows('SELECT * FROM inventory_transactions')],$before);
    $a->audit->verify();
});
rpTest('Refund amounts reduce net sales and resolve the actual settlement executor',function()use($a,$db,$f,$day,$sale,$lead){
    $approval=$db->insert('approval_requests',['requested_by'=>$f->users['lead'],'action'=>'payment.refund','target_id'=>$sale['payment'],'target_version'=>1,'payload'=>'{}','payload_hash'=>hash('sha256','{}'),'reason'=>'Synthetic authorized refund','quorum'=>1,'not_before'=>$f->clock->now(),'expires_at'=>$f->clock->after(300),'created_at'=>$f->clock->now()]);
    $adjustment=$db->insert('financial_adjustments',['payment_id'=>$sale['payment'],'approval_id'=>$approval,'kind'=>'full_refund','status'=>'settled','amount'=>90000,'from_method'=>'cash','recorded_by'=>$f->users['lead'],'business_day_id'=>$day,'reason'=>'Synthetic authorized refund','created_at'=>$f->clock->now(),'settled_at'=>$f->clock->now(),'settlement_reference'=>'SYNTHETIC-REFUND']);
    $a->audit->record($f->users['owner2'],'adjustment.settled','adjustment:'.$adjustment,['payment_id'=>$sale['payment']]);
    $db->insert('financial_entries',['day_id'=>$day,'payment_id'=>$sale['payment'],'adjustment_id'=>$adjustment,'type'=>'refund','method'=>'cash','amount'=>-90000,'source_key'=>'synthetic-refund:'.$adjustment,'created_at'=>$f->clock->now()]);
    $r=$a->reports->report($lead,['type'=>'sales']);rpEq($r['summary']['refunds'],-90000);rpEq($r['summary']['food_refunds'],-90000);rpEq($r['summary']['net_sales'],10000);rpEq($r['summary']['net_receipts'],10000);
    $r=$a->reports->report($lead,['type'=>'transactions','employee_id'=>$f->users['owner2']]);rpEq(count($r['rows']),1);rpEq($r['rows'][0]['action_by'],'Owner2 Test');rpEq($r['rows'][0]['reason'],'Synthetic authorized refund');
});
rpTest('Activity preserves reason and actor but excludes sensitive arbitrary payload fields',function()use($a,$lead,$f){
    $a->audit->record($f->users['kitchen'],'refill.completed','refill:9123',['quantity'=>6,'reason'=>'Synthetic service confirmation','password'=>'MUST-NOT-APPEAR','email'=>'private@example.test','emergency_phone'=>'SECRET']);
    $r=$a->reports->report($lead,['type'=>'activity','employee_id'=>$f->users['kitchen']]);rpEq(count($r['rows']),1);rpEq($r['rows'][0]['actor_name'],'Kitchen Test');rpEq($r['rows'][0]['reason'],'Synthetic service confirmation');
    $encoded=json_encode($r);rpTrue(!str_contains($encoded,'MUST-NOT-APPEAR')&&!str_contains($encoded,'private@example.test')&&!str_contains($encoded,'SECRET'));
});
rpTest('Inventory report reconciles stock and staff filter only narrows detail',function()use($a,$db,$lead,$f){
    $cat=$db->insert('inventory_categories',['name'=>'Synthetic reports']);
    $id=$db->insert('inventory_items',['category_id'=>$cat,'name'=>'Synthetic ingredient','unit'=>'gram','current_stock'=>50000,'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    $opening=gmdate('Y-m-d H:i:s',strtotime($f->clock->date().' 00:00:00 +0800')-1);
    foreach([[100000,100000,'purchase',$f->users['lead'],$opening],[-30000,70000,'usage',$f->users['cashier'],$f->clock->now()],[-20000,50000,'waste',$f->users['lead'],$f->clock->now()]]as [$delta,$balance,$type,$staff,$at])$db->insert('inventory_transactions',['inventory_id'=>$id,'type'=>$type,'quantity'=>abs($delta),'quantity_delta'=>$delta,'balance_after'=>$balance,'source_key'=>Crypto::token(),'recorded_by'=>$staff,'remarks'=>'Synthetic movement','created_at'=>$at]);
    $db->insert('inventory_counts',['inventory_id'=>$id,'inventory_version'=>1,'expected_stock'=>50000,'counted_stock'=>40000,'variance'=>-10000,'notes'=>'Synthetic count','submission_key'=>Crypto::token(),'recorded_by'=>$f->users['lead'],'counted_at'=>$f->clock->now()]);
    $r=$a->reports->report($lead,['type'=>'inventory','employee_id'=>$f->users['cashier']]);$row=$r['rows'][0];
    rpEq((int)$row['opening_q4'],100000);rpEq((int)$row['usage_q4'],30000);rpEq((int)$row['waste_q4'],20000);rpEq((int)$row['ending_q4'],50000);rpEq(count($r['sections'][0]['rows']),1);rpEq(count($r['sections'][1]['rows']),0);
    $r=$a->reports->report($lead,['type'=>'inventory']);rpEq(count($r['sections'][1]['rows']),1);rpEq((int)$r['sections'][1]['rows'][0]['variance'],-10000);
});
rpTest('Kitchen and cashier cannot read financial reports or day figures',function()use($a,$f){
    foreach(['kitchen','cashier']as $name){rpDeny(fn()=>$a->reports->report($f->actor($name),['type'=>'sales']));rpDeny(fn()=>$a->reports->days($f->actor($name)));rpTrue(!array_key_exists('sales_today',$a->reports->dashboard($f->actor($name))));}
});
rpTest('Inventory Viewer receives only inventory reports',function()use($a,$db,$f){
    $role=$db->one("SELECT id FROM roles WHERE code='inventory_viewer'");if(!$role)$db->insert('roles',['id'=>6,'code'=>'inventory_viewer','name'=>'Inventory Viewer']);
    $db->update('staff',$f->users['admin'],['role_id'=>(int)($role['id']??6)]);$viewer=$f->actor('admin');
    rpEq($a->reports->options($viewer)['types'],['inventory']);rpEq($a->reports->report($viewer,['type'=>'inventory'])['type'],'inventory');rpDeny(fn()=>$a->reports->report($viewer,['type'=>'transactions']));rpDeny(fn()=>$a->reports->options($f->actor('kitchen')));
    rpTrue(!array_key_exists('sales_today',$a->reports->dashboard($viewer)));
});
rpTest('Manila day includes 16:00 UTC boundary and excludes following midnight boundary',function()use($a,$db,$f,$lead){
    $start=(new DateTimeImmutable($f->clock->date().' 00:00:00',new DateTimeZone('Asia/Manila')))->setTimezone(new DateTimeZone('UTC'));
    $now=$f->clock->time;
    $f->clock->time=$start->getTimestamp()-1;$a->audit->record($f->users['owner1'],'order.created','order:boundary-before');
    $f->clock->time=$start->getTimestamp();$a->audit->record($f->users['owner1'],'order.created','order:boundary-in');
    $f->clock->time=$start->getTimestamp()+86400;$a->audit->record($f->users['owner1'],'order.created','order:boundary-after');
    $f->clock->time=$now;
    $r=$a->reports->report($lead,['type'=>'activity','employee_id'=>$f->users['owner1']]);$targets=array_column($r['rows'],'target');
    rpTrue(in_array('order:boundary-in',$targets,true));rpTrue(!in_array('order:boundary-before',$targets,true)&&!in_array('order:boundary-after',$targets,true));
});
rpTest('Invalid filters fail without generating a report',function()use($a,$db,$lead){
    $before=(int)$db->one('SELECT COUNT(*) AS n FROM report_logs')['n'];
    rpDeny(fn()=>$a->reports->report($lead,['type'=>'sales','from'=>'2026-11-25','to'=>'2026-11-24']),'DATE_RANGE');
    rpDeny(fn()=>$a->reports->report($lead,['type'=>'activity','employee_id'=>999999]),'EMPLOYEE');
    rpDeny(fn()=>$a->reports->report($lead,['type'=>'activity','role'=>'owner']),'INPUT');
    rpEq((int)$db->one('SELECT COUNT(*) AS n FROM report_logs')['n'],$before);
});
rpTest('Dashboard uses usable batch stock for the same low-stock count as Inventory',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');$db=$a->db;$ids=[];
    foreach(['expired'=>'required','unknown'=>'unreviewed','required_undated'=>'none','usable'=>'none']as $name=>$mode){
        $id=$a->inventory->create($owner,['name'=>'Synthetic dashboard '.$name,'unit'=>'piece','reorder_level'=>'5','target_stock'=>'20','expiry_mode'=>$mode])['id'];$ids[$name]=$id;
        $a->inventory->receive($owner,['inventory_id'=>$id,'quantity'=>'20','purchase_date'=>$f->clock->date(),'submission_key'=>Crypto::token(),...($mode==='required'?['expires_on'=>$f->clock->date()]:($mode==='none'?['no_expiry'=>true]:[]))]);
    }
    // Earlier no-expiry stock must be reviewed if tracking later becomes required.
    $db->run("UPDATE inventory_controls SET expiry_mode='required' WHERE inventory_id=?",[$ids['required_undated']]);
    $f->clock->advance(86401);$owner=$f->actor('owner1');
    $stock=$a->inventory->list($owner);$expected=count(array_filter($stock['items'],fn($i)=>$i['status']==='active'&&(int)$i['reorder_level']>0&&(int)$i['usable_stock']<=(int)$i['reorder_level']));
    rpEq($expected,3);rpEq($a->reports->dashboard($owner)['low_stock'],$expected);
    foreach($stock['items']as $item)rpEq((int)$item['current_stock'],200000);
});
rpTest('Owner dashboard counts verified employee registrations awaiting access approval',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;$owner=$f->actor('owner1');
    $u=$db->record('staff',$f->users['cashier']);unset($u['id']);$u['username']='pending_synthetic';$u['email']=$u['email_key']='pending@example.test';$u['status']='pending';
    $id=$db->insert('staff',$u);rpEq($a->reports->dashboard($owner)['pending_registrations'],1);
    $a->onboarding->reviewStaff($owner,['staff_id'=>$id,'version'=>1,'decision'=>'approve','role'=>'cashier']);
    rpEq($a->reports->dashboard($owner)['pending_registrations'],0);
});
rpTest('Stock report current batch and reorder snapshots match Inventory independently of historical filters',function(){
    [$f,$ids,,,$date]=rpInventorySnapshotFixture();$a=$f->app;$owner=$f->actor('owner1');$db=$a->db;
    $before=[$db->rows('SELECT * FROM inventory_transactions'),$db->rows('SELECT * FROM inventory_lots'),$db->rows('SELECT * FROM inventory_count_reviews')];
    $r=$a->reports->report($owner,['type'=>'inventory','from'=>$date,'to'=>$date,'employee_id'=>$f->users['cashier']]);
    $sections=array_column($r['sections'],null,'title');$current=$sections['CURRENT stock and reorder snapshot'];$batch=$sections['CURRENT batch expiry snapshot'];
    rpEq($r['current_snapshot_at'],$r['generated_at']);rpTrue(str_contains($current['note'],'CURRENT snapshot as of '.$r['generated_at'].' UTC'));rpTrue(str_contains($batch['note'],'independently of the selected historical date range and employee filter'));
    $inventory=$a->inventory->list($owner);$expected=array_column($inventory['items'],null,'id');$stock=array_column($current['rows'],null,'id');
    foreach($stock as $id=>$row)foreach(['current_stock','usable_stock','expired_stock','unknown_expiry_stock','unallocated_stock','next_expiry','reorder_level','target_stock','incoming_stock','suggested_order','lead_time_days']as $key)rpEq($row[$key],$expected[$id][$key]);
    rpEq($stock[$ids['wings']]['current_stock'],120000);rpEq($stock[$ids['wings']]['usable_stock'],50000);rpEq($stock[$ids['wings']]['expired_stock'],70000);rpEq($stock[$ids['wings']]['incoming_stock'],230000);rpEq($stock[$ids['wings']]['suggested_order'],20000);
    rpEq($stock[$ids['unallocated']]['unallocated_stock'],40000);rpEq($stock[$ids['unallocated']]['usable_stock'],0);
    $batches=array_column($batch['rows'],null,'lot_code');foreach(['EXPIRING','UNKNOWN','NEEDS-DATE']as $code)rpEq($batches[$code]['usable'],'No');foreach(['USABLE','NO-EXPIRY']as $code)rpEq($batches[$code]['usable'],'Yes');rpEq($batches['UNKNOWN']['expires_on'],null);rpEq($batches['USABLE']['usable_quantity'],50000);rpEq((int)$batches['EXPIRING']['updated_by_id'],$f->users['owner1']);
    $historical=array_column($r['rows'],null,'id');rpEq((int)$historical[$ids['wings']]['ending_q4'],130000);rpEq(count($r['sections'][0]['rows']),0);rpEq(count($r['sections'][1]['rows']),0);
    $old=$a->reports->report($owner,['type'=>'inventory','from'=>'2001-01-01','to'=>'2001-01-01']);$oldSections=array_column($old['sections'],null,'title');rpEq($oldSections['CURRENT stock and reorder snapshot']['rows'],$current['rows']);rpEq($oldSections['CURRENT batch expiry snapshot']['rows'],$batch['rows']);
    rpEq([$db->rows('SELECT * FROM inventory_transactions'),$db->rows('SELECT * FROM inventory_lots'),$db->rows('SELECT * FROM inventory_count_reviews')],$before);
});
rpTest('Physical count report identifies reviewer and actual correction executor without inventing zero-variance application',function(){
    [$f,,$count,$zero,$date]=rpInventorySnapshotFixture();$a=$f->app;
    $r=$a->reports->report($f->actor('owner1'),['type'=>'inventory','from'=>$date,'to'=>$date,'employee_id'=>$f->users['owner1']]);
    $section=array_column($r['sections'],null,'title')['Physical counts'];$counts=array_column($section['rows'],null,'count_id');rpEq(count($counts),2);
    $corrected=$counts[$count];rpEq((int)$corrected['recorded_by_id'],$f->users['lead']);rpEq($corrected['recorded_by'],'Lead Test');rpEq((int)$corrected['reviewed_by_id'],$f->users['owner1']);rpEq($corrected['reviewed_by'],'Owner1 Test');rpEq((int)$corrected['applied_by_id'],$f->users['owner1']);rpEq($corrected['applied_by'],'Owner1 Test');rpEq((int)$corrected['applied_quantity'],-10000);rpEq($corrected['applied_at'],$f->clock->now());rpEq($corrected['review_reason'],'Synthetic independent correction review');rpEq($corrected['review_status'],'Correction applied');
    rpTrue($corrected['reviewed_at']>$date.' 23:59:59');rpTrue(str_contains($section['note'],'including reviews made after the selected range'));
    $matched=$counts[$zero];rpEq($matched['review_status'],'Reviewed; no correction needed');rpEq($matched['applied_at'],null);rpEq($matched['applied_by'],null);rpEq($matched['adjustment_transaction_id'],null);rpEq($matched['reviewed_by'],'Owner1 Test');
});
rpTest('Closing snapshots remain immutable and day list names responsible staff',function()use($a,$db,$day,$lead){
    $r=$a->reports->previewClose($lead,$day);$raw=$db->rows('SELECT * FROM financial_entries WHERE day_id=? ORDER BY id',[$day]);
    rpEq($r['snapshot_hash'],hash('sha256',Crypto::canonical($raw)));rpEq($r['expected_cash'],20000);
    $a->reports->close($lead,['day_id'=>$day,'version'=>1,'counted_cash'=>'200.00','variance_reason'=>'','snapshot_hash'=>$r['snapshot_hash'],'confirm'=>true]);
    $stored=$db->record('business_days',$day);$preview=$a->reports->previewClose($lead,$day);
    $a->reports->report($lead,['type'=>'sales']);rpEq($a->reports->previewClose($lead,$day),$preview);rpEq($db->record('business_days',$day)['snapshot_json'],$stored['snapshot_json']);
    $days=$a->reports->days($lead);rpEq($days['items'][0]['opened_by_name'],'Lead Test');rpEq($days['items'][0]['closed_by_name'],'Lead Test');$a->audit->verify();
});

$result=['suite'=>'v0.6.4 reports and staff attribution','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Native PHP with PDO SQLite; synthetic records. Does not substitute for MySQL concurrency or live merchant verification.','checks'=>$checks];
file_put_contents(__DIR__.'/reports-v064-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($result,JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
