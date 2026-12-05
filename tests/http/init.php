<?php
if(PHP_SAPI!=='cli'||!getenv('ECIPOMS_HTTP_FIXTURE'))exit(1);
$root=dirname(__DIR__,2);$tmp=getenv('ECIPOMS_HTTP_FIXTURE');
require $root.'/bootstrap.php';require $root.'/tests/SqliteFfiDriver.php';require $root.'/tests/Fixtures.php';
$f=new EclissiTests\Fixture($tmp.'/app.sqlite');
$a=$f->app;$d=$a->db;
$config=$a->config->all();$config['APP_ORIGIN']=getenv('ECIPOMS_HTTP_ORIGIN');$config['APP_ENV']='development';$a->audit->record($f->users['owner1'],'demo.seeded','development',['synthetic_http_fixture'=>true]);file_put_contents($tmp.'/config.json',json_encode($config));chmod($tmp.'/config.json',0600);file_put_contents($tmp.'/worker.json',json_encode($f->worker->all()));chmod($tmp.'/worker.json',0600);file_put_contents($tmp.'/time',(string)$f->clock->time);
$a->reports->open($f->actor('admin'),['opening_float'=>'1000.00']);
$c=$d->insert('inventory_categories',['name'=>'Kitchen stock']);$stock=$d->insert('inventory_items',['category_id'=>$c,'name'=>'Chicken wings','unit'=>'piece','current_stock'=>10000000,'reorder_level'=>200000,'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);$d->insert('inventory_transactions',['inventory_id'=>$stock,'type'=>'opening','quantity'=>10000000,'quantity_delta'=>10000000,'balance_after'=>10000000,'source_key'=>'fixture:opening','recorded_by'=>$f->users['admin'],'created_at'=>$f->clock->now()]);
foreach([['Unli Wings','Unli Wings',29900,1],['Chicken Rice Bowl','Rice meals',15900,0],['Iced Tea','Beverages',6500,0],['Cafe Latte','Coffee',12000,0],['Garlic Fries','Sides',8500,0],['Waffle','Desserts',14500,0]]as [$n,$c,$p,$u])$d->insert('menu_items',['name'=>$n,'category'=>$c,'price'=>$p,'is_unli'=>$u]);
foreach(['Garlic Parmesan','Honey Soy','Classic Buffalo']as $n){$id=$d->insert('flavors',['name'=>$n]);$d->insert('stock_mappings',['flavor_id'=>$id,'inventory_id'=>$stock,'quantity_per_unit'=>10000]);}
foreach([['Senior Citizen','senior'],['PWD','pwd']]as [$n,$k])$d->insert('discounts',['name'=>$n,'kind'=>$k,'value'=>2000,'requires_validation'=>1]);
for($i=1;$i<=6;$i++)$d->insert('dining_tables',['table_number'=>$i]);
echo "UI fixture ready\n";

// Seed PINs through the actual self-service proof exchange (test fixture only).
foreach(['cashier'=>'482915','lead'=>'693827','kitchen'=>'918274'] as $name=>$pin){
    $u=$f->actor($name);$ctx='fixture-pin-'.$name;
    $r=$a->terminals->requestPin($u,['current_password'=>'A reliable test passphrase 456!'],$ctx,'fixture-pin');
    $g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),$ctx,'fixture-pin');
    $a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>$pin,'confirmation'=>$pin],$ctx);
}
