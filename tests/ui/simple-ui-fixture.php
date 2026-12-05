<?php
declare(strict_types=1);
/** Disposable UI inspection data only. Never connects to or changes a deployed database. */
$source=getenv('ECIPOMS_SOURCE') ?: dirname(__DIR__,2);
require $source.'/bootstrap.php';require $source.'/tests/Fixtures.php';
use EclissiTests\Fixture;
use Eclissi\Core\{Crypto,Decimal,Config};
use Eclissi\Security\Gate;
$f=new Fixture();$f->clock->time=time()-8100;$f->app=new Eclissi\Application(new Config([...$f->app->config->all(),'APP_ENV'=>'development','BUSINESS_NAME'=>'Eclissi Cafe and Unlimited Wings','BUSINESS_ADDRESS'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','APP_ORIGIN'=>'https://192.168.1.50:8443']),$f->app->db,$f->clock,new EclissiTests\TestFactors());$a=$f->app;$db=$a->db;$a->audit->record($f->users['owner1'],'demo.seeded','development',['synthetic_ui_fixture'=>true]);
function user(Fixture $f,string $who='lead'):array{return $f->actor($who);}
function item(Fixture $f,string $name):int{return (int)$f->app->db->one('SELECT id FROM menu_items WHERE name=?',[$name])['id'];}
function flavor(Fixture $f,string $name):int{return (int)$f->app->db->one('SELECT id FROM flavors WHERE name=?',[$name])['id'];}
function order(Fixture $f,array $lines):int{return $f->app->pos->create(user($f),['items'=>$lines,'submission_key'=>Crypto::token()])['id'];}
function paid(Fixture $f,int $order,int $table):array{$a=$f->app;$r=$a->db->record('customer_orders',$order);$p=$a->pos->pay(user($f),['id'=>$order,'version'=>$r['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$r['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);$i=$a->pos->invoice(user($f),(int)$p['payment_id']);return ['order_id'=>$order,'payment_id'=>(int)$p['payment_id'],'invoice_id'=>(int)$i['invoice_id']];}
function initial(Fixture $f,int $order,array $allocations,bool $serve,array $names=[]):int{
 $a=$f->app;$s=$a->db->one('SELECT * FROM dining_sessions WHERE order_id=?',[$order]);$sid=(int)$s['id'];$b=$a->db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);
 $a->sessions->setInitialFlavors(user($f),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>$allocations]);
 if($serve){
  $diners=$f->registerDiners($sid);
  foreach($diners as $i=>$d)if(isset($names[$i]))$a->sessions->renameDiner(user($f),['id'=>$d['id'],'version'=>$d['record_version'],'display_name'=>$names[$i]]);
  foreach(['in_progress','ready']as $status){$b=$a->db->record('initial_batches',(int)$b['id']);$a->sessions->updateInitial(user($f),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status]);}
  foreach($diners as $i=>$d){if($i)$f->clock->advance(60);$s=$a->db->record('dining_sessions',$sid);$a->sessions->handoffDiners(user($f),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>[(int)$d['id']],'handoff_confirmed'=>true]);}
 }
 return $sid;
}
function receipt(Fixture $f,int $inventory,string $quantity,string $reference):void{$f->app->inventory->receive(user($f),['inventory_id'=>$inventory,'quantity'=>$quantity,'reference'=>'UI-FIXTURE-'.$reference,'submission_key'=>Crypto::token()]);}
$a->billingSettings->initializeCustomerSummary();
foreach([['Senior Citizen','senior'],['PWD','pwd']]as [$label,$kind])$db->insert('discounts',['name'=>$label,'kind'=>$kind,'value'=>2000,'requires_validation'=>1]);
$import=Eclissi\Tools\CafeCatalogUpgrade::run($a);$wing=(int)$db->one('SELECT id FROM inventory_items WHERE name=?',['Raw chicken wings'])['id'];
foreach([1,2,3,4]as $number)$a->catalog->table(user($f,'owner1'),['table_number'=>$number]);
$a->reports->open(user($f),['opening_float'=>'1000.00']);receipt($f,$wing,'600','WINGS');
$rice=(int)$db->one('SELECT id FROM inventory_items WHERE name=?',['Uncooked rice'])['id'];receipt($f,$rice,'5000','RICE');
$legacy=$a->inventory->create(user($f),['name'=>'Cooked rice — earlier synthetic record','unit'=>'portion','reorder_level'=>'0'])['id'];
$db->insert('inventory_item_setup',['inventory_id'=>$legacy,'source_key'=>'ui-fixture-only','source_code'=>'ui-legacy-rice','origin'=>'legacy_sample','note'=>'Synthetic earlier setup record used to verify retained-history filtering.','created_at'=>$f->clock->now()]);
receipt($f,$legacy,'5','LEGACY-RICE');
foreach([['usage','1000','Rice prepared for lunch service'],['waste','50','Damaged rice packaging; discarded stock']]as [$kind,$quantity,$reason]){$stock=$db->record('inventory_items',$rice);$a->inventory->useStock(user($f),['inventory_id'=>$rice,'version'=>$stock['record_version'],'quantity'=>$quantity,'kind'=>$kind,'reason'=>$reason,'submission_key'=>Crypto::token()]);}
$basket=order($f,[['menu_item_id'=>item($f,'Basket of Wings — 5 pieces, 1 flavor'),'quantity'=>1,'options'=>['flavor_id'=>flavor($f,'Garlic Parmesan')]]]);$sales=[paid($f,$basket,3)];
$groupA=order($f,[['menu_item_id'=>item($f,'Unli Wings + Rice + Drinks — Student'),'quantity'=>2,'options'=>['student_verified'=>true]],['menu_item_id'=>item($f,'Unli Wings + Rice + Drinks + Fries — Regular'),'quantity'=>1]]);$sales[]=paid($f,$groupA,1);$sessionA=initial($f,$groupA,[['flavor_id'=>flavor($f,'Original'),'pieces'=>12],['flavor_id'=>flavor($f,'Mango Habanero'),'pieces'=>6]],true,['Ana','Ben','Cara']);
$f->clock->advance(300);
$groupB=order($f,[['menu_item_id'=>item($f,'Unli Wings + Rice + Drinks — Regular'),'quantity'=>2]]);$sales[]=paid($f,$groupB,1);$sessionB=initial($f,$groupB,[['flavor_id'=>flavor($f,'Lvl2'),'pieces'=>6],['flavor_id'=>flavor($f,'Honey Butter'),'pieces'=>6]],true,['Diego','Ella']);
$f->clock->advance(300);
$groupC=order($f,[['menu_item_id'=>item($f,'Unli Wings + Rice + Drinks + Fries — Student'),'quantity'=>1,'options'=>['student_verified'=>true]]]);$sales[]=paid($f,$groupC,2);$sessionC=initial($f,$groupC,[['flavor_id'=>flavor($f,'Lemon Glaze'),'pieces'=>6]],false);
$a->sessions->logRefill(user($f),['session_id'=>$sessionA,'diner_ids'=>$f->dinerIds($sessionA),'flavors'=>[['flavor_id'=>flavor($f,'Sriracha'),'pieces'=>6]],'submission_key'=>Crypto::token()]);
$a->sessions->logRefill(user($f),['session_id'=>$sessionA,'diner_ids'=>$f->dinerIds($sessionA,'fries'),'kind'=>'fries','quantity'=>1,'flavor_id'=>flavor($f,'Cheese'),'submission_key'=>Crypto::token()]);
$a->sessions->logRefill(user($f),['session_id'=>$sessionB,'diner_ids'=>$f->dinerIds($sessionB,'rice'),'kind'=>'rice','quantity'=>2,'submission_key'=>Crypto::token()]);
$pendingRefillSnapshot=$a->sessions->refills(user($f));
$pending=order($f,[['menu_item_id'=>item($f,'Beef Pares'),'quantity'=>1],['menu_item_id'=>item($f,'Basket of Wings — 5 pieces, 1 flavor'),'quantity'=>1,'options'=>['flavor_id'=>flavor($f,'Spicy Korean')]]]);
$stock=$db->record('inventory_items',$wing);$a->inventory->count(user($f),['inventory_id'=>$wing,'version'=>$stock['record_version'],'counted_quantity'=>Decimal::format((int)$stock['current_stock']-20000,4),'notes'=>'UI fixture observation only; no adjustment posted','submission_key'=>Crypto::token()]);
$a->inventory->receive(user($f),['inventory_id'=>$wing,'quantity'=>'25','supplier_name'=>'Baguio Poultry Supply (QA fixture)','purchase_date'=>$f->clock->date(),'unit_cost'=>'20.00','receipt_image'=>['name'=>'supplier-fixture.png','data_url'=>'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZgB4AAAAASUVORK5CYII='],'submission_key'=>Crypto::token()]);
$f->clock->advance(7200);Eclissi\Tools\Maintenance::expire($a);
$session=$db->record('dining_sessions',$sessionA);$a->penalties->assess(user($f),['session_id'=>$sessionA,'version'=>$session['record_version'],'pieces'=>2,'violation_details'=>'Two actual leftover wings observed at checkout (synthetic fixture)','confirmed'=>true,'warning_only'=>false,'submission_key'=>Crypto::token()]);
$day=$a->pos->openDay();$responses=['/api/dashboard'=>$a->reports->dashboard(user($f,'owner1')),'/api/menu'=>$a->catalog->menu(user($f,'owner1')),'/api/flavors'=>$a->catalog->flavors(user($f)), '/api/orders'=>$a->pos->history(user($f)), '/api/sessions'=>$a->sessions->list(user($f)), '/api/refills'=>$a->sessions->refills(user($f)), '/api/inventory'=>$a->inventory->list(user($f)), '/api/inventory/reconcile'=>$a->inventory->reconcile(user($f)), '/api/days'=>$a->reports->days(user($f)), '/api/days/preview'=>$a->reports->previewClose(user($f),(int)$day['id']), '/api/billing/settings'=>$a->billingSettings->view(user($f,'owner1')), '/api/penalties'=>$a->penalties->list(user($f)), '/api/penalties/candidates'=>$a->penalties->candidates(user($f)), '/api/adjustments'=>$a->finance->list(user($f,'owner1')), '/api/approvals'=>$a->governance->list(user($f,'owner1'))];
$responses['/api/billing/verification-guide']=$a->billingSettings->verificationGuide(user($f));$responses['/api/terminals']=[];$responses['/api/deployment/access']=['url'=>'https://192.168.1.50:8443','host'=>'192.168.1.50','lan_configured'=>true,'https'=>true,'qr_data_uri'=>'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzMDAiIGhlaWdodD0iMzAwIj48dGV4dCB4PSIxMCIgeT0iNDAiPlFBIHBsYWNlaG9sZGVyPC90ZXh0Pjwvc3ZnPg==','device_access_tested'=>false,'steps'=>['Join the same Wi-Fi','Trust the HTTPS certificate','Open the configured address','Enroll the browser and use an individual PIN'],'startup'=>'The host must already be on and Docker running.'];
$details=[];foreach([...array_column($sales,'order_id'),$pending]as $id)$details[$id]=$a->pos->detail(user($f),$id);
$invoices=[];foreach($sales as $sale)$invoices[$sale['invoice_id']]=$a->pos->copy(user($f),$sale['invoice_id']);
$reports=[];foreach(['sales','inventory','session','flavor_demand']as $type)$reports[$type]=$a->reports->report(user($f),['type'=>$type,'from'=>$day['business_date'],'to'=>$f->clock->date()]);
$out=['meta'=>['fixture_only'=>true,'origin'=>'Actual PHP domain service responses from isolated native PDO SQLite fixtures; QR SVG is an explicit nonfunctional placeholder','limitations'=>'Visual inspection data only; no HTTP/authentication/deployment/network mail or registered invoice claim.','server_time'=>$f->clock->now(),'generated_at'=>gmdate('c'),'shared_table'=>1,'shared_session_ids'=>[$sessionA,$sessionB],'expired_session_ids'=>[$sessionA,$sessionB],'usage_inventory_id'=>$rice,'legacy_inventory_id'=>$legacy,'pending_initial_session_id'=>$sessionC,'sample_invoice_id'=>$sales[1]['invoice_id'],'sample_order_id'=>$groupA,'pending_order_id'=>$pending], 'owner'=>Gate::publicUser(user($f,'owner1')),'lead'=>Gate::publicUser(user($f)), 'responses'=>$responses, 'order_details'=>$details, 'invoices'=>$invoices, 'reports'=>$reports, 'sessions_initial'=>$a->sessions->list(user($f),['view'=>'initial']), 'sessions_all'=>$a->sessions->list(user($f),['view'=>'all']), 'refills_all'=>$a->sessions->refills(user($f),0,['view'=>'all']),'refills_pending'=>$pendingRefillSnapshot];
function safeExport(mixed $value):mixed{if(!is_array($value))return $value;$out=[];foreach($value as $k=>$v){if(is_string($k)&&preg_match('/(?:password|secret|ciphertext|token_hash|submission_key|submission_hash|payload_hash|credential|source_json)/i',$k))continue;$out[$k]=safeExport($v);}return $out;}
$out=safeExport($out);$file=$argv[1]??__DIR__.'/ui-fixture-data.json';file_put_contents($file,json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['file'=>$file,'menus'=>count($responses['/api/menu']['items']),'flavors'=>count($responses['/api/flavors']),'sessions'=>count($responses['/api/sessions']['items']),'shared_table_count'=>$responses['/api/menu']['tables'][0]['table_session_count'],'pending_initial'=>count($out['sessions_initial']['items']),'refills'=>count($responses['/api/refills']['items']),'invoices'=>count($invoices),'bytes'=>filesize($file)],JSON_UNESCAPED_SLASHES)."\n";
