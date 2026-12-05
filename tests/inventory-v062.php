<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Decimal,Migrator,Problem};
use Eclissi\Modules\{CatalogImport,DefenseSetup};
use Eclissi\Tools\{CafeCatalogUpgrade,Installer,ManualInventorySetup};
use EclissiTests\{Fixture,SqlitePdoDriver,TestClock,TestFactors};

$results=[];
function miTest(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: ".$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine()."\n";}}
function miSame(mixed $a,mixed $b):void {if($a!==$b)throw new RuntimeException('Expected '.json_encode($b).' got '.json_encode($a));}
function miTrue(bool $v,string $m='Assertion failed'):void {if(!$v)throw new RuntimeException($m);}
function miReject(callable $fn,string $type):void {try{$fn();}catch(Problem $e){miSame($e->type,$type);return;}throw new RuntimeException('Expected '.$type);}
function miItem(Fixture $f,string $name='Synthetic ingredients',string $unit='gram',string $quantity='1000'):int {$id=$f->app->inventory->create($f->actor('lead'),['name'=>$name,'unit'=>$unit])['id'];if($quantity!=='0')$f->app->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>$quantity,'submission_key'=>Crypto::token()]);return $id;}
/** Explicit preserved-record fixture; never part of an installation seed. */
function miOpening(Fixture $f,int $id,int $quantity,string $key):void {$a=$f->app;$a->db->transaction(function()use($f,$a,$id,$quantity,$key){$item=$a->db->record('inventory_items',$id);$a->db->update('inventory_items',$id,['current_stock'=>$quantity,'record_version'=>(int)$item['record_version']+1]);$a->db->insert('inventory_transactions',['inventory_id'=>$id,'type'=>'opening','quantity'=>$quantity,'quantity_delta'=>$quantity,'balance_after'=>$quantity,'source_key'=>$key,'recorded_by'=>$f->users['lead'],'remarks'=>'Synthetic preserved earlier seed','created_at'=>$f->clock->now()]);});}
function miUse(Fixture $f,int $id,array $data=[]):array {return ['inventory_id'=>$id,'version'=>$f->app->db->record('inventory_items',$id)['record_version'],'quantity'=>'250','kind'=>'usage','reason'=>'Synthetic actual issue to kitchen','submission_key'=>Crypto::token(),...$data];}
function miSnapshot(Database $db,array $tables):array {$out=[];foreach($tables as $t)$out[$t]=$db->rows('SELECT * FROM '.$t.' ORDER BY 1');return $out;}
function miPay(Fixture $f,int $id,?int $table=null):array {$o=$f->app->db->record('customer_orders',$id);return $f->app->pos->pay($f->actor('lead'),['id'=>$id,'version'=>$o['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);}
function miSession(Fixture $f):int {
    $a=$f->app;$db=$a->db;CafeCatalogUpgrade::run($a);$a->reports->open($f->actor('lead'),['opening_float'=>'0']);$table=$a->catalog->table($f->actor('owner1'),['table_number'=>1])['id'];
    $menu=$db->one("SELECT id FROM menu_items WHERE name='Unli Wings + Rice + Drinks + Fries — Regular'");
    $order=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu['id'],'quantity'=>2]],'submission_key'=>Crypto::token()]);miPay($f,$order['id'],$table);
    $s=$db->one('SELECT * FROM dining_sessions WHERE order_id=?',[$order['id']]);$f->registerDiners((int)$s['id']);
    $batch=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$s['id']]);$flavor=$db->one("SELECT id FROM flavors WHERE name='Original'");
    $a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>$batch['expected_pieces']]]]);
    foreach(['in_progress','ready','served']as $status){$b=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status,'handoff_confirmed'=>true]);}
    return (int)$s['id'];
}
function miRefill(Fixture $f,int $sid,string $kind):array {$db=$f->app->db;$data=['session_id'=>$sid,'kind'=>$kind,'diner_ids'=>$f->dinerIds($sid,$kind),'submission_key'=>Crypto::token()];if($kind==='wings')$data['flavors']=[['flavor_id'=>$db->one("SELECT id FROM flavors WHERE name='Original'")['id'],'pieces'=>4]];else $data['quantity']=1;if($kind==='fries')$data['flavor_id']=$db->one("SELECT f.id FROM flavors f JOIN flavor_profiles p ON p.flavor_id=f.id WHERE p.family='fries' AND p.display_name='Cheese'")['id'];return $f->app->sessions->logRefill($f->actor('lead'),$data);}
function miPrepare(Fixture $f,int $refill):void {foreach(['in_progress','completed']as $status){$r=$f->app->db->record('refill_requests',$refill);$f->app->sessions->updateRefill($f->actor('lead'),['id'=>$refill,'version'=>$r['record_version'],'status'=>$status]);}}

