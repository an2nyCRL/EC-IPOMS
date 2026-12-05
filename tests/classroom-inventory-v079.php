<?php
declare(strict_types=1);
/** Opt-in classroom stock integration. Disposable SQLite only; no live data or messages. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Problem};
use Eclissi\Tools\ClassroomInventory;
use EclissiTests\{Fixture,TestFactors};

$checks=[];
function ciTest(string $name,callable $run):void {
    global $checks;
    try {$run();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function ciAssert(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
function ciSame(mixed $actual,mixed $expected,string $message='Values differ'):void {
    if($actual!==$expected)throw new RuntimeException($message.'; expected '.json_encode($expected,JSON_UNESCAPED_UNICODE).' got '.json_encode($actual,JSON_UNESCAPED_UNICODE));
}
function ciReject(callable $run,?string $type=null):Problem {
    try{$run();}catch(Problem $e){if($type!==null)ciSame($e->type,$type,'Wrong rejection');return $e;}
    throw new RuntimeException('Expected a domain rejection'.($type===null?'':': '.$type));
}
function ciConfigure(Fixture $f,array $overrides):void {
    $f->app=new Application(new Config([...$f->app->config->all(),...$overrides]),$f->app->db,$f->clock,new TestFactors());
}
function ciFixture():Fixture {
    $f=new Fixture();
    $f->clock->time=(new DateTimeImmutable('2026-12-05 00:00:01',new DateTimeZone('Asia/Manila')))->getTimestamp();
    ciConfigure($f,['APP_ENV'=>'development','BILLING_MODE'=>'demo']);
    return $f;
}
function ciSeed(Fixture $f,array $options=[]):array {
    return ClassroomInventory::run($f->app,['owner-username'=>'owner1','confirm-demo'=>'1',...$options]);
}
/** Snapshot every application row, including audit head, request reservations and mail outbox. */
function ciSnapshot(Fixture $f):array {
    $result=[];
    foreach($f->app->db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $row){
        $name=$row['name'];$f->app->db->identifier($name);
        $result[$name]=$f->app->db->rows('SELECT * FROM `'.$name.'` ORDER BY rowid');
    }
    return $result;
}
function ciItems(Fixture $f):array {return array_column($f->app->inventory->list($f->actor('owner1'))['items'],null,'name');}
function ciItem(Fixture $f,string $name):array {
    $rows=ciItems($f);$key='Sample — '.$name;
    ciAssert(isset($rows[$key]),'Missing classroom item '.$key);return $rows[$key];
}
function ciQty(mixed $quantity):int {return (int)$quantity;}
function ciPo(Fixture $f,string $status):array {
    $rows=$f->app->purchasing->list($f->actor('owner1'),['status'=>$status])['orders'];
    ciSame(count($rows),1,'Expected one '.$status.' purchase order');return $rows[0];
}
function ciUse(Fixture $f,string $name,string $quantity,string $kind='usage'):array {
    $item=ciItem($f,$name);
    return $f->app->inventory->useStock($f->actor('owner1'),['inventory_id'=>$item['id'],'version'=>$item['record_version'],'quantity'=>$quantity,'kind'=>$kind,'reason'=>'Fictional teacher exercise','submission_key'=>Crypto::token()]);
}

