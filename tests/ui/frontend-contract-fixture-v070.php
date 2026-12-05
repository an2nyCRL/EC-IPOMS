<?php
declare(strict_types=1);
/** Synthetic, disposable domain responses for frontend contract tests. No live database or mail. */
require dirname(__DIR__,2).'/bootstrap.php';
require dirname(__DIR__).'/Fixtures.php';
use EclissiTests\Fixture;
use Eclissi\Core\{Crypto,Decimal};
use Eclissi\Security\Gate;

$f=new Fixture();$f->clock->time=time();$a=$f->app;$db=$a->db;
foreach(['inventory'=>5,'inventory_viewer'=>6]as $name=>$role){
    $f->users[$name]=$db->insert('staff',['full_name'=>ucwords(str_replace('_',' ',$name)).' Synthetic','username'=>$name,'email'=>$name.'@example.test','email_key'=>$name.'@example.test','password_hash'=>$a->crypto->password('Fixture-57!'),'role_id'=>$role,'status'=>'active','email_verified_at'=>$f->clock->now(),'security_ready_at'=>$f->clock->now(),'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
}
$a->reports->open($f->actor('lead'),['opening_float'=>'1000']);
$regular=$db->insert('menu_items',['name'=>'Synthetic 12oz tea','category'=>'Drinks','price'=>8000,'is_unli'=>0,'stock_tracked'=>0]);
$unli=$db->insert('menu_items',['name'=>'Synthetic Unli wings','category'=>'Food','price'=>44900,'is_unli'=>1,'stock_tracked'=>0]);
$flavor=$db->insert('flavors',['name'=>'Synthetic Original']);$flavor2=$db->insert('flavors',['name'=>'Synthetic Garlic']);
$table=$db->insert('dining_tables',['table_number'=>1]);$table2=$db->insert('dining_tables',['table_number'=>2]);$table3=$db->insert('dining_tables',['table_number'=>3]);
$pending=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$unli,'quantity'=>1]],'table_id'=>$table,'first_flavors'=>[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$flavor2,'pieces'=>3]],'submission_key'=>Crypto::token()])['id'];
$food=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$regular,'quantity'=>1]],'table_id'=>$table2,'submission_key'=>Crypto::token()])['id'];
$o=$db->record('customer_orders',$food);$a->pos->pay($f->actor('cashier'),['target'=>'order','id'=>$food,'version'=>$o['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'submission_key'=>Crypto::token()]);
$paidUnli=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$unli,'quantity'=>1]],'table_id'=>$table2,'first_flavors'=>[['flavor_id'=>$flavor,'pieces'=>3],['flavor_id'=>$flavor2,'pieces'=>3]],'submission_key'=>Crypto::token()])['id'];
$o=$db->record('customer_orders',$paidUnli);$a->pos->pay($f->actor('cashier'),['target'=>'order','id'=>$paidUnli,'version'=>$o['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'submission_key'=>Crypto::token()]);
$inventory=$a->inventory->create($f->actor('owner1'),['name'=>'Synthetic chicken wings','unit'=>'piece','reorder_level'=>'5','target_stock'=>'20','expiry_mode'=>'required'])['id'];
$supplier=$a->inventory->supplier($f->actor('inventory'),['name'=>'Synthetic supplier','contact_person'=>'QA contact','contact'=>'09000000000','email'=>'supplier@example.test','address'=>'Synthetic address','notes'=>'UI fixture only'])['id'];
$a->inventory->receive($f->actor('inventory'),['inventory_id'=>$inventory,'quantity'=>'12','unit_cost'=>'20','purchase_date'=>$f->clock->date(),'expires_on'=>gmdate('Y-m-d',time()+7*86400),'lot_code'=>'SYNTHETIC-LOT','supplier_id'=>$supplier,'submission_key'=>Crypto::token()]);
$a->onboarding->updateProfile($f->actor('cashier'),['version'=>1,'full_name'=>'Cashier Test','phone'=>'09000000000','emergency_name'=>'Synthetic contact','emergency_relationship'=>'Sibling','emergency_phone'=>'09000000001']);
$roles=['owner'=>'owner1','lead'=>'lead','cashier'=>'cashier','kitchen'=>'kitchen','inventory'=>'inventory','inventory_viewer'=>'inventory_viewer'];
$users=[];$byRole=[];
foreach($roles as $role=>$name){
    $actor=$f->actor($name);$users[$role]=Gate::publicUser($actor);
    $responses=['/api/dashboard'=>$a->reports->dashboard($actor),'/api/account/profile'=>$a->onboarding->profile($actor)];
    if(in_array($role,['owner','lead','cashier'],true)){
        $responses['/api/menu']=$a->catalog->menu($actor);$responses['/api/orders']=$a->pos->history($actor);$responses['/api/order']=$a->pos->detail($actor,$pending);
        $responses['/api/payment-qr']=$a->paymentQr->view($actor);$responses['/api/penalties']=$a->penalties->list($actor);
        if($role!=='cashier')$responses['/api/penalties/candidates']=$a->penalties->candidates($actor);
        $responses['/api/approvals']=$a->governance->list($actor);
    }
    if(in_array($role,['owner','lead','cashier','kitchen'],true)){
        $responses['/api/service/tables']=$a->tableService->list($actor);$responses['/api/service/kitchen']=$a->tableService->kitchen($actor);
        $responses['/api/flavors']=$a->catalog->flavors($actor);$responses['/api/sessions']=$a->sessions->list($actor);$responses['/api/refills']=$a->sessions->refills($actor);
        $responses['/api/sessions-initial']=$a->sessions->list($actor,['view'=>'initial']);
    }
    if(in_array($role,['owner','lead','inventory','inventory_viewer'],true)){
        $responses['/api/inventory']=$a->inventory->list($actor);$responses['/api/inventory/purchase-orders']=$a->purchasing->list($actor);
        $responses['/api/reports/options']=$a->reports->options($actor);
    }
    if(in_array($role,['owner','lead'],true)){$responses['/api/days']=$a->reports->days($actor);$responses['/api/days/preview']=$a->reports->previewClose($actor,1);}
    if($role==='owner'){$responses['/api/staff/access']=$a->onboarding->staff($actor);$responses['/api/billing/settings']=$a->billingSettings->view($actor);$responses['/api/adjustments']=$a->finance->list($actor);}
    $byRole[$role]=$responses;
}
$reports=[];foreach(['sales','transactions','inventory','session','activity']as $type)$reports[$type]=$a->reports->report($f->actor('owner1'),['type'=>$type,'from'=>$f->clock->date(),'to'=>$f->clock->date()]);
$out=['meta'=>['synthetic_only'=>true,'server_time'=>$f->clock->now(),'date'=>$f->clock->date(),'pending_order_id'=>$pending,'regular_order_id'=>$food,'unli_order_id'=>$paidUnli,'flavor_id'=>$flavor,'second_flavor_id'=>$flavor2,'table_id'=>$table,'inventory_id'=>$inventory], 'users'=>$users,'responses'=>$byRole,'auth_options'=>$a->onboarding->options(),'reports'=>$reports];
echo json_encode($out,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