miTest('009 migration adds only its new tables and preserves every installed row',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;miItem($f,'Retained actual test stock','gram','321.25');
    foreach(array_reverse(array_keys(require dirname(__DIR__).'/database/009_manual_inventory.php'))as $t)$db->run('DROP TABLE '.$t);
    $db->run("DELETE FROM schema_migrations WHERE id='009_manual_inventory'");
    $tables=array_column($db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' AND name<>'schema_migrations' ORDER BY name"),'name');$before=miSnapshot($db,$tables);
    Migrator::migrate($db,$a->config);miSame(miSnapshot($db,$tables),$before);
    $markers=$db->rows('SELECT * FROM schema_migrations ORDER BY id');Migrator::migrate($db,$a->config);miSame($db->rows('SELECT * FROM schema_migrations ORDER BY id'),$markers);
});
miTest('Fresh installer, owner account and prepare-cafe have no invented stock or recipes',function(){
    $seed=new Fixture();$cfg=new Config([...$seed->app->config->all(),'APP_ENV'=>'development','DEMO_OWNER_SHOWCASE'=>'1']);$db=new Database(new SqlitePdoDriver(':memory:'));Migrator::migrate($db,$cfg);$a=new Application($cfg,$db,new TestClock(),new TestFactors());
    $root=sys_get_temp_dir().'/ec-ipoms-v062-'.bin2hex(random_bytes(6));mkdir($root,0700,true);
    try{
        Installer::demo($a,$root);miSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_items')['n'],0);Installer::demoOwner($a,$root);$r=CafeCatalogUpgrade::run($a);
        miSame((int)$db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],94);miSame($r['summary']['source_items'],91);miSame($r['inventory_setup']['summary']['created'],101);
        miSame((int)$db->one('SELECT SUM(current_stock) AS n FROM inventory_items')['n'],0);miSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);miSame((int)$db->one('SELECT COUNT(*) AS n FROM purchases')['n'],0);
        miSame((int)$db->one('SELECT COUNT(*) AS n FROM stock_mappings')['n'],0);miSame((int)$db->one('SELECT COUNT(*) AS n FROM service_stock_mappings')['n'],0);
        miSame((int)$db->one("SELECT COUNT(*) AS n FROM inventory_items WHERE lower(name) IN ('cooked rice','rice portions','bottled drinks','prepared iced tea')")['n'],0);
        miSame($r['classroom_defaults']['status'],'applied');miSame($r['classroom_defaults']['summary']['sample_inventory_ids'],[]);
        $owner=$a->gate->user((int)$db->one("SELECT id FROM staff WHERE username='demoowner'")['id']);$p=$a->defense->preview($owner);miSame($p['already_applied'],true);
        miTrue($a->audit->verify()['events']>0);
    }finally{foreach(['demo-access.json','demo-owner-access.json']as $file)if(is_file($root.'/storage/private/'.$file))unlink($root.'/storage/private/'.$file);if(is_dir($root.'/storage/private'))rmdir($root.'/storage/private');if(is_dir($root.'/storage'))rmdir($root.'/storage');rmdir($root);}
});
miTest('Menu setup preserves all supplied prices, 19 flavors and independent serving labels',function(){
    $f=new Fixture();$a=$f->app;CafeCatalogUpgrade::run($a);
    foreach(CatalogImport::source()['items']as $m){$saved=$a->db->one('SELECT * FROM menu_items WHERE name=?',[$m['name']]);miSame((int)$saved['price'],(int)$m['price_pesos']*100);miSame((int)$saved['stock_tracked'],0);}
    miSame((int)$a->db->one('SELECT COUNT(*) AS n FROM flavors')['n'],19);miSame(array_column($a->db->rows('SELECT * FROM service_portions ORDER BY service_kind'),'portion_label'),['Drink serving','Fries portion','Rice portion']);
    miSame($a->catalog->menu($f->actor('lead'))['inventory_mode'],'manual');
});
miTest('Zero-stock proposals cover purchased materials and flag definitions for review without alerts',function(){
    $f=new Fixture();$r=CafeCatalogUpgrade::run($f->app);$list=$f->app->inventory->list($f->actor('lead'));$names=array_column($list['items'],'name');
    foreach(['Raw chicken wings','Uncooked rice','Frozen boba / tapioca pearls','Classic milk tea powder','Plastic cold-drink cups','Frozen potato fries','Coffee beans','Dry pasta','Pizza bases / dough']as $n)miTrue(in_array($n,$names,true),$n.' missing');
    foreach($list['items']as $item){miSame((int)$item['current_stock'],0);miSame((int)$item['reorder_level'],0);miSame($item['suggested_definition'],true);}
    miSame($list['tracking_mode'],'manual');miTrue(!isset($list['recipe_coverage']));miSame($list['usage_entries'],[]);
});
miTest('Repeat setup retains edits, exact units, nonzero balances and receiving records',function(){
    $f=new Fixture();$a=$f->app;$id=miItem($f,'Uncooked rice','gram','321.25');$before=$a->db->record('inventory_items',$id);CafeCatalogUpgrade::run($a);miSame($a->db->record('inventory_items',$id),$before);
    $boba=$a->db->one("SELECT * FROM inventory_items WHERE name='Frozen boba / tapioca pearls'");$a->inventory->update($f->actor('lead'),['id'=>$boba['id'],'version'=>$boba['record_version'],'name'=>'Our actual frozen boba']);
    $tables=['inventory_items','inventory_item_setup','inventory_transactions','purchases','catalog_setup_runs','audit_events'];$snapshot=miSnapshot($a->db,$tables);$r=CafeCatalogUpgrade::run($a);miSame($r['inventory_setup']['replayed'],true);miSame(miSnapshot($a->db,$tables),$snapshot);
});
miTest('A conflicting same-name unit is preserved and reported instead of duplicated or converted',function(){
    $f=new Fixture();$id=miItem($f,'Eggs','gram','123');$before=$f->app->db->record('inventory_items',$id);$r=ManualInventorySetup::run($f->app);miSame($f->app->db->record('inventory_items',$id),$before);miSame((int)$f->app->db->one("SELECT COUNT(*) AS n FROM inventory_items WHERE name='Eggs'")['n'],1);miTrue(count($r['summary']['review_needed'])===1);
});
miTest('Known legacy wing stock keeps its name, piece unit and history instead of becoming grams',function(){
    $f=new Fixture();$a=$f->app;$id=miItem($f,'Wings','piece','0');miOpening($f,$id,200000,'demo:opening:1');$before=$a->db->record('inventory_items',$id);ManualInventorySetup::run($a);
    miSame($a->db->record('inventory_items',$id),$before);miSame((int)$a->db->one("SELECT COUNT(*) AS n FROM inventory_items WHERE name='Raw chicken wings'")['n'],0);miSame($a->db->one('SELECT origin FROM inventory_item_setup WHERE inventory_id=?',[$id])['origin'],'matched_existing');
});
miTest('Old cooked rice and bottled examples remain intact, marked historical; unused zero examples archive safely',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;CatalogImport::source();(new CatalogImport($db,$a->clock,$a->gate,$a->audit))->ensureSupplied();
    $rice=miItem($f,'Rice portions','portion','0');miOpening($f,$rice,50000,'demo:opening:2');
    $bottles=miItem($f,'Bottled drinks','bottle','0');miOpening($f,$bottles,20000,'demo:opening:3');
    $cooked=miItem($f,'Cooked rice','gram','0');$tea=miItem($f,'Prepared iced tea','millilitre','500');$portion=$db->one("SELECT id FROM service_portions WHERE service_kind='rice'");$mapping=$db->insert('service_stock_mappings',['portion_id'=>$portion['id'],'inventory_id'=>$cooked,'quantity_per_portion'=>1800000]);
    $db->insert('catalog_imports',['source_key'=>DefenseSetup::SOURCE_KEY,'source_hash'=>str_repeat('a',64),'plan_hash'=>str_repeat('b',64),'applied_by'=>$f->users['owner1'],'applied_at'=>$f->clock->now(),'summary_json'=>Crypto::canonical(['sample_inventory_ids'=>['rice'=>$cooked,'drinks'=>$tea]])]);
    $old=[$db->record('inventory_items',$rice),$db->record('inventory_items',$bottles),$db->record('inventory_items',$tea)];$history=miSnapshot($db,['inventory_transactions','purchases','service_stock_mappings']);ManualInventorySetup::run($a);
    miSame([$db->record('inventory_items',$rice),$db->record('inventory_items',$bottles),$db->record('inventory_items',$tea)],$old);miSame(miSnapshot($db,['inventory_transactions','purchases','service_stock_mappings']),$history);miSame($db->record('inventory_items',$cooked)['status'],'inactive');
    $items=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id');foreach([$rice,$bottles,$cooked,$tea]as $id)miSame($items[$id]['legacy_sample'],true);
});
miTest('Lead records actual fractional ingredient use without a fresh owner factor',function(){
    $f=new Fixture();$id=miItem($f);$actor=$f->actor('lead');unset($actor['factor_at']);$result=$f->app->inventory->useStock($actor,miUse($f,$id,['quantity'=>'125.125']));miSame($result['balance_after'],8748750);miSame($result['replayed'],false);
    $row=$f->app->db->one("SELECT * FROM inventory_transactions WHERE type='usage'");miSame((int)$row['quantity_delta'],-1251250);miSame((int)$row['recorded_by'],$f->users['lead']);miTrue($f->app->audit->verify()['events']>0);
});
miTest('Usage retries retain the exact original result without a second ledger movement',function(){
    $f=new Fixture();$id=miItem($f);$input=miUse($f,$id);$first=$f->app->inventory->useStock($f->actor('lead'),$input);$f->app->inventory->useStock($f->actor('lead'),miUse($f,$id,['kind'=>'waste','quantity'=>'10','reason'=>'Synthetic spoilage']));$replay=$f->app->inventory->useStock($f->actor('lead'),$input);
    miSame($replay['replayed'],true);miSame($replay['balance_after'],$first['balance_after']);miSame($replay['version'],$first['version']);miSame((int)$f->app->db->one("SELECT COUNT(*) AS n FROM inventory_transactions WHERE type='usage'")['n'],1);
});
miTest('Changed amount, kind, reason, actor or inventory cannot reuse a stock-use key',function(){
    $f=new Fixture();$id=miItem($f);$other=miItem($f,'Other synthetic ingredient');$data=miUse($f,$id);$f->app->inventory->useStock($f->actor('lead'),$data);
    foreach([['quantity'=>'251'],['kind'=>'waste'],['reason'=>'A different event'],['inventory_id'=>$other]]as $change)miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),[...$data,...$change]),'IDEMPOTENCY_CONFLICT');
    miReject(fn()=>$f->app->inventory->useStock($f->actor('cashier'),$data),'IDEMPOTENCY_CONFLICT');
});
miTest('Stale use is rejected and reservation rolls back with no stock change',function(){
    $f=new Fixture();$id=miItem($f);$input=miUse($f,$id);$f->app->inventory->useStock($f->actor('lead'),miUse($f,$id));$before=miSnapshot($f->app->db,['inventory_items','inventory_usage_entries','inventory_transactions','audit_events']);
    miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),$input),'STALE_RECORD');miSame(miSnapshot($f->app->db,array_keys($before)),$before);
});
miTest('Waste cannot overdraw stock and a failed key remains retryable',function(){
    $f=new Fixture();$id=miItem($f);$input=miUse($f,$id,['kind'=>'waste','quantity'=>'1001']);miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),$input),'INSUFFICIENT_STOCK');miSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_usage_entries')['n'],0);
    $r=$f->app->inventory->useStock($f->actor('lead'),[...$input,'quantity'=>'1000']);miSame($r['balance_after'],0);miSame($f->app->db->one("SELECT type FROM inventory_transactions ORDER BY id DESC")['type'],'waste');
});
miTest('Usage validates positive decimal quantities, whole counted units, required reason and active status',function(){
    $f=new Fixture();$id=miItem($f,'Synthetic cups','piece','20');
    foreach([['quantity'=>'0','type'=>'QUANTITY'],['quantity'=>'-1','type'=>'DECIMAL'],['quantity'=>'0.5','type'=>'WHOLE_STOCK_UNIT'],['reason'=>'','type'=>'INPUT']]as $v){$type=$v['type'];unset($v['type']);miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),miUse($f,$id,$v)),$type);}
    $empty=miItem($f,'Empty archived stock','gram','0');$f->app->inventory->update($f->actor('lead'),['id'=>$empty,'version'=>1,'status'=>'inactive']);miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),miUse($f,$empty,['quantity'=>'1'])),'INVENTORY');
    miReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),['inventory_id'=>999999,'version'=>1,'quantity'=>'1','kind'=>'usage','reason'=>'Synthetic missing item','submission_key'=>Crypto::token()]),'NOT_FOUND');
});
miTest('Usage paging, operator identity and balances reconcile with the ledger',function(){
    $f=new Fixture();$id=miItem($f);for($n=0;$n<3;$n++)$f->app->inventory->useStock($f->actor('lead'),miUse($f,$id,['quantity'=>'1','kind'=>$n===2?'waste':'usage']));
    $r=$f->app->inventory->list($f->actor('lead'),['usage_page_size'=>2]);miSame(count($r['usage_entries']),2);miSame($r['usage_page']['total'],3);miSame($r['usage_page']['has_more'],true);miSame($r['usage_entries'][0]['recorded_by_name'],'Lead Test');
    miSame((int)$f->app->db->record('inventory_items',$id)['current_stock'],(int)$f->app->db->one('SELECT SUM(quantity_delta) AS n FROM inventory_transactions WHERE inventory_id=?',[$id])['n']);
});
miTest('Physical counts remain observations and Lead cannot perform owner balance corrections',function(){
    $f=new Fixture();$id=miItem($f);$a=$f->app;$before=$a->db->record('inventory_items',$id);$a->inventory->count($f->actor('lead'),['inventory_id'=>$id,'version'=>$before['record_version'],'counted_quantity'=>'900','notes'=>'Synthetic observation','submission_key'=>Crypto::token()]);miSame($a->db->record('inventory_items',$id),$before);
    miReject(fn()=>$a->inventory->adjust($f->actor('lead'),['id'=>$id,'version'=>$before['record_version'],'delta'=>'100','type'=>'adjustment']),'FORBIDDEN');
});
miTest('Saving a proposed definition records human review without creating stock',function(){
    $f=new Fixture();ManualInventorySetup::run($f->app);$item=$f->app->db->one("SELECT * FROM inventory_items WHERE name='Uncooked rice'");$f->app->inventory->update($f->actor('lead'),['id'=>$item['id'],'version'=>$item['record_version'],'name'=>'Actual uncooked rice product']);$items=array_column($f->app->inventory->list($f->actor('lead'))['items'],null,'id');miSame($items[$item['id']]['suggested_definition'],false);miTrue($items[$item['id']]['definition_reviewed_at']!==null);miSame((int)$items[$item['id']]['current_stock'],0);
});
miTest('Historical recipes no longer stop zero-stock item archiving and remain unchanged',function(){
    $f=new Fixture();$a=$f->app;$id=miItem($f,'Retained recipe stock','gram','0');$menu=$a->db->insert('menu_items',['name'=>'Retained dish','category'=>'Food','price'=>100]);$mapping=$a->db->insert('stock_mappings',['menu_item_id'=>$menu,'inventory_id'=>$id,'quantity_per_unit'=>10000]);$old=$a->db->record('stock_mappings',$mapping);$a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'inactive']);miSame($a->db->record('stock_mappings',$mapping),$old);miSame($a->db->record('inventory_items',$id)['status'],'inactive');
});
miTest('Manual menu availability stores an explanation, rejects stale edits and clears it on reavailability',function(){
    $f=new Fixture();$a=$f->app;CafeCatalogUpgrade::run($a);$m=$a->db->one("SELECT * FROM menu_items WHERE name='Classic Milk Tea'");$r=$a->catalog->setAvailability($f->actor('lead'),['id'=>$m['id'],'version'=>$m['record_version'],'status'=>'unavailable','reason'=>'Boba delivery is delayed']);miSame($r['availability_reason'],'Boba delivery is delayed');
    $items=array_column($a->catalog->menu($f->actor('lead'))['items'],null,'id');miSame($items[$m['id']]['availability_reason'],'Boba delivery is delayed');miReject(fn()=>$a->catalog->setAvailability($f->actor('lead'),['id'=>$m['id'],'version'=>$m['record_version'],'status'=>'available']),'STALE_RECORD');
    $r=$a->catalog->setAvailability($f->actor('lead'),['id'=>$m['id'],'version'=>$r['version'],'status'=>'available','reason'=>'Old reason must clear']);miSame($r['availability_reason'],'');
});
miTest('Ordinary sales work without recipe stock, preserve old mappings, and respect manual unavailability',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;CafeCatalogUpgrade::run($a);$a->reports->open($f->actor('lead'),['opening_float'=>'0']);$m=$db->one("SELECT * FROM menu_items WHERE name='Basket of Wings — 5 pieces, 1 flavor'");$wing=$db->one("SELECT * FROM inventory_items WHERE name='Raw chicken wings'");$flavor=$db->one("SELECT id FROM flavors WHERE name='Original'");
    $db->update('menu_items',(int)$m['id'],['stock_tracked'=>1]);$map=$db->insert('stock_mappings',['menu_item_id'=>$m['id'],'inventory_id'=>$wing['id'],'quantity_per_unit'=>50000]);$old=$db->record('stock_mappings',$map);
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$m['id'],'quantity'=>2,'options'=>['flavor_id'=>$flavor['id']]]],'submission_key'=>Crypto::token()]);miSame((int)$db->one('SELECT stock_tracked FROM order_items WHERE order_id=?',[$o['id']])['stock_tracked'],0);miPay($f,$o['id']);miSame($db->record('stock_mappings',$map),$old);miSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);
    $a->catalog->setAvailability($f->actor('lead'),['id'=>$m['id'],'version'=>$m['record_version'],'status'=>'unavailable','reason'=>'Raw wing delivery delayed']);miReject(fn()=>$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$m['id'],'quantity'=>1,'options'=>['flavor_id'=>$flavor['id']]]],'submission_key'=>Crypto::token()]),'UNAVAILABLE');
});
miTest('Initial service and every refill kind work at zero stock without ingredient dependencies',function(){
    $f=new Fixture();$sid=miSession($f);foreach(['wings','rice','drinks','fries']as $kind){$r=miRefill($f,$sid,$kind);miSame($r['inventory_mode'],'manual');miPrepare($f,$r['id']);}
    miSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);miSame((int)$f->app->db->one('SELECT SUM(current_stock) AS n FROM inventory_items')['n'],0);miSame((int)$f->app->db->one("SELECT COUNT(*) AS n FROM refill_requests WHERE status='completed'")['n'],4);
});
miTest('Serving-label edits preserve recipes; an accepted request keeps its label and new unavailable requests stop',function(){
    $f=new Fixture();$sid=miSession($f);$a=$f->app;$db=$a->db;$portion=$db->one("SELECT * FROM service_portions WHERE service_kind='rice'");$raw=$db->one("SELECT id FROM inventory_items WHERE name='Uncooked rice'");$map=$db->insert('service_stock_mappings',['portion_id'=>$portion['id'],'inventory_id'=>$raw['id'],'quantity_per_portion'=>1230000]);$old=$db->record('service_stock_mappings',$map);$r=miRefill($f,$sid,'rice');
    $a->catalog->savePortion($f->actor('owner1'),['id'=>$portion['id'],'version'=>$portion['record_version'],'portion_label'=>'Rice refill bowl','status'=>'inactive']);miSame($db->record('service_stock_mappings',$map),$old);miPrepare($f,$r['id']);$detail=$db->one('SELECT * FROM refill_service_details WHERE refill_id=?',[$r['id']]);miSame($detail['portion_label'],'Rice portion');miSame(json_decode($detail['recipe_snapshot'],true)['inventory_mode'],'manual');miReject(fn()=>miRefill($f,$sid,'rice'),'PORTION_UNAVAILABLE');
});
miTest('Retired recipe-writing paths reject changes instead of deleting historical recipes',function(){
    $f=new Fixture();$a=$f->app;foreach(['saveRecipe','saveFlavorRecipe','savePortionApproved']as $method)miReject(fn()=>$a->catalog->$method($f->actor('owner1'),[]),'MANUAL_INVENTORY');miReject(fn()=>$a->catalog->savePortion($f->actor('owner1'),['service_kind'=>'rice','portion_label'=>'Rice','recipe'=>[['inventory_id'=>1,'quantity_per_portion'=>'1']]]),'MANUAL_INVENTORY');
});
miTest('Real enrolled personal PIN session can receive, count and record waste, but cannot correct balances',function(){
    $f=new Fixture();$a=$f->app;$lead=$f->actor('lead');$ctx='inventory-pin';$start=$a->terminals->requestPin($lead,['current_password'=>'A reliable test passphrase 456!'],$ctx,'synthetic-local');$proof=$a->mail->verify($start['challenge_id'],$f->mailCode($start['challenge_id']),$ctx,'synthetic-local');$a->terminals->completePin($lead,['proof'=>$proof['proof'],'pin'=>'482915','confirmation'=>'482915'],$ctx);
    $login=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],'owner-enroll','synthetic-local');$pre=$a->identity->current($login['session_token'],'owner-enroll',false,['preauth']);$c=$a->factors->webOptions($pre,'owner-enroll','get','login');$login=$a->identity->finishLogin($pre,['challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode('owner1:0'),'+/','-_'),'='),'test_verified'=>true]],'owner-enroll');$owner=$a->identity->current($login['session_token'],'owner-enroll');
    $terminal=$a->terminals->enroll($owner,['label'=>'Synthetic inventory terminal','confirm'=>true]);$session=$a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$f->users['lead'],'pin'=>'482915'],$ctx,'synthetic-local');$op=$a->identity->current($session['session_token'],$ctx,false,['pos'],$terminal['terminal_token']);miSame($op['factor_at'],null);
    $id=$a->inventory->create($op,['name'=>'Synthetic PIN ingredient','unit'=>'gram'])['id'];$a->inventory->receive($op,['inventory_id'=>$id,'quantity'=>'100','submission_key'=>Crypto::token()]);$r=$a->inventory->useStock($op,miUse($f,$id,['quantity'=>'10','kind'=>'waste']));miSame($r['balance_after'],900000);
    $a->inventory->count($op,['inventory_id'=>$id,'version'=>$r['version'],'counted_quantity'=>'90','submission_key'=>Crypto::token()]);miReject(fn()=>$a->inventory->adjust($op,['id'=>$id,'version'=>$r['version'],'delta'=>'1','type'=>'adjustment']),'BACKOFFICE_REQUIRED');
});
$passed=count(array_filter($results,static fn($r)=>$r['pass']));$report=['suite'=>'manual-inventory-v062','driver'=>'native PDO SQLite','passed'=>$passed,'total'=>count($results),'deployment_checks'=>['Target MySQL concurrent locking, grants and upgrade rehearsal','Actual supplier receipts and owner-reviewed stock definitions','Physical stock counts and real receiving/usage procedure'],'checks'=>$results];
file_put_contents(__DIR__.'/inventory-v062-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$passed,'total'=>count($results)])."\n";exit($passed===count($results)?0:1);