ciTest('One explicit load creates seven labeled items, two fictional suppliers and two purchase orders without creating accounts or mail',function(){
    $f=ciFixture();$db=$f->app->db;$before=$db->rows('SELECT * FROM staff ORDER BY id');$result=ciSeed($f);
    ciSame($result['applied'],true);ciSame($result['replayed'],false);ciAssert(is_array($result['manifest']),'Manifest is missing');
    $manifest=$result['manifest'];ciSame($manifest['fictional'],true);ciSame($manifest['business_date'],'2026-12-05');ciSame($manifest['timezone'],'Asia/Manila');ciSame($manifest['recorded_by']['id'],$f->users['owner1']);ciSame(count($manifest['items']),7);ciSame(count($manifest['batches']),9);
    $saved=$db->one('SELECT * FROM catalog_setup_runs WHERE source_key=?',[ClassroomInventory::SOURCE_KEY]);ciAssert($saved!==null,'Successful load has no persistent marker');ciSame(Crypto::canonical(json_decode($saved['summary_json'],true,512,JSON_THROW_ON_ERROR)),Crypto::canonical($manifest),'Persisted manifest differs from first-load result');
    ciSame(count(ciItems($f)),7);ciSame((int)$db->one('SELECT COUNT(*) AS n FROM suppliers')['n'],2);ciSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_purchase_orders')['n'],2);
    foreach(array_keys(ciItems($f))as $name)ciAssert(str_starts_with($name,'Sample — '),'An inventory item is not clearly labeled as a sample');
    foreach($db->rows('SELECT s.name,s.contact,d.email,d.notes FROM suppliers s JOIN supplier_details d ON d.supplier_id=s.id')as $supplier){
        ciAssert(str_starts_with($supplier['name'],'Sample '),'Supplier is not clearly a sample');
        ciSame($supplier['contact'],'');ciSame($supplier['email'],'');ciAssert((bool)preg_match('/fictional|classroom/i',$supplier['notes']),'Supplier note omits sample provenance');
    }
    ciSame($db->rows('SELECT * FROM staff ORDER BY id'),$before,'Loading stock changed accounts');
    ciSame((int)$db->one('SELECT COUNT(*) AS n FROM email_outbox')['n'],0,'Loading stock queued an email');
    ciSame((int)$db->one('SELECT COUNT(*) AS n FROM customer_orders')['n'],0,'Loading stock created a customer order');
});

ciTest('Opening quantities, unit costs and the uncosted expired balance match the teacher examples',function(){
    $f=ciFixture();ciSeed($f);
    $expected=[
        'Raw chicken wings'=>['gram',6000,150000],
        'Fresh milk'=>['millilitre',3000,30000],
        'Classic milk tea powder'=>['gram',1200,36000],
        'Frozen boba'=>['gram',800,16000],
        'Coffee beans'=>['gram',500,30000],
        'Plastic cold-drink cups, 16 oz'=>['piece',100,25000],
        'Expired milk'=>['millilitre',1000,0]
    ];
    $total=0;
    foreach($expected as $name=>[$unit,$quantity,$value]){
        $item=ciItem($f,$name);ciSame($item['unit'],$unit);ciSame(ciQty($item['current_stock']),$quantity*10000,'Wrong physical stock for '.$name);ciSame(ciQty($item['known_value']),$value,'Wrong known value for '.$name);$total+=(int)$item['known_value'];
        ciSame(ciQty($item['unallocated_stock']),0,'Sample stock lacks a batch');
        ciSame(ciQty($item['uncosted_stock']),$name==='Expired milk'?1000*10000:0,'Unknown cost was misrepresented');
    }
    ciSame($total,287000,'Expected PHP 2,870 of supported costs');
    $expired=ciItem($f,'Expired milk');$lot=$f->app->db->one('SELECT * FROM inventory_lots WHERE inventory_id=?',[$expired['id']]);
    ciSame($lot['origin'],'correction');ciSame($lot['purchase_id'],null);ciSame($lot['unit_cost'],null);
    ciSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_counts')['n'],1);ciSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_count_reviews')['n'],1);
});

