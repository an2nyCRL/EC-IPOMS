<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal,Migrator,Problem};
use Eclissi\Modules\{CatalogImport,MenuOptions};
use EclissiTests\Fixture;
$results=[];$failed=0;
function cafeTest(string $name,callable $fn):void {global $results,$failed;try{$fn();$results[]=['name'=>$name,'status'=>'PASS'];echo "PASS  $name\n";}catch(Throwable $e){$failed++;$results[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL  $name: ".$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine()."\n";}}
function cafeSame(mixed $actual,mixed $expected,string $label=''):void {if($actual!==$expected)throw new RuntimeException($label.' expected '.json_encode($expected).' got '.json_encode($actual));}
function cafeReject(callable $fn,string $code):void {try{$fn();}catch(Problem $e){cafeSame($e->type,$code,'Rejection');return;}throw new RuntimeException('Expected '.$code);}
function cafeItem(Fixture $f,string $name):array {return $f->app->db->one('SELECT * FROM menu_items WHERE name=? ORDER BY id DESC',[$name])??throw new RuntimeException('Missing '.$name);}
function cafeFlavor(Fixture $f,string $name):int {return (int)($f->app->db->one('SELECT id FROM flavors WHERE name=?',[$name])['id']??throw new RuntimeException('Missing flavor '.$name));}
function cafeCreate(Fixture $f,array $lines):array {return $f->app->pos->create($f->actor('lead'),['items'=>$lines,'submission_key'=>Crypto::token()]);}
function cafePay(Fixture $f,int $order,int $table=1):array {$o=$f->app->db->record('customer_orders',$order);$result=$f->app->pos->pay($f->actor('lead'),['id'=>$order,'version'=>$o['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);$session=$f->app->db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$order]);if($session)$f->registerDiners((int)$session['id']);return $result;}
function cafeRefill(Fixture $f,array $data):array {return $f->app->sessions->logRefill($f->actor('lead'),[...$data,'diner_ids'=>$f->dinerIds((int)$data['session_id'],$data['kind']??'wings')]);}
function cafeReceipt(Fixture $f,int $id,string $quantity):array {return $f->app->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>$quantity,'reference'=>'SYNTHETIC-'.Crypto::token(12),'submission_key'=>Crypto::token()]);}
/** Serving-label helper; ingredient arguments remain only to keep old fixture calls readable. */
function cafePortion(Fixture $f,string $kind,int $inventory,string $quantity,string $label):int {
    $a=$f->app;$p=$a->db->one('SELECT * FROM service_portions WHERE service_kind=?',[$kind]);
    return $a->catalog->savePortion($f->actor('owner1'),['id'=>$p['id']??0,'version'=>$p['record_version']??0,'service_kind'=>$kind,'portion_label'=>$label,'recipe_notes'=>'Synthetic serving label; no ingredient deduction.','status'=>'confirmed'])['id'];
}

$f=new Fixture();$a=$f->app;$db=$a->db;$wing=0;$first=0;$second=0;$side=0;$rice=0;$drink=0;$fries=0;

cafeTest('004 is additive, preserves all original table rows and is repeat-safe',function(){
    $f=new Fixture();$db=$f->app->db;$db->insert('menu_items',['name'=>'Preserved legacy price','category'=>'Legacy','price'=>12345]);
    foreach(['009_manual_inventory','008_simple_operations','007_service_control','006_named_diners','005_billing_invoice','004_cafe_catalog']as $migration){$path=dirname(__DIR__).'/database/'.$migration.'.php';if(is_file($path)){foreach(array_reverse(array_keys(require $path))as $table)$db->run('DROP TABLE `'.$table.'`');$db->run('DELETE FROM schema_migrations WHERE id=?',[$migration]);}}
    $old=array_merge(require dirname(__DIR__).'/database/schema.php',require dirname(__DIR__).'/database/002_pos_access.php',require dirname(__DIR__).'/database/003_small_cafe.php');
    $before=[];foreach(array_keys($old)as $table)$before[$table]=$db->rows('SELECT * FROM `'.$table.'` ORDER BY id');
    Migrator::migrate($db,$f->app->config);
    foreach($before as $table=>$rows)cafeSame($db->rows('SELECT * FROM `'.$table.'` ORDER BY id'),$rows,$table);
    cafeSame((int)$db->one("SELECT COUNT(*) AS n FROM menu_items")['n'],1);
    $markers=$db->rows('SELECT * FROM schema_migrations ORDER BY id');Migrator::migrate($db,$f->app->config);cafeSame($db->rows('SELECT * FROM schema_migrations ORDER BY id'),$markers);
});
cafeTest('Ordinary Lead cannot preview/apply owner catalog or configure categories',function()use($f,$a){
    cafeReject(fn()=>$a->catalog->importPreview($f->actor('lead')),'FORBIDDEN');
    cafeReject(fn()=>$a->catalog->importApply($f->actor('lead'),[]),'FORBIDDEN');
    cafeReject(fn()=>$a->catalog->category($f->actor('lead'),['name'=>'Forbidden']),'FORBIDDEN');
});
cafeTest('Menu preview is read-only and lists exact source prices, variants and unknowns',function()use($f,$a,$db){
    $p=$a->catalog->importPreview($f->actor('owner1'));cafeSame(count($p['items']),91);cafeSame(count($p['flavors']),19);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],0);
    $prices=array_column($p['items'],'price','name');cafeSame($prices['Unli Wings + Rice + Drinks — Student'],39900);cafeSame($prices['Unli Wings + Rice + Drinks — Regular'],44900);cafeSame($prices['Unli Wings + Rice + Drinks + Fries — Student'],42900);cafeSame($prices['Unli Wings + Rice + Drinks + Fries — Regular'],47900);cafeSame($prices['Basket of Wings — 5 pieces, 1 flavor'],24800);cafeSame($prices['Fried Chicken Box — 6 pieces'],48000);cafeSame($prices['Fried Chicken Box — 8 pieces'],78000);
    cafeSame(count(array_filter($p['items'],fn($r)=>$r['serving']==='pitcher')),0);cafeSame(count(array_filter($p['items'],fn($r)=>$r['temperature']==='hot')),12);if(!$p['unconfirmed'])throw new RuntimeException('Unknown sizes/recipes were hidden.');
});
cafeTest('Stale import and unconfirmed apply make no catalog changes',function()use($f,$a,$db){
    $p=$a->catalog->importPreview($f->actor('owner1'));cafeReject(fn()=>$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash']]),'CONFIRM');
    $id=$db->insert('menu_items',['name'=>'Legacy retained item','category'=>'Legacy','price'=>9000]);
    cafeReject(fn()=>$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true]),'IMPORT_STALE');cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],1);cafeSame($db->record('menu_items',$id)['name'],'Legacy retained item');
});
cafeTest('Reviewed import adds 91 prices and 19 choices without overwriting legacy data',function()use($f,$a,$db,&$wing){
    $old=$db->rows('SELECT * FROM menu_items ORDER BY id');$p=$a->catalog->importPreview($f->actor('owner1'));$r=$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true]);cafeSame($r['summary']['wing_inventory_id'],0);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_items')['n'],0);$wing=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic wing pieces','unit'=>'piece'])['id'];
    cafeSame($r['summary']['created'],91);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],92);foreach($old as $row)cafeSame($db->record('menu_items',(int)$row['id']),$row);
    cafeSame((int)$db->record('inventory_items',$wing)['current_stock'],0);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);
    cafeSame($a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true])['replayed'],true);cafeSame($a->catalog->importPreview($f->actor('owner1'))['already_applied'],true);
});
cafeTest('Same-name price conflicts require explicit preservation and optional archive',function(){
    $f=new Fixture();$a=$f->app;$old=$a->db->insert('menu_items',['name'=>'Beef Pares','category'=>'Legacy','price'=>9900]);
    $p=$a->catalog->importPreview($f->actor('owner1'),['archive_menu_ids'=>[$old]]);cafeSame($p['name_conflicts'],1);
    cafeReject(fn()=>$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'archive_menu_ids'=>[$old],'confirm'=>true]),'IMPORT_NAME_CONFLICT');
    $a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'archive_menu_ids'=>[$old],'confirm'=>true,'allow_name_conflicts'=>true]);
    cafeSame((int)$a->db->record('menu_items',$old)['price'],9900);cafeSame($a->db->record('menu_items',$old)['status'],'unavailable');cafeSame((int)cafeItem($f,'Beef Pares')['price'],16900);
});
cafeTest('Exact existing source item is linked without replacing its ID or values',function(){
    $f=new Fixture();$a=$f->app;$id=$a->db->insert('menu_items',['name'=>'Beef Pares','category'=>'Historical category','price'=>16900]);$before=$a->db->record('menu_items',$id);
    $p=$a->catalog->importPreview($f->actor('owner1'));$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true]);cafeSame($a->db->record('menu_items',$id),$before);cafeSame((int)$a->db->one('SELECT menu_item_id FROM menu_item_profiles WHERE menu_item_id=?',[$id])['menu_item_id'],$id);
});
cafeTest('Import preserves a historical wing recipe without adding a second mapping or recipe gate',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;$wing=$a->inventory->create($f->actor('lead'),['name'=>'Existing wings','unit'=>'piece'])['id'];$flavor=$a->catalog->flavor($f->actor('owner1'),['name'=>'Original','family'=>'wing'])['id'];
    $mapping=$db->insert('stock_mappings',['flavor_id'=>$flavor,'inventory_id'=>$wing,'quantity_per_unit'=>10000]);$before=$db->record('stock_mappings',$mapping);
    $p=$a->catalog->importPreview($f->actor('owner1'));cafeSame($p['recipe_conflicts'],[]);$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true]);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],91);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_items')['n'],1);cafeSame($db->record('stock_mappings',$mapping),$before);cafeSame((int)$db->one('SELECT COUNT(*) AS n FROM stock_mappings')['n'],1);
});
cafeTest('Food groups and temperature/serving options stay distinct without invented pitcher SKUs',function()use($f,$a){
    $m=$a->catalog->menu($f->actor('lead'));$names=array_column($m['categories'],'name');foreach(['Solo Meals','Group Meals','Coffee','Snacks','Unli Packages']as $name)if(!in_array($name,$names,true))throw new RuntimeException('Missing '.$name);
    if(!in_array('pitcher',$m['serving_options'],true))throw new RuntimeException('Pitcher configuration option missing');
    $flavors=$a->catalog->flavors($f->actor('lead'));foreach(['wing'=>13,'heat'=>3,'fries'=>3]as $family=>$n)cafeSame(count(array_filter($flavors,fn($r)=>$r['family']===$family)),$n);
    foreach($m['items']as $item)if(!$item['legacy']&&$item['recipe_status']==='confirmed')throw new RuntimeException('Import fabricated complete ingredient coverage.');
});
cafeTest('Category cycles and deactivation hiding active menu items are rejected',function()use($f,$a,$db){
    $child=$db->one("SELECT * FROM menu_categories WHERE name='Rice Bowl Meals'");$parent=$db->record('menu_categories',(int)$child['parent_id']);
    cafeReject(fn()=>$a->catalog->category($f->actor('owner1'),['id'=>$parent['id'],'version'=>$parent['record_version'],'name'=>$parent['name'],'parent_id'=>$child['id']]),'CATEGORY');
    cafeReject(fn()=>$a->catalog->category($f->actor('owner1'),['id'=>$child['id'],'version'=>$child['record_version'],'name'=>$child['name'],'parent_id'=>$child['parent_id'],'status'=>'inactive']),'CATEGORY_IN_USE');
});
cafeTest('Flavor family and student evidence are validated before order creation',function()use($f,$a){
    $basket=cafeItem($f,'Basket of Wings — 5 pieces, 1 flavor');$student=cafeItem($f,'Unli Wings + Rice + Drinks — Student');
    cafeReject(fn()=>MenuOptions::quote($a->db,$basket,[]),'FLAVOR_REQUIRED');cafeReject(fn()=>MenuOptions::quote($a->db,$basket,['flavor_id'=>cafeFlavor($f,'Cheese')]),'FLAVOR_FAMILY');
    cafeReject(fn()=>MenuOptions::quote($a->db,$student,[]),'STUDENT_VERIFICATION');cafeReject(fn()=>MenuOptions::quote($a->db,$student,['student_verified'=>'true']),'STUDENT_VERIFICATION');
    $q=MenuOptions::quote($a->db,$student,['student_verified'=>true]);cafeSame($q['regular_unit_price'],44900);cafeSame($q['student_rate'],1);cafeSame($q['includes_fries'],0);
});
cafeTest('Setup uses synthetic receipts; imported wings have no fabricated opening stock',function()use($f,$a,&$wing,&$rice,&$drink,&$fries){
    $a->reports->open($f->actor('owner1'),['opening_float'=>'0.00']);$a->catalog->table($f->actor('owner1'),['table_number'=>1]);cafeReceipt($f,$wing,'1000');
    $category=$a->inventory->category($f->actor('owner1'),['name'=>'Synthetic service ingredients'])['id'];
    foreach([['rice','Synthetic rice','gram'],['drink','Synthetic drinks','millilitre'],['fries','Synthetic fries','gram']]as [$var,$name,$unit]){$id=$a->inventory->create($f->actor('owner1'),['name'=>$name,'category_id'=>$category,'unit'=>$unit,'reorder_level'=>'0'])['id'];cafeReceipt($f,$id,'10000');${$var}=$id;}
});
cafeTest('One order supports two flavors of one basket SKU with independent inventory',function()use($f,$a,$db,$wing){
    $basket=cafeItem($f,'Basket of Wings — 5 pieces, 1 flavor');$o=cafeCreate($f,[['menu_item_id'=>$basket['id'],'quantity'=>1,'options'=>['flavor_id'=>cafeFlavor($f,'Original')]],['menu_item_id'=>$basket['id'],'quantity'=>2,'options'=>['flavor_id'=>cafeFlavor($f,'Garlic Parmesan')]]]);
    $rows=$db->rows('SELECT * FROM order_items WHERE order_id=?',[$o['id']]);cafeSame(count($rows),2);cafeSame(count(array_unique(array_map(fn($r)=>MenuOptions::snapshot($db,(int)$r['id'])['flavor_id'],$rows))),2);
    $before=(int)$db->record('inventory_items',$wing)['current_stock'];cafePay($f,$o['id']);cafeSame((int)$db->record('inventory_items',$wing)['current_stock'],$before);
    foreach($rows as $row){cafeReject(fn()=>MenuOptions::store($db,(int)$row['id'],[]),'TRANSACTION');$before=MenuOptions::snapshot($db,(int)$row['id']);cafeReject(fn()=>$db->transaction(fn()=>MenuOptions::store($db,(int)$row['id'],[])),'ORDER_STATE');cafeSame(MenuOptions::snapshot($db,(int)$row['id']),$before);}
});
cafeTest('Multiple paid Unli orders share a table and retain mixed per-line entitlements',function()use($f,$a,$db,$wing,&$first,&$second){
    $student=cafeItem($f,'Unli Wings + Rice + Drinks — Student');$fries=cafeItem($f,'Unli Wings + Rice + Drinks + Fries — Regular');$regular=cafeItem($f,'Unli Wings + Rice + Drinks — Regular');
    $before=(int)$db->record('inventory_items',$wing)['current_stock'];
    $o=cafeCreate($f,[['menu_item_id'=>$student['id'],'quantity'=>2,'options'=>['student_verified'=>true]],['menu_item_id'=>$fries['id'],'quantity'=>1]]);cafePay($f,$o['id']);$first=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$o['id']])['id'];
    $o2=cafeCreate($f,[['menu_item_id'=>$regular['id'],'quantity'=>1]]);cafePay($f,$o2['id']);$second=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$o2['id']])['id'];
    cafeSame((int)$db->record('inventory_items',$wing)['current_stock'],$before);$list=$a->sessions->list($f->actor('lead'))['items'];cafeSame(count($list),2);
    cafeSame($list[0]['fries_participants'],1);cafeSame($list[0]['rice_participants'],3);cafeSame(count($list[0]['entitlements']),2);cafeSame($list[1]['fries_participants'],0);cafeSame($list[0]['table_session_count'],2);cafeSame((int)$a->catalog->menu($f->actor('lead'))['tables'][0]['active_session_count'],2);cafeSame($a->catalog->menu($f->actor('lead'))['tables'][0]['table_session_count'],2);
});
cafeTest('Initial wing allocation is exactly six per cohort participant and excludes fries flavors',function()use($f,$a,$db,$first,$second){
    $b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$first]);cafeSame((int)$b['expected_pieces'],18);
    cafeReject(fn()=>$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>[['flavor_id'=>cafeFlavor($f,'Cheese'),'pieces'=>18]]]),'FLAVOR_FAMILY');
    cafeReject(fn()=>$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>[['flavor_id'=>cafeFlavor($f,'Original'),'pieces'=>24]]]),'PIECES');
    foreach([[$first,18,'Original'],[$second,6,'Lvl2']]as [$sid,$pieces,$name]){$b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>[['flavor_id'=>cafeFlavor($f,$name),'pieces'=>$pieces]]]);}
});
cafeTest('Each first handoff starts only its own two-hour clock; preparation leaves stock unchanged',function()use($f,$a,$db,$wing,$first,$second){
    $before=(int)$db->record('inventory_items',$wing)['current_stock'];
    foreach([$first,$second]as $n=>$sid){$b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);foreach(['in_progress','ready']as $state){$b=$db->record('initial_batches',(int)$b['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$state]);}cafeSame($db->record('dining_sessions',$sid)['start_time'],null);$f->clock->advance($n?600:120);$b=$db->record('initial_batches',(int)$b['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>'served','handoff_confirmed'=>true]);cafeReject(fn()=>$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>'served','handoff_confirmed'=>true]),'STALE_RECORD');}
    $s1=$db->record('dining_sessions',$first);$s2=$db->record('dining_sessions',$second);cafeSame(strtotime($s1['deadline'])-strtotime($s1['start_time']),7200);cafeSame(strtotime($s2['start_time'])-strtotime($s1['start_time']),600);cafeSame((int)$db->record('inventory_items',$wing)['current_stock'],$before);
});
cafeTest('Refill replay returns one request; a second outstanding wing round is rejected',function()use($f,$a,$db,$first){
    $d=['session_id'=>$first,'submission_key'=>Crypto::token(),'flavors'=>[['flavor_id'=>cafeFlavor($f,'Original'),'pieces'=>6]]];$r=cafeRefill($f,$d);cafeSame(cafeRefill($f,$d)['id'],$r['id']);
    cafeReject(fn()=>cafeRefill($f,[...$d,'submission_key'=>Crypto::token()]),'REFILL_PENDING');
    foreach(['in_progress','completed']as $state){$row=$db->record('refill_requests',$r['id']);$a->sessions->updateRefill($f->actor('lead'),['id'=>$row['id'],'version'=>$row['record_version'],'status'=>$state]);}
    cafeSame(cafeRefill($f,$d)['replayed'],true);
});
cafeTest('Fries cannot borrow another table cohort entitlement or exceed eligible participants',function()use($f,$a,$first,$second){
    $d=['session_id'=>$second,'kind'=>'fries','quantity'=>1,'flavor_id'=>cafeFlavor($f,'Cheese'),'submission_key'=>Crypto::token()];cafeReject(fn()=>cafeRefill($f,$d),'ENTITLEMENT');
    cafeReject(fn()=>cafeRefill($f,[...$d,'session_id'=>$first,'quantity'=>2,'submission_key'=>Crypto::token()]),'PORTION_LIMIT');
    cafeReject(fn()=>cafeRefill($f,[...$d,'session_id'=>$first,'flavor_id'=>cafeFlavor($f,'Original'),'submission_key'=>Crypto::token()]),'FLAVOR_FAMILY');
});
cafeTest('Side requests queue with a serving label and manual inventory policy',function()use($f,$a,$db,$first,$fries,&$side){
    $before=(int)$db->record('inventory_items',$fries)['current_stock'];$r=cafeRefill($f,['session_id'=>$first,'kind'=>'fries','quantity'=>1,'flavor_id'=>cafeFlavor($f,'Cheese'),'submission_key'=>Crypto::token()]);$side=$r['id'];cafeSame($r['recipe_status'],'manual');cafeSame($r['inventory_mode'],'manual');cafeSame($db->record('refill_requests',$side)['status'],'pending_kitchen');cafeSame((int)$db->record('inventory_items',$fries)['current_stock'],$before);
});
cafeTest('Serving-label edits never add a stock dependency or change an already accepted label',function()use($f,$a,$db,$fries,$side){
    cafeReject(fn()=>$a->catalog->savePortion($f->actor('lead'),[]),'FORBIDDEN');cafePortion($f,'fries',$fries,'50','Future fries serving label');
    $before=(int)$db->record('inventory_items',$fries)['current_stock'];$a->sessions->updateRefill($f->actor('lead'),['id'=>$side,'version'=>1,'status'=>'in_progress']);cafeSame((int)$db->record('inventory_items',$fries)['current_stock'],$before);
    $r=$db->record('refill_requests',$side);$a->sessions->updateRefill($f->actor('lead'),['id'=>$side,'version'=>$r['record_version'],'status'=>'completed']);cafeSame((int)$db->record('inventory_items',$fries)['current_stock'],$before);
    $detail=$db->one('SELECT * FROM refill_service_details WHERE refill_id=?',[$side]);cafeSame($detail['portion_label'],'Fries portion');cafeSame(json_decode($detail['recipe_snapshot'],true)['inventory_mode'],'manual');
});
cafeTest('Fries preparation preserves historical flavor mappings and is repeat-safe without stock deduction',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;$plan=$a->catalog->importPreview($f->actor('owner1'));$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$plan['plan_hash'],'confirm'=>true]);
    $ingredients=[];foreach([['potato','1000'],['cheese','50'],['shared seasoning','2']]as [$name,$stock]){$id=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic '.$name,'unit'=>'gram'])['id'];cafeReceipt($f,$id,$stock);$ingredients[$name]=$id;}
    $portion=$db->one("SELECT * FROM service_portions WHERE service_kind='fries'");$db->insert('service_stock_mappings',['portion_id'=>$portion['id'],'inventory_id'=>$ingredients['potato'],'quantity_per_portion'=>500000]);
    foreach([['cheese',20000],['shared seasoning',15000]]as [$ingredient,$quantity])$db->insert('stock_mappings',['flavor_id'=>cafeFlavor($f,'Cheese'),'inventory_id'=>$ingredients[$ingredient],'quantity_per_unit'=>$quantity]);
    $oldMappings=[$db->rows('SELECT * FROM stock_mappings ORDER BY id'),$db->rows('SELECT * FROM service_stock_mappings ORDER BY id')];
    $a->reports->open($f->actor('lead'),['opening_float'=>'0']);$a->catalog->table($f->actor('owner1'),['table_number'=>1]);$menu=cafeItem($f,'Unli Wings + Rice + Drinks + Fries — Regular');$order=cafeCreate($f,[['menu_item_id'=>$menu['id'],'quantity'=>2]]);cafePay($f,$order['id']);$session=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$order['id']])['id'];$batch=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$session]);
    $a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>cafeFlavor($f,'Original'),'pieces'=>12]]]);foreach(['in_progress','ready','served']as $status){$batch=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$batch['id'],'version'=>$batch['record_version'],'status'=>$status,'handoff_confirmed'=>$status==='served']);}
    $input=['session_id'=>$session,'kind'=>'fries','quantity'=>2,'flavor_id'=>cafeFlavor($f,'Cheese'),'submission_key'=>Crypto::token()];$refill=cafeRefill($f,$input);$id=$refill['id'];$before=$db->rows('SELECT * FROM inventory_items ORDER BY id');$movements=$db->rows('SELECT * FROM inventory_transactions ORDER BY id');
    $a->sessions->updateRefill($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'in_progress']);$detail=$db->one('SELECT * FROM refill_service_details WHERE refill_id=?',[$id]);cafeSame(json_decode($detail['recipe_snapshot'],true)['inventory_mode'],'manual');cafeSame((int)$detail['flavor_id'],cafeFlavor($f,'Cheese'));
    cafeReject(fn()=>$a->sessions->updateRefill($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'in_progress']),'STALE_RECORD');cafeReject(fn()=>$a->sessions->updateRefill($f->actor('lead'),['id'=>$id,'version'=>2,'status'=>'in_progress']),'REFILL_STATE');cafeSame(cafeRefill($f,$input)['replayed'],true);$a->sessions->updateRefill($f->actor('lead'),['id'=>$id,'version'=>2,'status'=>'completed']);
    cafeSame($db->rows('SELECT * FROM inventory_items ORDER BY id'),$before);cafeSame($db->rows('SELECT * FROM inventory_transactions ORDER BY id'),$movements);cafeSame([$db->rows('SELECT * FROM stock_mappings ORDER BY id'),$db->rows('SELECT * FROM service_stock_mappings ORDER BY id')],$oldMappings);cafeSame($db->one('SELECT recipe_snapshot FROM refill_service_details WHERE refill_id=?',[$id])['recipe_snapshot'],$detail['recipe_snapshot']);cafeSame($a->inventory->reconcile($f->actor('lead')),[]);$a->audit->verify();
});
cafeTest('A changed serving label does not block accepted work or rewrite its label',function()use($f,$a,$db,$first,$rice){
    cafePortion($f,'rice',$rice,'100','Accepted rice label');$r=cafeRefill($f,['session_id'=>$first,'kind'=>'rice','quantity'=>2,'submission_key'=>Crypto::token()]);
    cafePortion($f,'rice',$rice,'125','New rice label');$before=(int)$db->record('inventory_items',$rice)['current_stock'];$a->sessions->updateRefill($f->actor('lead'),['id'=>$r['id'],'version'=>1,'status'=>'in_progress']);cafeSame((int)$db->record('inventory_items',$rice)['current_stock'],$before);cafeSame($db->one('SELECT portion_label FROM refill_service_details WHERE refill_id=?',[$r['id']])['portion_label'],'Accepted rice label');$a->sessions->updateRefill($f->actor('lead'),['id'=>$r['id'],'version'=>2,'status'=>'completed']);
});
cafeTest('Rice and drinks use serving labels and remain distinct from wing-piece queues',function()use($f,$a,$db,$first,$rice,$drink){
    cafePortion($f,'drinks',$drink,'200','Synthetic 200 ml test portion');
    foreach([['rice',$rice,1250000],['drinks',$drink,2000000]]as [$kind,$stock,$per]){$before=(int)$db->record('inventory_items',$stock)['current_stock'];$r=cafeRefill($f,['session_id'=>$first,'kind'=>$kind,'quantity'=>3,'submission_key'=>Crypto::token()]);foreach(['in_progress','completed']as $status){$row=$db->record('refill_requests',$r['id']);$a->sessions->updateRefill($f->actor('lead'),['id'=>$row['id'],'version'=>$row['record_version'],'status'=>$status]);}cafeSame((int)$db->record('inventory_items',$stock)['current_stock'],$before);}
    $r=$a->sessions->refills($f->actor('lead'),$first,['view'=>'all']);foreach($r['items']as $row)if($row['service_kind']!=='wings')cafeSame($row['flavors'],[]);
});
cafeTest('Expiry, ending and releasing one cohort cannot free another active cohort table',function()use($f,$a,$db,$first,$second){
    $s=$db->record('dining_sessions',$first);$f->clock->time=strtotime($s['deadline'].' UTC')+1;$a->sessions->expire();cafeSame($db->record('dining_sessions',$first)['status'],'ended');cafeSame($db->record('dining_sessions',$second)['status'],'active');
    $s=$db->record('dining_sessions',$first);$r=$a->sessions->release($f->actor('lead'),['id'=>$first,'version'=>$s['record_version'],'group_departed'=>true]);cafeSame($r['table_available'],false);cafeSame($db->record('dining_tables',1)['status'],'occupied');cafeSame((int)$db->record('dining_tables',1)['current_session_id'],$second);
    $s=$db->record('dining_sessions',$second);$a->sessions->end($f->actor('lead'),['id'=>$second,'version'=>$s['record_version'],'confirmed'=>true]);$s=$db->record('dining_sessions',$second);$a->sessions->release($f->actor('lead'),['id'=>$second,'version'=>$s['record_version'],'group_departed'=>true]);cafeSame($db->record('dining_tables',1)['status'],'available');cafeSame($db->record('dining_tables',1)['current_session_id'],null);
});
cafeTest('Stock counts are immutable observations with exact replay and stale-stock protection',function()use($f,$a,$db,$wing){
    $item=$db->record('inventory_items',$wing);$before=$db->rows('SELECT * FROM inventory_transactions ORDER BY id');$input=['inventory_id'=>$wing,'version'=>$item['record_version'],'counted_quantity'=>Decimal::format((int)$item['current_stock']-10000,4),'notes'=>'Synthetic physical observation','submission_key'=>Crypto::token()];$r=$a->inventory->count($f->actor('lead'),$input);cafeSame($r['variance_q4'],-10000);cafeSame($db->record('inventory_items',$wing),$item);cafeSame($db->rows('SELECT * FROM inventory_transactions ORDER BY id'),$before);
    cafeReceipt($f,$wing,'1');cafeSame($a->inventory->count($f->actor('lead'),$input)['id'],$r['id']);cafeReject(fn()=>$a->inventory->count($f->actor('lead'),[...$input,'submission_key'=>Crypto::token()]),'STALE_RECORD');
});
cafeTest('Counted stock rejects fractional pieces and exact receipt replay distinguishes unknown cost',function()use($f,$a,$db,$wing){
    $item=$db->record('inventory_items',$wing);cafeReject(fn()=>$a->inventory->count($f->actor('lead'),['inventory_id'=>$wing,'version'=>$item['record_version'],'counted_quantity'=>'0.5','notes'=>'test','submission_key'=>Crypto::token()]),'WHOLE_STOCK_UNIT');
    $d=['inventory_id'=>$wing,'quantity'=>'1','reference'=>'COST-'.Crypto::token(),'submission_key'=>Crypto::token()];$a->inventory->receive($f->actor('lead'),$d);cafeReject(fn()=>$a->inventory->receive($f->actor('lead'),[...$d,'unit_cost'=>'0.00']),'IDEMPOTENCY_CONFLICT');cafeReject(fn()=>$a->inventory->receive($f->actor('kitchen'),$d),'IDEMPOTENCY_CONFLICT');
    cafeReject(fn()=>$a->inventory->receive($f->actor('lead'),[...$d,'quantity'=>'0.5','submission_key'=>Crypto::token()]),'WHOLE_STOCK_UNIT');
});
cafeTest('Zero reorder threshold follows the same nonnegative rule on create and update',function()use($f,$a,$db,$wing){
    $r=$db->record('inventory_items',$wing);$a->inventory->update($f->actor('owner1'),['id'=>$wing,'version'=>$r['record_version'],'reorder_level'=>'10']);$r=$db->record('inventory_items',$wing);$a->inventory->update($f->actor('owner1'),['id'=>$wing,'version'=>$r['record_version'],'reorder_level'=>'0']);cafeSame((int)$db->record('inventory_items',$wing)['reorder_level'],0);
});
cafeTest('Stock count and movement pages are independently navigated',function()use($f,$a,$db,$wing){
    $stock=$db->record('inventory_items',$wing);for($n=0;$n<2;$n++)$a->inventory->count($f->actor('lead'),['inventory_id'=>$wing,'version'=>$stock['record_version'],'counted_quantity'=>Decimal::format((int)$stock['current_stock'],4),'notes'=>'Pagination observation '.$n,'submission_key'=>Crypto::token()]);
    $first=$a->inventory->list($f->actor('lead'),['page'=>1,'page_size'=>1,'counts_page'=>0,'counts_page_size'=>1]);$second=$a->inventory->list($f->actor('lead'),['page'=>1,'page_size'=>1,'counts_page'=>1,'counts_page_size'=>1]);
    cafeSame($first['movements_page']['page'],1);cafeSame($first['counts_page']['page'],0);cafeSame($second['counts_page']['page'],1);cafeSame($first['movements'],$second['movements']);if($first['counts'][0]['id']===$second['counts'][0]['id'])throw new RuntimeException('Count navigation repeated a page.');
    cafeSame($a->inventory->list($f->actor('lead'),['page'=>2])['counts_page']['page'],0);
});
cafeTest('UC20 archiving needs zero stock, preserves history, and ignores historical recipe dependencies',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;$id=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic portion ingredient','unit'=>'gram'])['id'];cafeReceipt($f,$id,'100');$stock=$db->record('inventory_items',$id);
    cafeReject(fn()=>$a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>$stock['record_version'],'status'=>'inactive']),'REFERENCED');
    $a->inventory->useStock($f->actor('lead'),['inventory_id'=>$id,'version'=>$stock['record_version'],'quantity'=>'100','kind'=>'waste','reason'=>'Synthetic observed spoiled stock','submission_key'=>Crypto::token()]);$stock=$db->record('inventory_items',$id);cafeSame((int)$stock['current_stock'],0);
    $a->inventory->count($f->actor('lead'),['inventory_id'=>$id,'version'=>$stock['record_version'],'counted_quantity'=>'0','notes'=>'Synthetic zero-stock observation','submission_key'=>Crypto::token()]);
    $portion=cafePortion($f,'rice',$id,'100','Retained serving label');$map=$db->insert('service_stock_mappings',['portion_id'=>$portion,'inventory_id'=>$id,'quantity_per_portion'=>1000000]);$mapping=$db->record('service_stock_mappings',$map);
    $history=[];foreach(['purchases','inventory_transactions','inventory_counts']as $table)$history[$table]=$db->rows('SELECT * FROM '.$table.' WHERE inventory_id=? ORDER BY id',[$id]);
    $a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>$stock['record_version'],'status'=>'inactive']);cafeSame($db->record('inventory_items',$id)['status'],'inactive');cafeSame($db->record('service_stock_mappings',$map),$mapping);
    foreach($history as $table=>$rows)cafeSame($db->rows('SELECT * FROM '.$table.' WHERE inventory_id=? ORDER BY id',[$id]),$rows,'Preserved '.$table);cafeSame($a->inventory->reconcile($f->actor('lead')),[]);$a->audit->verify();
});
cafeTest('Retired side recipe requests reject without consuming historical approval',function(){
    $f=new Fixture();$a=$f->app;$v=['service_kind'=>'rice','portion_label'=>'Synthetic only','status'=>'confirmed','recipe'=>[123]];$approval=$f->approve('owner1','catalog.portion',0,0,$v);$before=$a->db->record('approval_requests',(int)$approval['id']);cafeReject(fn()=>$a->catalog->savePortionApproved($f->actor('owner1'),['values'=>$v,'approval_id'=>$approval['id']]),'MANUAL_INVENTORY');cafeSame($a->db->record('approval_requests',(int)$approval['id']),$before);cafeSame((int)$a->db->one('SELECT COUNT(*) AS n FROM service_portions')['n'],0);
});
cafeTest('Inventory API explains manual tracking without displaying recipe-coverage dependencies',function()use($f,$a){
    $list=$a->inventory->list($f->actor('lead'));cafeSame($list['tracking_mode'],'manual');cafeSame(array_key_exists('recipe_coverage',$list),false);cafeSame(array_key_exists('mappings',$list),false);if(!str_contains($list['stock_policy'],'Sales and refills do not deduct'))throw new RuntimeException('Missing manual stock policy.');
});
cafeTest('All tested stock balances reconcile and the complete audit chain verifies',function()use($f,$a){cafeSame($a->inventory->reconcile($f->actor('lead')),[]);$a->audit->verify();});

$report=['suite'=>'v0.6.2 cafe catalog, cohorts, serving labels and manual inventory','passed'=>count($results)-$failed,'failed'=>$failed,'total'=>count($results),'environment'=>['php'=>PHP_VERSION,'database'=>'native PDO SQLite','data'=>'isolated synthetic records','factors'=>'test provider; no physical owner hardware'],'scope'=>'No live menu deployment, measured cafe recipe, SMTP delivery or printer output is claimed.','results'=>$results];
file_put_contents(__DIR__.'/cafe-catalog-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo "\n".$report['passed'].'/'.$report['total']." passed.\n";exit($failed?1:0);
