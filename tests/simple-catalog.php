<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Decimal,Migrator,Problem};
use Eclissi\Modules\CatalogImport;
use Eclissi\Tools\{CafeCatalogUpgrade,Installer};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

$results=[];$failures=0;
function simpleTest(string $name,callable $test):void {global $results,$failures;try{$test();$results[]=['name'=>$name,'status'=>'PASS'];echo "PASS  $name\n";}catch(Throwable $e){$failures++;$results[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL  $name: {$e->getMessage()} at ".basename($e->getFile()).':'.$e->getLine()."\n";}}
function simpleSame(mixed $actual,mixed $expected,string $label=''):void {if($actual!==$expected)throw new RuntimeException($label.' expected '.json_encode($expected).' got '.json_encode($actual));}
function simpleTrue(bool $value,string $label):void {if(!$value)throw new RuntimeException($label);}
function simpleReject(callable $test,string $type):void {try{$test();}catch(Problem $e){simpleSame($e->type,$type,'Rejection');return;}throw new RuntimeException('Expected rejection '.$type);}
function simpleFixture():Fixture {$f=new Fixture();CafeCatalogUpgrade::run($f->app);return $f;}
function simpleItem(Application $a,string $name):array {return $a->db->one('SELECT * FROM menu_items WHERE name=? ORDER BY id DESC',[$name])??throw new RuntimeException('Missing '.$name);}
function simpleIngredient(Fixture $f,string $name,string $unit='gram'):int {$db=$f->app->db;$cat=$db->one('SELECT id FROM inventory_categories ORDER BY id');$cid=$cat?(int)$cat['id']:$db->insert('inventory_categories',['name'=>'Test ingredients']);return $db->insert('inventory_items',['category_id'=>$cid,'name'=>$name,'unit'=>$unit,'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);}
function simpleState(Application $a):array {$out=[];foreach(['menu_items','menu_item_profiles','menu_categories','flavors','flavor_profiles','stock_mappings','inventory_categories','inventory_items','inventory_transactions','service_portions','service_stock_mappings','discounts','audit_events','catalog_setup_runs']as $table)$out[$table]=$a->db->rows('SELECT * FROM `'.$table.'` ORDER BY id');return $out;}
function simpleBlank(Fixture $base,bool $development=false):Application {$cfg=new Config([...$base->app->config->all(),'APP_ENV'=>$development?'development':'test']);$db=new Database(new SqlitePdoDriver(':memory:'));Migrator::migrate($db,$cfg);return new Application($cfg,$db,$base->clock,new TestFactors());}
function simpleSeed(Application $a):void {$path=sys_get_temp_dir().'/ec-ipoms-catalog-'.Crypto::token(12);try{Installer::demo($a,$path);}finally{if(is_file($path.'/storage/private/demo-access.json'))unlink($path.'/storage/private/demo-access.json');foreach(['/storage/private','/storage','']as $suffix)if(is_dir($path.$suffix))rmdir($path.$suffix);}}
function simpleClassroom(Fixture $base):Application {
    $blank=simpleBlank($base,true);$a=new Application(new Config([...$blank->config->all(),'DEMO_OWNER_SHOWCASE'=>'1']),$blank->db,$base->clock,new TestFactors());simpleSeed($a);
    $id=$a->db->insert('staff',['full_name'=>'Synthetic classroom owner','username'=>'demoowner','email'=>'demoowner@example.test','email_key'=>'demoowner@example.test','password_hash'=>$base->app->db->record('staff',$base->users['owner1'])['password_hash'],'role_id'=>1,'is_owner'=>1,'status'=>'active','email_verified_at'=>$base->clock->now(),'security_ready_at'=>$base->clock->now(),'created_at'=>$base->clock->now(),'updated_at'=>$base->clock->now()]);
    $a->db->transaction(fn()=>$a->audit->record(null,'demo.owner_showcase_seeded','staff:'.$id,['synthetic_test'=>true]));return $a;
}
function simpleReceive(Fixture $f,int $id,string $quantity):void {$f->app->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>$quantity,'reference'=>'TEST-'.Crypto::token(12),'submission_key'=>Crypto::token()]);}

simpleTest('Fresh automatic setup works before staff bootstrap and never invents stock',function(){
    $f=new Fixture();$a=simpleBlank($f);$r=CafeCatalogUpgrade::run($a);
    simpleSame($r['summary']['created'],91);simpleSame($r['summary']['flavor_choices'],19);simpleSame($r['summary']['stock_added'],0);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],91);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM flavor_profiles')['n'],19);
    simpleSame((int)$a->db->one('SELECT SUM(current_stock) AS n FROM inventory_items')['n'],0);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);
    simpleSame((int)$a->db->one("SELECT COUNT(*) AS n FROM service_portions WHERE status='confirmed'")['n'],3);
    simpleSame($a->db->one('SELECT actor_id FROM audit_events ORDER BY id DESC')['actor_id'],null);$a->audit->verify();
});
simpleTest('Confirmed source prices, hot/cold variants and flavor lists are loaded exactly',function(){
    $f=simpleFixture();$a=$f->app;
    foreach(['Unli Wings + Rice + Drinks — Student'=>39900,'Unli Wings + Rice + Drinks — Regular'=>44900,'Unli Wings + Rice + Drinks + Fries — Student'=>42900,'Unli Wings + Rice + Drinks + Fries — Regular'=>47900,'Basket of Wings — 5 pieces, 1 flavor'=>24800,'Fried Chicken Box — 6 pieces'=>48000,'Fried Chicken Box — 8 pieces'=>78000]as $name=>$price)simpleSame((int)simpleItem($a,$name)['price'],$price,$name);
    $menu=$a->catalog->menu($f->actor('lead'));simpleSame(count(array_filter($menu['items'],fn($m)=>$m['temperature']==='hot')),12);simpleSame(count(array_filter($menu['items'],fn($m)=>$m['temperature']==='cold')),20);simpleSame(count(array_filter($menu['items'],fn($m)=>$m['temperature']==='cold'&&$m['subcategory']==='Coffee')),12);simpleSame(count(array_filter($menu['items'],fn($m)=>$m['serving']==='pitcher')),0);
    foreach(['wing'=>13,'heat'=>3,'fries'=>3]as $family=>$count)simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM flavor_profiles WHERE family=?',[$family])['n'],$count,$family);
    simpleSame(array_column($a->db->rows("SELECT display_name FROM flavor_profiles WHERE family='heat' ORDER BY display_name"),'display_name'),['Lvl2','Lvl3','Lvl4']);
});
simpleTest('Exact preserved seed menu examples archive without changing custom rows or old stock',function(){
    $f=new Fixture();$a=simpleBlank($f,true);simpleSeed($a);$db=$a->db;
    // Explicit old-release fixtures, never new Installer seed output.
    foreach([['Unli Wings','Unli Wings',29900,1,0],['Chicken Rice Bowl','Rice meals',15900,0,1],['Bottled Iced Tea','Beverages',6500,0,1],['Cafe Latte','Coffee',12000,0,0],['Iced Americano','Coffee',9500,0,0],['Chocolate Waffle','Desserts',14500,0,0],['Fries','Sides',8500,0,0],['Pasta Alfredo','Pasta',19500,0,0]]as [$name,$cat,$price,$unli,$tracked])$db->insert('menu_items',['name'=>$name,'category'=>$cat,'price'=>$price,'is_unli'=>$unli,'stock_tracked'=>$tracked]);
    foreach(['Classic Buffalo','Garlic Parmesan','Honey Soy','Smoky Barbecue','Salted Egg','Spicy Korean']as $name)$db->insert('flavors',['name'=>$name]);$db->insert('discounts',['name'=>'Employee promotion','kind'=>'percentage','value'=>1000,'requires_validation'=>0]);
    $db->update('menu_items',8,['price'=>19600,'record_version'=>2]);$custom=$db->insert('menu_items',['name'=>'Unli Wings','category'=>'Unli Wings','price'=>29900,'is_unli'=>1]);$original=$db->record('menu_items',8);
    $r=CafeCatalogUpgrade::run($a);simpleSame($r['summary']['archived_menu_ids'],[1,2,3,4,5,6,7]);simpleSame($r['summary']['archived_flavor_ids'],[1,3,4]);simpleSame($r['summary']['retired_discount_ids'],[3]);
    simpleSame($db->record('menu_items',8),$original);simpleSame($db->record('menu_items',$custom)['status'],'available');simpleSame((int)$db->one('SELECT SUM(current_stock) AS n FROM inventory_items')['n'],0);simpleSame((int)$db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);$a->audit->verify();
});
simpleTest('Eligible classroom setup reuses prior portion and pitcher assumptions with zero added stock',function(){
    $f=new Fixture();$a=simpleClassroom($f);$db=$a->db;$stock=$db->rows('SELECT * FROM inventory_items ORDER BY id');$ledger=$db->rows('SELECT * FROM inventory_transactions ORDER BY id');
    $r=CafeCatalogUpgrade::run($a);simpleSame($r['classroom_defaults']['status'],'applied');simpleSame($r['classroom_defaults']['stock_added'],0);simpleSame($r['classroom_defaults']['summary']['sample_receiving'],false);
    simpleSame((int)$db->one("SELECT COUNT(*) AS n FROM menu_items WHERE status='available'")['n'],94);simpleSame((int)$db->one("SELECT COUNT(*) AS n FROM service_portions WHERE status='confirmed'")['n'],3);
    foreach($stock as $row)simpleSame($db->record('inventory_items',(int)$row['id']),$row);simpleSame((int)$db->one('SELECT SUM(current_stock) AS n FROM inventory_items WHERE id>3')['n'],0);simpleSame($db->rows('SELECT * FROM inventory_transactions ORDER BY id'),$ledger);
    $before=simpleState($a);$again=CafeCatalogUpgrade::run($a);simpleSame($again['replayed'],true);simpleSame($again['classroom_defaults']['status'],'already_applied');simpleSame(simpleState($a),$before);$a->audit->verify();
});
simpleTest('Earlier cooked-rice definitions are retained without blocking menu display or adding recipes',function(){
    $f=new Fixture();$a=simpleClassroom($f);$db=$a->db;$cat=$db->insert('inventory_categories',['name'=>'Retained stock']);$id=$db->insert('inventory_items',['category_id'=>$cat,'name'=>'Cooked rice','unit'=>'gram','created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);$before=$db->record('inventory_items',$id);
    $r=CafeCatalogUpgrade::run($a);simpleSame($r['classroom_defaults']['status'],'applied');simpleSame($db->record('inventory_items',$id),$before);simpleSame((int)$db->one("SELECT COUNT(*) AS n FROM menu_items WHERE status='available'")['n'],94);simpleSame((int)$db->one('SELECT COUNT(*) AS n FROM stock_mappings')['n'],0);$a->audit->verify();
});
simpleTest('Configured classroom portions survive automatic assumptions without replacing their ingredients',function(){
    $f=new Fixture();$a=simpleClassroom($f);$db=$a->db;$owner=$a->gate->user((int)$db->one("SELECT id FROM staff WHERE username='demoowner'")['id']);$portion=$db->insert('service_portions',['service_kind'=>'rice','portion_label'=>'Owner rice portion','status'=>'confirmed','recipe_notes'=>'Existing configured value']);$cat=$db->insert('inventory_categories',['name'=>'Retained ingredients']);$stock=$db->insert('inventory_items',['category_id'=>$cat,'name'=>'Retained rice definition','unit'=>'gram','created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);$mapping=$db->insert('service_stock_mappings',['portion_id'=>$portion,'inventory_id'=>$stock,'quantity_per_portion'=>10000]);$oldPortion=$db->record('service_portions',$portion);$oldMapping=$db->record('service_stock_mappings',$mapping);
    $r=CafeCatalogUpgrade::run($a);simpleSame($r['classroom_defaults']['status'],'applied');simpleSame($db->record('service_portions',$portion),$oldPortion);simpleSame($db->record('service_stock_mappings',$mapping),$oldMapping);simpleSame($r['classroom_defaults']['summary']['sample_inventory_ids'],[]);$a->audit->verify();
});
simpleTest('Setup replay preserves edited menu, recipes, custom items and audit state exactly',function(){
    $f=simpleFixture();$a=$f->app;$item=simpleItem($a,'Beef Pares');
    $r=$a->catalog->saveMenu($f->actor('owner1'),['id'=>$item['id'],'version'=>$item['record_version'],'name'=>'Owner custom Pares','price'=>'171.00']);
    $stock=simpleIngredient($f,'Owner measured beef');$a->db->insert('stock_mappings',['menu_item_id'=>$item['id'],'inventory_id'=>$stock,'quantity_per_unit'=>800000]);
    $a->catalog->saveMenu($f->actor('owner1'),['name'=>'Owner special','price'=>'77.00','section'=>'Food','category'=>'Snacks']);
    $before=simpleState($a);$run=CafeCatalogUpgrade::run($a);simpleSame($run['replayed'],true);simpleSame(simpleState($a),$before);$a->audit->verify();
});
simpleTest('Earlier reviewed import is adopted without resetting edited prices or configured portions',function(){
    $f=new Fixture();$a=$f->app;$p=$a->catalog->importPreview($f->actor('owner1'));$a->catalog->importApply($f->actor('owner1'),['plan_hash'=>$p['plan_hash'],'confirm'=>true]);
    $item=simpleItem($a,'Beef Pares');$a->catalog->saveMenu($f->actor('owner1'),['id'=>$item['id'],'version'=>$item['record_version'],'price'=>'174.00']);
    $rice=simpleIngredient($f,'Measured rice');$portion=$a->db->one("SELECT * FROM service_portions WHERE service_kind='rice'");
    $a->catalog->savePortion($f->actor('owner1'),['id'=>$portion['id'],'version'=>$portion['record_version'],'service_kind'=>'rice','portion_label'=>'Measured 120 g','status'=>'confirmed']);$a->db->insert('service_stock_mappings',['portion_id'=>$portion['id'],'inventory_id'=>$rice,'quantity_per_portion'=>1200000]);
    $before=simpleState($a);$r=CafeCatalogUpgrade::run($a);simpleSame($r['summary']['existing_import_preserved'],true);simpleSame($r['summary']['created'],0);
    $after=simpleState($a);foreach($before as $table=>$rows)if(!in_array($table,['audit_events','catalog_setup_runs'],true))foreach($rows as $row)simpleSame($a->db->record($table,(int)$row['id']),$row,$table);$a->audit->verify();
});
simpleTest('Same-name custom prices are preserved while the supplied variant is installed',function(){
    $f=new Fixture();$a=$f->app;$id=$a->db->insert('menu_items',['name'=>'Beef Pares','category'=>'Food','price'=>9900]);$before=$a->db->record('menu_items',$id);
    CafeCatalogUpgrade::run($a);simpleSame($a->db->record('menu_items',$id),$before);simpleSame((int)simpleItem($a,'Beef Pares')['price'],16900);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM menu_items WHERE name=?',['Beef Pares'])['n'],2);
});
simpleTest('A prior exact source row is linked and preexisting custom piece mappings are retained',function(){
    $f=new Fixture();$a=$f->app;$stock=simpleIngredient($f,'Custom wings','piece');$id=$a->db->insert('menu_items',['name'=>'Basket of Wings — 5 pieces, 1 flavor','category'=>'Food','price'=>24800,'stock_tracked'=>1]);
    $mapping=$a->db->insert('stock_mappings',['menu_item_id'=>$id,'inventory_id'=>$stock,'quantity_per_unit'=>60000]);$before=$a->db->record('stock_mappings',$mapping);
    $r=CafeCatalogUpgrade::run($a);simpleSame($r['summary']['linked'],1);simpleSame($a->db->record('stock_mappings',$mapping),$before);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM stock_mappings WHERE menu_item_id=?',[$id])['n'],1);simpleSame($r['summary']['preserved_recipe_conflicts'],[]);
});
simpleTest('Owner can directly create and edit menu items with one audit and versioned changes',function(){
    $f=simpleFixture();$a=$f->app;$before=(int)$a->db->one('SELECT COUNT(*) AS n FROM approval_requests')['n'];
    $r=$a->catalog->saveMenu($f->actor('owner1'),['name'=>'Owner breakfast','price'=>'89.00','section'=>'Food','menu_group'=>'Solo Meals','category'=>'Breakfast','serving'=>'solo']);
    $row=$a->db->record('menu_items',$r['id']);simpleSame((int)$row['price'],8900);simpleSame($r['version'],1);
    $edited=$a->catalog->saveMenu($f->actor('owner1'),['id'=>$r['id'],'version'=>1,'price'=>'90.00']);simpleSame($edited['version'],2);
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['id'=>$r['id'],'version'=>1,'price'=>'91.00']),'STALE_RECORD');
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM approval_requests')['n'],$before);$a->audit->verify();
});
simpleTest('Lead price editing and stale owner authentication remain blocked without mutations',function(){
    $f=simpleFixture();$a=$f->app;$item=simpleItem($a,'Beef Pares');$before=simpleState($a);
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('lead'),['id'=>$item['id'],'version'=>1,'price'=>'1.00']),'FORBIDDEN');
    $stale=$f->actor('owner1');$stale['factor_at']=gmdate('Y-m-d H:i:s',$f->clock->timestamp()-301);
    simpleReject(fn()=>$a->catalog->saveMenu($stale,['id'=>$item['id'],'version'=>1,'price'=>'1.00']),'REAUTH_REQUIRED');simpleSame(simpleState($a),$before);
});
simpleTest('Lead may toggle availability but cannot smuggle a price or bypass a stale version',function(){
    $f=simpleFixture();$a=$f->app;$item=simpleItem($a,'Beef Pares');$r=$a->catalog->setAvailability($f->actor('lead'),['id'=>$item['id'],'version'=>1,'status'=>'unavailable']);
    simpleSame($r['version'],2);simpleSame((int)$a->db->record('menu_items',(int)$item['id'])['price'],16900);
    simpleReject(fn()=>$a->catalog->setAvailability($f->actor('lead'),['id'=>$item['id'],'version'=>2,'status'=>'available','price'=>'1.00']),'INPUT');
    simpleReject(fn()=>$a->catalog->setAvailability($f->actor('lead'),['id'=>$item['id'],'version'=>1,'status'=>'available']),'STALE_RECORD');
});
simpleTest('Food and drink taxonomy offers only relevant groups, servings and temperatures',function(){
    $f=simpleFixture();$a=$f->app;$filters=$a->catalog->menu($f->actor('lead'))['filter_options'];
    simpleSame($filters['groups']['Drinks'],[]);simpleSame($filters['temperatures']['Food'],[]);simpleTrue(in_array('Solo Meals',$filters['groups']['Food'],true),'Food meal group missing');simpleTrue(in_array('Coffee',$filters['categories']['Drinks'],true),'Coffee category missing');simpleTrue(!in_array('Coffee',$filters['categories']['Food'],true),'Drink category leaked to Food');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['name'=>'Bad food','price'=>'1.00','section'=>'Food','category'=>'Snacks','temperature'=>'hot']),'INPUT');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['name'=>'Bad drink','price'=>'1.00','section'=>'Drinks','category'=>'Coffee','menu_group'=>'Solo Meals']),'CATEGORY');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['name'=>'Bad group drink','price'=>'1.00','section'=>'Drinks','category'=>'Coffee','serving'=>'group']),'INPUT');
});
simpleTest('Retired recipe editor preserves existing mapping and stock regardless of requested edits',function(){
    $f=simpleFixture();$a=$f->app;$item=simpleItem($a,'Beef Pares');$stock=simpleIngredient($f,'Retained beef definition');$map=$a->db->insert('stock_mappings',['menu_item_id'=>$item['id'],'inventory_id'=>$stock,'quantity_per_unit'=>805000]);$before=simpleState($a);
    simpleReject(fn()=>$a->catalog->saveRecipe($f->actor('lead'),['id'=>$item['id']]),'FORBIDDEN');simpleReject(fn()=>$a->catalog->saveRecipe($f->actor('owner1'),['id'=>$item['id'],'version'=>1,'ingredients'=>[]]),'MANUAL_INVENTORY');simpleSame(simpleState($a),$before);$a->audit->verify();
});
simpleTest('Unused flavor options can be cleared and Unli covers cannot acquire a sale-time recipe',function(){
    $f=simpleFixture();$a=$f->app;$r=$a->catalog->saveMenu($f->actor('owner1'),['name'=>'New snack','price'=>'25.00','section'=>'Food','category'=>'Snacks','flavor_family'=>'fries']);
    $a->catalog->saveMenu($f->actor('owner1'),['id'=>$r['id'],'version'=>1,'flavor_family'=>null]);simpleSame($a->db->one('SELECT flavor_family FROM menu_item_profiles WHERE menu_item_id=?',[$r['id']])['flavor_family'],null);
    $unli=simpleItem($a,'Unli Wings + Rice + Drinks — Regular');simpleReject(fn()=>$a->catalog->saveRecipe($f->actor('owner1'),['id'=>$unli['id'],'version'=>1,'recipe_status'=>'untracked','ingredients'=>[]]),'MANUAL_INVENTORY');
});
simpleTest('New flavored wing items require a positive piece count without inventory linkage',function(){
    $f=simpleFixture();$a=$f->app;$data=['name'=>'Owner wing plate','price'=>'150.00','section'=>'Food','category'=>'Wings','flavor_family'=>'wing'];
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),$data),'WING_RECIPE');
    $r=$a->catalog->saveMenu($f->actor('owner1'),[...$data,'wing_pieces'=>3]);simpleSame((int)$a->db->record('menu_items',$r['id'])['stock_tracked'],0);
    simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM stock_mappings WHERE menu_item_id=?',[$r['id']])['n'],0);simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);
});
simpleTest('Finite wing basket labels and flavor selection need no ingredient mapping',function(){
    $f=simpleFixture();$a=$f->app;$basket=simpleItem($a,'Basket of Wings — 5 pieces, 1 flavor');simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM stock_mappings WHERE menu_item_id=?',[$basket['id']])['n'],0);
    $r=$a->catalog->saveMenu($f->actor('owner1'),['id'=>$basket['id'],'version'=>1,'name'=>'Owner basket name']);simpleSame($r['version'],2);simpleSame((int)$a->db->one('SELECT wing_pieces FROM menu_item_profiles WHERE menu_item_id=?',[$basket['id']])['wing_pieces'],5);simpleSame((int)$a->db->record('menu_items',(int)$basket['id'])['stock_tracked'],0);
});
simpleTest('Paid order snapshots keep their names and prices after menu edits; used package changes are refused',function(){
    $f=simpleFixture();$a=$f->app;$db=$a->db;$a->reports->open($f->actor('lead'),['opening_float'=>'0.00']);$item=simpleItem($a,'Beef Pares');
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$item['id'],'quantity'=>1]],'submission_key'=>Crypto::token()]);$order=$db->record('customer_orders',$o['id']);
    $a->pos->pay($f->actor('lead'),['id'=>$o['id'],'version'=>$order['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$order['total_amount']),'submission_key'=>Crypto::token()]);
    $lines=$db->rows('SELECT * FROM order_items WHERE order_id=?',[$o['id']]);$snapshots=$db->rows('SELECT * FROM order_item_profiles ORDER BY id');
    $r=$a->catalog->saveMenu($f->actor('owner1'),['id'=>$item['id'],'version'=>1,'name'=>'Renamed by owner','price'=>'175.00']);simpleSame($db->rows('SELECT * FROM order_items WHERE order_id=?',[$o['id']]),$lines);simpleSame($db->rows('SELECT * FROM order_item_profiles ORDER BY id'),$snapshots);
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['id'=>$item['id'],'version'=>$r['version'],'flavor_family'=>'fries']),'MENU_IN_USE');$a->audit->verify();
});
simpleTest('Student packages cannot point at mismatched inclusions or exceed their paired regular price',function(){
    $f=simpleFixture();$a=$f->app;$student=simpleItem($a,'Unli Wings + Rice + Drinks — Student');$regular=simpleItem($a,'Unli Wings + Rice + Drinks — Regular');$fries=simpleItem($a,'Unli Wings + Rice + Drinks + Fries — Regular');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['id'=>$student['id'],'version'=>1,'regular_menu_item_id'=>$fries['id']]),'REGULAR_RATE_REQUIRED');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['id'=>$student['id'],'version'=>1,'price'=>'450.00']),'REGULAR_RATE_REQUIRED');
    simpleReject(fn()=>$a->catalog->saveMenu($f->actor('owner1'),['id'=>$regular['id'],'version'=>1,'price'=>'398.00']),'REGULAR_RATE_REQUIRED');
});
simpleTest('Direct serving-label editing is protected and preserves historical mapping rows',function(){
    $f=simpleFixture();$a=$f->app;$stock=simpleIngredient($f,'Retained rice stock');$p=$a->db->one("SELECT * FROM service_portions WHERE service_kind='rice'");$map=$a->db->insert('service_stock_mappings',['portion_id'=>$p['id'],'inventory_id'=>$stock,'quantity_per_portion'=>1800000]);$old=$a->db->record('service_stock_mappings',$map);
    $data=['id'=>$p['id'],'version'=>1,'service_kind'=>'rice','portion_label'=>'Rice bowl serving','status'=>'confirmed'];simpleReject(fn()=>$a->catalog->savePortion($f->actor('lead'),$data),'FORBIDDEN');simpleReject(fn()=>$a->catalog->savePortion($f->actor('owner1'),[...$data,'recipe'=>[['inventory_id'=>$stock,'quantity_per_portion'=>'180']]]),'MANUAL_INVENTORY');
    $r=$a->catalog->savePortion($f->actor('owner1'),$data);simpleSame($r['version'],2);simpleReject(fn()=>$a->catalog->savePortion($f->actor('owner1'),$data),'STALE_RECORD');$a->catalog->savePortion($f->actor('owner1'),['id'=>$p['id'],'version'=>2,'status'=>'inactive']);simpleSame($a->db->record('service_stock_mappings',$map),$old);simpleSame((int)$a->db->record('inventory_items',$stock)['current_stock'],0);
});
simpleTest('Retired flavor recipes cannot be changed but manual flavor availability still works',function(){
    $f=simpleFixture();$a=$f->app;$flavor=$a->db->one("SELECT f.* FROM flavors f JOIN flavor_profiles p ON p.flavor_id=f.id WHERE p.display_name='Original'");$stock=simpleIngredient($f,'Retained flavor base','piece');$map=$a->db->insert('stock_mappings',['flavor_id'=>$flavor['id'],'inventory_id'=>$stock,'quantity_per_unit'=>10000]);$old=$a->db->record('stock_mappings',$map);
    simpleReject(fn()=>$a->catalog->saveFlavorRecipe($f->actor('lead'),['id'=>$flavor['id']]),'FORBIDDEN');simpleReject(fn()=>$a->catalog->saveFlavorRecipe($f->actor('owner1'),['id'=>$flavor['id'],'version'=>1,'ingredients'=>[]]),'MANUAL_INVENTORY');$a->catalog->flavor($f->actor('owner1'),['id'=>$flavor['id'],'version'=>1,'name'=>'Original','family'=>'wing','status'=>'unavailable']);simpleSame($a->db->record('stock_mappings',$map),$old);simpleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);$a->audit->verify();
});
simpleTest('Serving labels support named-diner refills while physical stock is recorded separately',function(){
    $f=simpleFixture();$a=$f->app;$db=$a->db;$wing=(int)$db->one("SELECT id FROM inventory_items WHERE name='Raw chicken wings'")['id'];$flavor=(int)$db->one("SELECT flavor_id FROM flavor_profiles WHERE display_name='Original'")['flavor_id'];$rice=simpleIngredient($f,'Measured rice for service');simpleReceive($f,$wing,'30');simpleReceive($f,$rice,'1000');
    $a->reports->open($f->actor('lead'),['opening_float'=>'0.00']);$table=$a->catalog->table($f->actor('owner1'),['table_number'=>1]);$item=simpleItem($a,'Unli Wings + Rice + Drinks — Regular');
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$item['id'],'quantity'=>2]],'submission_key'=>Crypto::token()]);$order=$db->record('customer_orders',$o['id']);$a->pos->pay($f->actor('lead'),['id'=>$o['id'],'version'=>$order['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$order['total_amount']),'table_id'=>$table['id'],'submission_key'=>Crypto::token()]);
    $sid=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$o['id']])['id'];$f->registerDiners($sid,'Recipe test diner');$batch=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>$flavor,'pieces'=>12]]]);
    foreach(['in_progress','ready','served']as $status){$batch=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$batch['id'],'version'=>$batch['record_version'],'status'=>$status,'handoff_confirmed'=>$status==='served']);}
    $r=$a->sessions->logRefill($f->actor('lead'),['session_id'=>$sid,'kind'=>'rice','quantity'=>2,'diner_ids'=>$f->dinerIds($sid,'rice'),'submission_key'=>Crypto::token()]);simpleSame($r['recipe_status'],'manual');
    $p=$db->one("SELECT * FROM service_portions WHERE service_kind='rice'");$a->catalog->savePortion($f->actor('owner1'),['id'=>$p['id'],'version'=>$p['record_version'],'portion_label'=>'Rice bowl serving']);
    $a->sessions->updateRefill($f->actor('lead'),['id'=>$r['id'],'version'=>1,'status'=>'in_progress']);simpleSame((int)$db->record('inventory_items',$rice)['current_stock'],10000000);
    $snapshot=$db->one('SELECT recipe_snapshot FROM refill_service_details WHERE refill_id=?',[$r['id']])['recipe_snapshot'];simpleTrue($snapshot!==null,'Prepared portion snapshot missing');
    $a->sessions->updateRefill($f->actor('lead'),['id'=>$r['id'],'version'=>2,'status'=>'completed']);simpleSame((int)$db->record('inventory_items',$rice)['current_stock'],10000000);simpleSame($db->one('SELECT recipe_snapshot FROM refill_service_details WHERE refill_id=?',[$r['id']])['recipe_snapshot'],$snapshot);
    simpleSame(count($f->dinerIds($sid)),2);simpleSame($a->inventory->reconcile($f->actor('lead')),[]);$a->audit->verify();
});

$report=['suite'=>'simple-catalog','passed'=>count($results)-$failures,'failed'=>$failures,'results'=>$results,'scope'=>'Native PHP 8.4 with SQLite fixtures and synthetic authentication factors. No browser, hardware, SMTP, deployed database or physical stock claims.'];
if(!empty($argv[1]))file_put_contents($argv[1],json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo ($report['passed']).'/'.count($results)." passed\n";
exit($failures?1:0);