ciTest('Dated, expired and nonperishable samples use the Manila date and the seven-day warning window',function(){
    $f=ciFixture();ciSeed($f);ciSame($f->clock->date(),'2026-12-05');
    $wings=ciItem($f,'Raw chicken wings');$milk=ciItem($f,'Fresh milk');$expired=ciItem($f,'Expired milk');$cups=ciItem($f,'Plastic cold-drink cups, 16 oz');
    ciSame(ciQty($wings['expiring_stock']),2000*10000);ciSame(ciQty($wings['usable_stock']),6000*10000);
    ciSame(ciQty($milk['expiring_stock']),3000*10000,'Day seven must be included');ciSame(ciQty($milk['usable_stock']),3000*10000);
    ciSame(ciQty($expired['expired_stock']),1000*10000);ciSame(ciQty($expired['usable_stock']),0);ciSame($expired['next_expiry'],null,'Expired date must not be shown as a forthcoming expiry');
    ciSame($f->app->db->one('SELECT expires_on FROM inventory_lots WHERE inventory_id=?',[$expired['id']])['expires_on'],'2026-12-04');
    ciSame($cups['expiry_mode'],'none');ciSame(ciQty($cups['usable_stock']),100*10000);ciSame(ciQty($cups['unknown_expiry_stock']),0);ciSame(ciQty($cups['expired_stock']),0);
    $lot=$f->app->db->one('SELECT * FROM inventory_lots WHERE inventory_id=?',[$cups['id']]);ciSame($lot['expiry_status'],'none');ciSame($lot['expires_on'],null);
});

ciTest('Submitted and partial purchase examples distinguish on-hand, incoming and reorder quantities',function(){
    $f=ciFixture();ciSeed($f);$pending=ciPo($f,'submitted');$partial=ciPo($f,'partially_received');
    ciSame((int)$pending['estimated_total'],180000);ciSame((int)$pending['received_value'],0);ciSame(count($pending['lines']),2);
    ciSame((int)$partial['estimated_total'],100000);ciSame((int)$partial['received_value'],25000);ciSame(count($partial['lines']),1);
    ciSame((int)$partial['lines'][0]['remaining_quantity'],300*10000);
    $coffee=ciItem($f,'Coffee beans');$boba=ciItem($f,'Frozen boba');$cups=ciItem($f,'Plastic cold-drink cups, 16 oz');
    ciSame(ciQty($coffee['incoming_stock']),0,'Submitted request must not count as approved incoming stock');ciSame(ciQty($coffee['suggested_order']),2500*10000);
    ciSame(ciQty($boba['suggested_order']),3200*10000);ciSame(ciQty($cups['incoming_stock']),300*10000);ciSame(ciQty($cups['suggested_order']),100*10000);
});

ciTest('Teacher stock use consumes the earlier wings batch first and preserves the later batch',function(){
    $f=ciFixture();ciSeed($f);$item=ciItem($f,'Raw chicken wings');ciUse($f,'Raw chicken wings','500');
    $lots=$f->app->db->rows('SELECT * FROM inventory_lots WHERE inventory_id=? ORDER BY expires_on,id',[$item['id']]);
    ciSame(count($lots),2);ciSame((int)$lots[0]['quantity_remaining'],1500*10000);ciSame((int)$lots[1]['quantity_remaining'],4000*10000);ciSame(ciQty(ciItem($f,'Raw chicken wings')['current_stock']),5500*10000);
    $f->app->audit->verify();
});

ciTest('Expired sample cannot be used or received as new stock but can be recorded as waste',function(){
    $f=ciFixture();ciSeed($f);$item=ciItem($f,'Expired milk');$before=ciSnapshot($f);
    ciReject(fn()=>ciUse($f,'Expired milk','1000'),'INSUFFICIENT_USABLE_STOCK');ciSame(ciSnapshot($f),$before,'Rejected usage changed the database');
    ciReject(fn()=>$f->app->inventory->receive($f->actor('owner1'),['inventory_id'=>$item['id'],'quantity'=>'100','purchase_date'=>'2026-12-03','expires_on'=>'2026-12-04','submission_key'=>Crypto::token()]),'EXPIRED_RECEIPT');ciSame(ciSnapshot($f),$before,'Expired receipt rejection left rows behind');
    ciUse($f,'Expired milk','1000','waste');$item=ciItem($f,'Expired milk');ciSame(ciQty($item['current_stock']),0);ciSame(ciQty($item['expired_stock']),0);
    ciSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_usage_entries WHERE kind=?',['waste'])['n'],1);$f->app->audit->verify();
});

