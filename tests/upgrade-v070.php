<?php
declare(strict_types=1);

// Usage: php tests/upgrade-v070.php /path/to/untouched/EC-IPOMS-v0.6.3
// Builds a real old-version fixture in another PHP process, then upgrades that same
// SQLite database. No migration is faked, deleted, or rewritten to mimic an upgrade.
use Eclissi\Core\{Config,Crypto,Database,Decimal,Migrator};
use EclissiTests\{Fixture,SqlitePdoDriver};

function upgradeTables(Database $db):array {
    return array_column($db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"),'name');
}
function upgradeHash(Database $db,string $table,string $where=''):string {
    $rows=$db->rows('SELECT * FROM `'.$table.'`'.($where!==''?' WHERE '.$where:''));
    $encoded=array_map(static fn($r)=>Crypto::canonical($r),$rows);sort($encoded,SORT_STRING);
    return hash('sha256',implode("\n",$encoded));
}
function upgradeHashes(Database $db,array $tables):array {
    $out=[];foreach($tables as $t)$out[$t]=upgradeHash($db,$t);return $out;
}

if(($argv[1]??'')==='--seed'){
    $baseline=$argv[2];$temporary=$argv[3];
    require $baseline.'/bootstrap.php';require $baseline.'/tests/Fixtures.php';
    $f=new Fixture($temporary.'/legacy.sqlite');$a=$f->app;$lead=$f->actor('lead');$owner=$f->actor('owner1');
    if(array_column($a->db->rows('SELECT id FROM schema_migrations ORDER BY id'),'id')!==['001_initial','002_pos_access','003_small_cafe','004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory'])throw new RuntimeException('The baseline is not an untouched v0.6.3 schema.');
    $item=$a->inventory->create($lead,['name'=>'Synthetic retained chicken ingredient','unit'=>'gram','reorder_level'=>'100'])['id'];
    $supplier=$a->inventory->supplier($lead,['name'=>'Synthetic retained supplier','contact'=>'09000000000'])['id'];
    $a->inventory->receive($lead,['inventory_id'=>$item,'supplier_id'=>$supplier,'quantity'=>'321.25','unit_cost'=>'0.05','supplier_reference'=>'OLD-RECEIPT-1','submission_key'=>Crypto::token()]);
    $row=$a->db->record('inventory_items',$item);
    $a->inventory->useStock($lead,['inventory_id'=>$item,'version'=>$row['record_version'],'quantity'=>'100','kind'=>'usage','reason'=>'Synthetic recorded preparation before upgrade','submission_key'=>Crypto::token()]);
    $row=$a->db->record('inventory_items',$item);
    $a->inventory->count($lead,['inventory_id'=>$item,'version'=>$row['record_version'],'counted_quantity'=>'220','notes'=>'Synthetic unreviewed stock observation','submission_key'=>Crypto::token()]);
    $a->reports->open($lead,['opening_float'=>'500']);$table=$a->catalog->table($owner,['table_number'=>1])['id'];
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic retained Unli package','category'=>'Tests','price'=>19900,'is_unli'=>1]);
    $order=$a->pos->create($lead,['items'=>[['menu_item_id'=>$menu,'quantity'=>2]],'submission_key'=>Crypto::token()]);
    $a->pos->setBuyer($lead,['order_id'=>$order['id'],'version'=>1,'buyer'=>['name'=>'Synthetic retained buyer','address'=>'Synthetic address']]);
    $row=$a->db->record('customer_orders',$order['id']);
    $paid=$a->pos->pay($lead,['id'=>$order['id'],'version'=>$row['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$row['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);
    $a->pos->invoice($lead,$paid['payment_id']);
    $session=$a->db->one('SELECT * FROM dining_sessions WHERE order_id=?',[$order['id']]);$f->registerDiners((int)$session['id']);
    $flavor=$a->db->insert('flavors',['name'=>'Synthetic retained flavor']);$batch=$a->db->one('SELECT * FROM initial_batches WHERE session_id=?',[$session['id']]);
    // This runs under untouched v0.6.3: retain its earlier one-flavor allocation
    // so migration verifies historical quantities rather than rewriting them to new rules.
    $a->sessions->setInitialFlavors($lead,['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>$flavor,'pieces'=>$batch['expected_pieces']]]]);
    foreach(['in_progress','ready','served']as $state){$batch=$a->db->record('initial_batches',$batch['id']);$a->sessions->updateInitial($lead,['id'=>$batch['id'],'version'=>$batch['record_version'],'status'=>$state,'handoff_confirmed'=>true]);}
    // Later order has a numerically smaller cashier ID: migration must use the
    // earliest order's employee, not independently take MIN(cashier_id).
    $opening=$a->db->record('customer_orders',$order['id']);$f->clock->advance(61);$laterActor=$f->actor('cashier');
    $later=$a->pos->create($laterActor,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $laterRow=$a->db->record('customer_orders',$later['id']);
    $laterPaid=$a->pos->pay($laterActor,['id'=>$later['id'],'version'=>$laterRow['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$laterRow['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);
    $a->pos->invoice($laterActor,$laterPaid['payment_id']);
    $laterSession=$a->db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$later['id']]);$f->registerDiners((int)$laterSession['id']);
    $a->governance->propose($lead,['action'=>'order.edit','target_id'=>$order['id'],'target_version'=>$a->db->record('customer_orders',$order['id'])['record_version'],'payload'=>['items'=>[['menu_item_id'=>$menu,'quantity'=>2]]],'reason'=>'Synthetic preserved proposal']);
    $tables=upgradeTables($a->db);$snapshot=['tables'=>$tables,'hashes'=>upgradeHashes($a->db,$tables),'roles'=>upgradeHash($a->db,'roles'),'markers'=>$a->db->rows('SELECT * FROM schema_migrations ORDER BY id'),'stock_item'=>$item,'table'=>$table,'session'=>$session['id'],'opening_actor'=>(int)$opening['cashier_id'],'opening_time'=>$opening['created_at'],'clock'=>$f->clock->timestamp(),'audit_events'=>$a->audit->verify()['events']];
    file_put_contents($temporary.'/config.json',json_encode($a->config->all(),JSON_THROW_ON_ERROR));chmod($temporary.'/config.json',0600);
    file_put_contents($temporary.'/snapshot.json',json_encode($snapshot,JSON_THROW_ON_ERROR));chmod($temporary.'/snapshot.json',0600);
    echo "Original v0.6.3 fixture created with real receipts, usage, counts, payment, encrypted buyer, invoice, named diners and running timers.\n";
    exit(0);
}

$baseline=rtrim((string)($argv[1]??getenv('ECIPOMS_BASELINE_ROOT')?:''),'/');
if($baseline===''||!is_file($baseline.'/app/Core/Migrator.php')){
    fwrite(STDERR,"Supply the untouched v0.6.3 source directory to run the preservation check.\n");exit(2);
}
require dirname(__DIR__).'/bootstrap.php';require __DIR__.'/Fixtures.php';
$temporary=sys_get_temp_dir().'/ec-ipoms-upgrade-'.bin2hex(random_bytes(8));mkdir($temporary,0700,true);
$results=[];
function upgradeCheck(string $name,callable $fn):void {
    global $results;
    try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: ".$e->getMessage()."\n";}
}
function upgradeEqual(mixed $a,mixed $b,string $label):void {if($a!==$b)throw new RuntimeException($label.' differs.');}
try{
    $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--seed',$baseline,$temporary],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot start the isolated baseline process.');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
    if($code!==0)throw new RuntimeException('The untouched baseline fixture failed: '.$error.$output);
    echo $output;
    $before=json_decode(file_get_contents($temporary.'/snapshot.json'),true,512,JSON_THROW_ON_ERROR);
    $cfg=new Config(json_decode(file_get_contents($temporary.'/config.json'),true,512,JSON_THROW_ON_ERROR));
    $db=new Database(new SqlitePdoDriver($temporary.'/legacy.sqlite'));
    upgradeCheck('New maintenance blocker reader works on the untouched old schema before migration',function()use($db,$before){
        upgradeEqual(in_array('table_visits',upgradeTables($db),true),false,'New tables are absent before migration');
        $blockers=Eclissi\Tools\OperationalState::blockers($db);
        upgradeEqual(array_column($blockers,'count','code'),['OPEN_DAY'=>1,'DINING_GROUPS'=>2,'INITIAL_KITCHEN'=>1],'Original operational blockers');
        upgradeEqual(upgradeHashes($db,$before['tables']),$before['hashes'],'Maintenance blocker read preservation');
    });
    upgradeCheck('Read-only preflight recognizes all nine original migrations and four additive upgrades',function()use($db,$cfg,$before){
        $pre=Migrator::preflight($db,$cfg);upgradeEqual($pre['pending_migrations'],['010_staff_access','011_inventory_operations','012_table_service','013_owner_access'],'Pending migration list');
        upgradeEqual(upgradeHashes($db,$before['tables']),$before['hashes'],'Preflight row preservation');
    });
    Migrator::migrate($db,$cfg);
    upgradeCheck('Maintenance checks retain old blockers and add the adopted table visit after migration',function()use($db){
        $blockers=Eclissi\Tools\OperationalState::blockers($db);
        upgradeEqual(array_column($blockers,'count','code'),['OPEN_DAY'=>1,'DINING_GROUPS'=>2,'INITIAL_KITCHEN'=>1,'TABLE_VISITS'=>1],'Post-upgrade operational blockers');
    });
    upgradeCheck('Every existing business, staff, security, inventory and financial row is preserved',function()use($db,$before){
        foreach($before['tables']as $table){
            if(in_array($table,['roles','schema_migrations'],true))continue;
            upgradeEqual(upgradeHash($db,$table),$before['hashes'][$table],$table);
        }
        upgradeEqual(upgradeHash($db,'roles','id<=4'),$before['roles'],'Original roles');
        upgradeEqual($db->rows("SELECT * FROM schema_migrations WHERE id<='009_manual_inventory' ORDER BY id"),$before['markers'],'Original migration markers');
    });
    upgradeCheck('Inventory starts unclassified without fabricated lots, expiry dates or purchase orders',function()use($db,$cfg,$before){
        foreach(['inventory_lots','inventory_lot_movements','inventory_controls','inventory_purchase_orders','inventory_po_receipts']as $table)upgradeEqual((int)$db->one('SELECT COUNT(*) AS n FROM '.$table)['n'],0,$table.' starting rows');
        upgradeEqual((int)$db->record('inventory_items',$before['stock_item'])['current_stock'],2212500,'Preserved physical stock');
        $clock=new EclissiTests\TestClock();$clock->time=$before['clock'];$a=new Eclissi\Application($cfg,$db,$clock,new EclissiTests\TestFactors());
        $owner=$a->gate->user((int)$db->one('SELECT id FROM staff WHERE is_owner=1 ORDER BY id LIMIT 1')['id']);
        $items=array_column($a->inventory->list($owner)['items'],null,'id');
        upgradeEqual($items[$before['stock_item']]['unallocated_stock'],2212500,'Explicit unverified stock');
        upgradeEqual($items[$before['stock_item']]['usable_stock'],0,'Unverified stock is excluded from preparation');
        upgradeEqual((int)$db->one('SELECT COUNT(*) AS n FROM inventory_lots')['n'],0,'Read did not manufacture batches');
    });
    upgradeCheck('New table visits adopt the open group without rewriting its paid entitlement or diner clocks',function()use($db,$before){
        $visit=$db->one('SELECT * FROM table_visits WHERE active_table_id=?',[$before['table']]);
        if(!$visit)throw new RuntimeException('Open table has no adopted visit.');
        upgradeEqual((int)$db->one('SELECT COUNT(*) AS n FROM table_visit_orders WHERE visit_id=?',[$visit['id']])['n'],2,'Preserved order linkage');
        upgradeEqual((int)$visit['opened_by'],$before['opening_actor'],'Earliest order employee');
        upgradeEqual($visit['opened_at'],$before['opening_time'],'Earliest order timestamp');
        foreach(['dining_sessions','dining_diners','session_entitlements','initial_batches','payments','invoice_snapshots']as $table)upgradeEqual(upgradeHash($db,$table),$before['hashes'][$table],$table);
    });
    upgradeCheck('A repeated upgrade changes no rows and the original audit chain still verifies',function()use($db,$cfg,$before){
        $tables=upgradeTables($db);$once=upgradeHashes($db,$tables);Migrator::migrate($db,$cfg);upgradeEqual(upgradeHashes($db,$tables),$once,'Repeated upgrade');
        $audit=new Eclissi\Core\Audit($db,$cfg,new Eclissi\Core\Clock());upgradeEqual($audit->verify()['events'],$before['audit_events'],'Audit chain');
        upgradeEqual(count($db->rows('SELECT id FROM roles')),6,'Explicit role additions');
    });
}catch(Throwable $e){$results[]=['name'=>'Original-to-new upgrade rehearsal','pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo 'FAIL '.$e->getMessage()."\n";}
finally{
    unset($db);foreach(glob($temporary.'/*')?:[]as $file)if(is_file($file))unlink($file);rmdir($temporary);
}
$passed=count(array_filter($results,static fn($r)=>$r['pass']));
file_put_contents(__DIR__.'/upgrade-v070-results.json',json_encode(['suite'=>'Untouched v0.6.3 to v0.7.0 preservation rehearsal','passed'=>$passed,'total'=>count($results),'checks'=>$results,'scope'=>'Original source creates a populated SQLite database; new source migrates the same database. Target MySQL upgrade and backup restoration still require deployment rehearsal.'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo "$passed/".count($results)." passed\n";exit($passed===count($results)?0:1);