ciTest('Approving the sample request adds incoming stock without changing physical stock',function(){
    $f=ciFixture();ciSeed($f);$order=ciPo($f,'submitted');
    $f->app->purchasing->transition($f->actor('owner1'),['id'=>$order['id'],'version'=>$order['record_version'],'action'=>'approve','notes'=>'Fictional teacher approval']);
    $coffee=ciItem($f,'Coffee beans');$powder=ciItem($f,'Classic milk tea powder');
    ciSame(ciQty($coffee['current_stock']),500*10000);ciSame(ciQty($coffee['incoming_stock']),2000*10000);ciSame(ciQty($coffee['suggested_order']),500*10000);
    ciSame(ciQty($powder['current_stock']),1200*10000);ciSame(ciQty($powder['incoming_stock']),2000*10000);
    ciPo($f,'approved');$f->app->audit->verify();
});

ciTest('Teacher can complete the remaining cups delivery, with over-receipt blocked atomically',function(){
    $f=ciFixture();ciSeed($f);$order=ciPo($f,'partially_received');$line=$order['lines'][0];
    $input=['id'=>$order['id'],'version'=>$order['record_version'],'submission_key'=>Crypto::token(),'purchase_date'=>$f->clock->date(),'supplier_reference'=>'SAMPLE-TEACHER-CUPS','lines'=>[['order_line_id'=>$line['id'],'quantity'=>'301','no_expiry'=>true,'lot_code'=>'SAMPLE-CUPS-REMAINDER']]];
    $before=ciSnapshot($f);ciReject(fn()=>$f->app->purchasing->receive($f->actor('owner1'),$input),'OVER_RECEIPT');ciSame(ciSnapshot($f),$before);
    $input['lines'][0]['quantity']='300';$f->app->purchasing->receive($f->actor('owner1'),$input);
    $cups=ciItem($f,'Plastic cold-drink cups, 16 oz');ciSame(ciQty($cups['current_stock']),400*10000);ciSame(ciQty($cups['incoming_stock']),0);ciPo($f,'received');$f->app->audit->verify();
});

ciTest('Teacher count remains an observation until reviewed, then records the exact variance',function(){
    $f=ciFixture();ciSeed($f);$item=ciItem($f,'Coffee beans');
    $count=$f->app->inventory->count($f->actor('lead'),['inventory_id'=>$item['id'],'version'=>$item['record_version'],'counted_quantity'=>'480','notes'=>'Fictional teacher recount','submission_key'=>Crypto::token()]);
    ciSame(ciQty(ciItem($f,'Coffee beans')['current_stock']),500*10000);
    $f->app->inventory->applyCount($f->actor('owner1'),['id'=>$count['id'],'version'=>$item['record_version'],'reason'=>'Fictional teacher review']);
    ciSame(ciQty(ciItem($f,'Coffee beans')['current_stock']),480*10000);
    $review=$f->app->db->one('SELECT * FROM inventory_count_reviews WHERE count_id=?',[$count['id']]);ciSame((int)$review['reviewed_by'],$f->users['owner1']);
    $movement=$f->app->db->record('inventory_transactions',(int)$review['transaction_id']);ciSame((int)$movement['quantity_delta'],-20*10000);$f->app->audit->verify();
});

ciTest('Rerun after edits, usage and completed delivery preserves every row and the original manifest',function(){
    $f=ciFixture();$first=ciSeed($f);ciUse($f,'Raw chicken wings','500');ciUse($f,'Expired milk','1000','waste');
    $item=ciItem($f,'Frozen boba');$f->app->inventory->update($f->actor('owner1'),['id'=>$item['id'],'version'=>$item['record_version'],'reorder_level'=>'900','target_stock'=>'4500']);
    $po=ciPo($f,'partially_received');$f->app->purchasing->receive($f->actor('owner1'),['id'=>$po['id'],'version'=>$po['record_version'],'submission_key'=>Crypto::token(),'purchase_date'=>$f->clock->date(),'lines'=>[['order_line_id'=>$po['lines'][0]['id'],'quantity'=>'300','no_expiry'=>true]]]);
    $before=ciSnapshot($f);$inventory=$f->app->inventory->list($f->actor('owner1'));$purchasing=$f->app->purchasing->list($f->actor('owner1'));
    $second=ciSeed($f,['owner-username'=>'owner2']);ciSame($second['applied'],false);ciSame($second['replayed'],true);ciSame(Crypto::canonical($second['manifest']),Crypto::canonical($first['manifest']));
    ciSame(ciSnapshot($f),$before,'Rerun modified a database row');ciSame($f->app->inventory->list($f->actor('owner1')),$inventory);ciSame($f->app->purchasing->list($f->actor('owner1')),$purchasing);
    $f->clock->advance(9*86400);$third=ciSeed($f);ciSame(Crypto::canonical($third['manifest']),Crypto::canonical($first['manifest']),'Rerun rebased the original demonstration date');ciSame(ciSnapshot($f),$before,'Rerun reset stock or expiry dates after time passed');$f->app->audit->verify();
});

ciTest('Existing unallocated Sugar balance, supplier details, history and accounts remain unchanged',function(){
    $f=ciFixture();$db=$f->app->db;$category=$f->app->inventory->category($f->actor('lead'),['name'=>'Existing cafe supplies'])['id'];
    $item=$db->insert('inventory_items',['category_id'=>$category,'name'=>'Sugar','unit'=>'gram','current_stock'=>2000*10000,'record_version'=>7,'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    $transaction=$db->insert('inventory_transactions',['inventory_id'=>$item,'type'=>'adjustment','quantity'=>2000*10000,'quantity_delta'=>2000*10000,'balance_after'=>2000*10000,'source_key'=>'test-preserved-legacy-sugar','recorded_by'=>$f->users['lead'],'remarks'=>'Preserved synthetic legacy balance','created_at'=>$f->clock->now()]);
    $supplier=$f->app->inventory->supplier($f->actor('lead'),['name'=>'Existing cafe supplier','contact'=>'Preserved original contact','notes'=>'Preserved original note'])['id'];
    $oldItem=$db->record('inventory_items',$item);$oldTransaction=$db->record('inventory_transactions',$transaction);$oldSupplier=$db->record('suppliers',$supplier);$oldDetails=$db->one('SELECT * FROM supplier_details WHERE supplier_id=?',[$supplier]);$staff=$db->rows('SELECT * FROM staff ORDER BY id');
    ciSeed($f);
    ciSame($db->record('inventory_items',$item),$oldItem);ciSame($db->record('inventory_transactions',$transaction),$oldTransaction);ciSame($db->record('suppliers',$supplier),$oldSupplier);ciSame($db->one('SELECT * FROM supplier_details WHERE supplier_id=?',[$supplier]),$oldDetails);ciSame($db->rows('SELECT * FROM staff ORDER BY id'),$staff);
    ciSame($db->one('SELECT * FROM inventory_lots WHERE inventory_id=?',[$item]),null,'Loader fabricated an expiry date for existing Sugar');ciSame($db->one('SELECT * FROM inventory_controls WHERE inventory_id=?',[$item]),null,'Loader changed legacy stock controls');
});

ciTest('Every sample stock, count, purchase and audit action names the selected existing owner',function(){
    $f=ciFixture();ciSeed($f,['owner-username'=>'owner2']);$db=$f->app->db;$owner=$f->users['owner2'];
    foreach(['purchases'=>'recorded_by','inventory_transactions'=>'recorded_by','inventory_lots'=>'created_by','inventory_lot_movements'=>'recorded_by','inventory_counts'=>'recorded_by','inventory_count_reviews'=>'reviewed_by','inventory_purchase_orders'=>'requested_by','inventory_purchase_order_events'=>'recorded_by','inventory_po_receipts'=>'received_by','audit_events'=>'actor_id']as $table=>$column){
        $rows=$db->rows('SELECT '.$column.' AS actor FROM '.$table);ciAssert(count($rows)>0,'Expected normal records in '.$table);foreach($rows as $row)ciSame((int)$row['actor'],$owner,'Wrong actor in '.$table);
    }
    $f->app->audit->verify();
});

ciTest('The inventory report exposes sample balances, batch expiry, incoming stock and the named count reviewer',function(){
    $f=ciFixture();ciSeed($f,['owner-username'=>'owner2']);
    $report=$f->app->reports->report($f->actor('owner1'),['type'=>'inventory','from'=>$f->clock->date(),'to'=>$f->clock->date()]);
    ciSame(count($report['rows']),7);$sections=array_column($report['sections'],null,'title');
    $items=array_column($sections['CURRENT stock and reorder snapshot']['rows'],null,'name');
    ciSame((int)$items['Sample — Plastic cold-drink cups, 16 oz']['incoming_stock'],300*10000);ciSame((int)$items['Sample — Expired milk']['usable_stock'],0);
    $batches=$sections['CURRENT batch expiry snapshot']['rows'];ciSame(count($batches),9);
    foreach($batches as $batch){ciSame((int)$batch['recorded_by_id'],$f->users['owner2']);if($batch['name']==='Sample — Expired milk'){ciSame($batch['expiry_check'],'Expired');ciSame($batch['usable'],'No');}}
    $counts=$sections['Physical counts']['rows'];ciSame(count($counts),1);ciSame((int)$counts[0]['recorded_by_id'],$f->users['owner2']);ciSame((int)$counts[0]['reviewed_by_id'],$f->users['owner2']);ciSame((int)$counts[0]['applied_quantity'],1000*10000);
    foreach($sections['Movement history']['rows']as $movement)ciSame((int)$movement['recorded_by_id'],$f->users['owner2']);$f->app->audit->verify();
});

ciTest('Development environment, explicit demo billing and explicit acknowledgment are all required without side effects',function(){
    foreach([
        ['production environment',['APP_ENV'=>'production'],[]],
        ['unspecified environment',['APP_ENV'=>''],[]],
        ['test environment',['APP_ENV'=>'test'],[]],
        ['live billing flag',['BILLING_MODE'=>'live'],[]],
        ['absent billing flag',['BILLING_MODE'=>''],[]],
        ['missing confirmation',[],['confirm-demo'=>'']],
        ['false confirmation',[],['confirm-demo'=>'0']]
    ]as [$label,$config,$options]){
        $f=ciFixture();ciConfigure($f,$config);$before=ciSnapshot($f);ciReject(fn()=>ciSeed($f,$options));ciSame(ciSnapshot($f),$before,'Guard changed data: '.$label);
    }
});

ciTest('A saved non-demo billing profile blocks sample loading even if the environment says demo',function(){
    $f=ciFixture();$profile=$f->app->billing->profile();$profile['mode']='verified';
    $f->app->db->insert('billing_settings',['id'=>1,'payload'=>Crypto::canonical($profile),'record_version'=>1,'updated_by'=>$f->users['owner1'],'updated_at'=>$f->clock->now()]);
    $before=ciSnapshot($f);ciReject(fn()=>ciSeed($f));ciSame(ciSnapshot($f),$before);
});

ciTest('Missing, non-owner, inactive, unverified, unfinished and quarantined identities cannot load stock',function(){
    foreach([
        ['missing','unknown-user',[]],['lead','lead',[]],['legacy administrator','admin',[]],
        ['inactive','owner1',['status'=>'inactive']],['unverified','owner1',['email_verified_at'=>null]],
        ['unfinished','owner1',['security_ready_at'=>null]],['quarantined','owner1',['quarantine_until'=>'2099-01-01 00:00:00']]
    ]as [$label,$username,$change]){
        $f=ciFixture();if($change)$f->app->db->update('staff',$f->users[$username],$change);$before=ciSnapshot($f);
        ciReject(fn()=>ciSeed($f,['owner-username'=>$username]));ciSame(ciSnapshot($f),$before,'Rejected identity changed rows: '.$label);
    }
});

ciTest('Rerun still requires a currently usable owner and cannot use a saved manifest to bypass access checks',function(){
    $f=ciFixture();ciSeed($f);$f->app->db->update('staff',$f->users['owner1'],['status'=>'inactive']);$before=ciSnapshot($f);
    ciReject(fn()=>ciSeed($f));ciSame(ciSnapshot($f),$before);
});

ciTest('Reserved supplier and item name collisions refuse the whole load without adopting or editing records',function(){
    foreach(['supplier','item']as $kind){
        $f=ciFixture();
        if($kind==='supplier')$f->app->inventory->supplier($f->actor('lead'),['name'=>'  SAMPLE   Cafe Supply  ','contact'=>'Keep this original contact']);
        else $f->app->inventory->create($f->actor('lead'),['name'=>'Sample — Fresh milk','unit'=>'millilitre','expiry_mode'=>'none']);
        $before=ciSnapshot($f);ciReject(fn()=>ciSeed($f));ciSame(ciSnapshot($f),$before,'Collision partially loaded stock');
    }
});

ciTest('A failure after stock creation rolls back suppliers, batches, counts, reservations, audit and the load marker',function(){
    $f=ciFixture();$db=$f->app->db;
    $db->run("CREATE TRIGGER classroom_test_failure BEFORE INSERT ON inventory_purchase_orders BEGIN SELECT RAISE(ABORT,'simulated classroom write failure'); END");
    $before=ciSnapshot($f);$failed=false;
    try{ciSeed($f);}catch(Throwable $e){$failed=str_contains($e->getMessage(),'simulated classroom write failure');if(!$failed)throw $e;}
    ciAssert($failed,'Fault injection never reached the purchase-order write');ciSame(ciSnapshot($f),$before,'Failure left a partial classroom dataset or audit event');
    $db->run('DROP TRIGGER classroom_test_failure');$result=ciSeed($f);ciSame($result['applied'],true,'Rollback left an unusable partial load marker');ciSame(count(ciItems($f)),7);$f->app->audit->verify();
});

ciTest('Inventory Viewer can inspect samples but cannot change stock or approve purchasing',function(){
    $f=ciFixture();ciSeed($f);$db=$f->app->db;$db->update('staff',$f->users['cashier'],['role_id'=>6]);$viewer=$f->actor('cashier');
    ciSame(count($f->app->inventory->list($viewer)['items']),7);ciSame(count($f->app->purchasing->list($viewer)['orders']),2);$before=ciSnapshot($f);
    $item=ciItem($f,'Raw chicken wings');ciReject(fn()=>$f->app->inventory->useStock($viewer,['inventory_id'=>$item['id'],'version'=>$item['record_version'],'quantity'=>'1','kind'=>'usage','reason'=>'Must not save','submission_key'=>Crypto::token()]),'FORBIDDEN');
    $po=ciPo($f,'submitted');ciReject(fn()=>$f->app->purchasing->transition($viewer,['id'=>$po['id'],'version'=>$po['record_version'],'action'=>'approve']),'FORBIDDEN');ciSame(ciSnapshot($f),$before);
});

$root=dirname(__DIR__);$hashes=[];
foreach(['app/Tools/ClassroomInventory.php','database/classroom_inventory.json','bin/console.php','tests/classroom-inventory-v079.php','composer.json']as $file)if(is_file($root.'/'.$file))$hashes[$file]=hash_file('sha256',$root.'/'.$file);
$failed=count(array_filter($checks,static fn($check)=>!$check['pass']));
$result=['suite'=>'v0.7.9 opt-in classroom inventory','generated_at'=>gmdate('c'),'php'=>PHP_VERSION,'database'=>'native PDO SQLite','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual inventory, batch, count, purchasing and audit services on disposable SQLite. Synthetic data only. Includes full-row rollback and replay comparisons. No live data, MySQL concurrency, Docker launch, browser rendering, supplier contact or email delivery assertion.','sha256'=>$hashes,'checks'=>$checks];
$output=getenv('ECIPOMS_CLASSROOM_QA_OUTPUT')?:$root.'/docs/qa/v0.7.9/classroom-inventory-results.json';
if(!is_dir(dirname($output)))mkdir(dirname($output),0775,true);
file_put_contents($output,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$result['passed'],'failed'=>$result['failed'],'output'=>$output],JSON_THROW_ON_ERROR)."\n";
exit($failed?1:0);
