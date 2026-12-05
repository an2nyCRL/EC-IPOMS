<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Crypto,Decimal,Problem};
use Eclissi\Security\{Gate,TerminalAccess};
use EclissiTests\Fixture;

// Synthetic SQLite fixtures only. These checks exercise the same service entrypoints
// called by the API, including real order/payment snapshots and deliberately private
// approval payloads. They never inspect or change an installed cafe database.
$results=[];
function roleTest(string $name,callable $fn):void {
    global $results;
    try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: ".$e->getMessage()."\n";}
}
function roleSame(mixed $got,mixed $expected):void {if($got!==$expected)throw new RuntimeException('Expected '.json_encode($expected).' got '.json_encode($got));}
function roleTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function roleDenied(callable $fn,string $type='FORBIDDEN'):void {
    try{$fn();}catch(Problem $e){roleSame($e->type,$type);return;}
    throw new RuntimeException('Expected '.$type);
}
function roleStaff(Fixture $f,string $role):array {
    $old=$f->app->db->record('staff',$f->users['lead']);unset($old['id']);
    $old['username']=$role.'tester';$old['full_name']=$role.' Test';$old['email']=$role.'@example.test';$old['email_key']=$old['email'];
    $old['role_id']=(int)$f->app->db->one('SELECT id FROM roles WHERE code=?',[$role])['id'];
    $f->users[$role]=$f->app->db->insert('staff',$old);return $f->actor($role);
}
function roleApproval(Fixture $f,string $requester,string $action,string $marker,int $quorum=1):int {
    $payload=Crypto::canonical(['synthetic_private_marker'=>$marker]);
    return $f->app->db->insert('approval_requests',['requested_by'=>$f->users[$requester],'action'=>$action,'target_id'=>$f->users['cashier'],'target_version'=>1,'payload'=>$payload,'payload_hash'=>hash('sha256',$payload),'reason'=>'Synthetic boundary test','quorum'=>$quorum,'owner_only'=>1,'not_before'=>$f->clock->now(),'expires_at'=>$f->clock->after(300),'created_at'=>$f->clock->now()]);
}
function roleOrder(Fixture $f,bool $unli=false):array {
    $a=$f->app;$a->reports->open($f->actor('lead'),['opening_float'=>'500']);
    $table=$a->catalog->table($f->actor('owner1'),['table_number'=>1])['id'];
    $menu=$a->db->insert('menu_items',['name'=>$unli?'Synthetic wings package':'Synthetic meal','category'=>'Test only','price'=>12345,'is_unli'=>$unli?1:0]);
    $order=$a->pos->create($f->actor('cashier'),['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'table_id'=>$table,'submission_key'=>Crypto::token()]);
    $row=$a->db->record('customer_orders',$order['id']);
    $payment=$a->pos->pay($f->actor('cashier'),['id'=>$row['id'],'version'=>$row['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$row['total_amount']),'table_id'=>$table,'submission_key'=>Crypto::token()]);
    $invoice=$a->pos->invoice($f->actor('cashier'),$payment['payment_id']);
    return ['order'=>$row['id'],'table'=>$table,'payment'=>$payment['payment_id'],'invoice'=>$invoice['invoice_id']];
}

roleTest('Stored roles and owner flag override forged client role information',function(){
    $f=new Fixture();$a=$f->app;
    foreach(['cashier','lead','kitchen']as $who){
        $forged=[...$f->actor($who),'role'=>'owner','is_owner'=>1,'role_id'=>1];
        roleDenied(fn()=>$a->gate->owner($forged));roleSame($a->gate->user($f->users[$who])['role'],$who);
    }
    roleSame($a->gate->user($f->users['admin'])['role'],'unassigned');
    roleDenied(fn()=>$a->reports->dashboard($f->actor('admin')));
    roleSame(Gate::publicUser($f->actor('kitchen'))['capabilities'],['dashboard','kitchen','account']);
});

roleTest('Cashier and Lead can read sales while kitchen and inventory roles cannot',function(){
    $f=new Fixture();$a=$f->app;$ids=roleOrder($f);roleStaff($f,'inventory');roleStaff($f,'inventory_viewer');
    foreach(['owner1','lead','cashier']as $who){
        roleSame((int)$a->pos->detail($f->actor($who),$ids['order'])['order']['id'],(int)$ids['order']);
        roleTrue(count($a->pos->history($f->actor($who))['items'])===1);
        roleTrue(count($a->catalog->menu($f->actor($who))['items'])===1);
        roleTrue($a->pos->copy($f->actor($who),$ids['invoice'])!==[]);
    }
    foreach(['kitchen','inventory','inventory_viewer']as $who){
        roleDenied(fn()=>$a->pos->history($f->actor($who)));
        roleDenied(fn()=>$a->pos->detail($f->actor($who),$ids['order']));
        roleDenied(fn()=>$a->pos->copy($f->actor($who),$ids['invoice']));
        roleDenied(fn()=>$a->catalog->menu($f->actor($who)));
    }
});

roleTest('Cashier can read discount guidance without receiving receipt settings or adjustments',function(){
    $f=new Fixture();$a=$f->app;
    foreach(['owner1','lead','cashier']as $who)roleTrue($a->billingSettings->verificationGuide($f->actor($who))!==[]);
    foreach(['owner1','lead']as $who)roleTrue(isset($a->billingSettings->view($f->actor($who))['profile']));
    foreach(['cashier','kitchen']as $who){
        roleDenied(fn()=>$a->billingSettings->view($f->actor($who)));
        roleDenied(fn()=>$a->finance->list($f->actor($who)));
    }
    roleDenied(fn()=>$a->finance->list($f->actor('lead')));
    roleDenied(fn()=>$a->billingSettings->verificationGuide($f->actor('kitchen')));
    roleSame($a->finance->list($f->actor('owner1'))['items'],[]);
});

roleTest('Kitchen table and ticket reads retain service details and exclude prices',function(){
    $f=new Fixture();$a=$f->app;roleOrder($f);
    $kitchen=$a->tableService->list($f->actor('kitchen'));$cashier=$a->tableService->list($f->actor('cashier'));
    roleSame($kitchen['can_order'],false);roleSame($cashier['can_order'],true);
    roleTrue(!array_key_exists('paid_total',$kitchen['tables'][0]));
    roleTrue(!array_key_exists('total_amount',$kitchen['tables'][0]['orders'][0]));
    roleSame((int)$cashier['tables'][0]['paid_total'],12345);
    $queue=$a->tableService->kitchen($f->actor('kitchen'));roleSame(count($queue['items']),1);
    roleSame($queue['items'][0]['items'][0]['name'],'Synthetic meal');
    foreach(['unit_price','line_total','total_amount','billing_profile']as $field)roleTrue(!str_contains(json_encode($queue),'"'.$field.'"'),'Kitchen ticket leaked '.$field);
});

roleTest('Kitchen Unli reads include package eligibility without price or stored financial snapshot',function(){
    $f=new Fixture();$a=$f->app;roleOrder($f,true);
    $k=$a->sessions->list($f->actor('kitchen'))['items'][0];$c=$a->sessions->list($f->actor('cashier'))['items'][0];
    roleSame($k['entitlements'][0]['package_name'],'Synthetic wings package');
    roleTrue(array_key_exists('includes_rice',$k['entitlements'][0]));
    roleTrue(!array_key_exists('unit_price',$k['entitlements'][0]),'Kitchen Unli response includes package price.');
    roleTrue(!array_key_exists('entitlement_snapshot',$k['entitlements'][0]),'Kitchen Unli response includes raw financial snapshot.');
    roleSame((int)$c['entitlements'][0]['unit_price'],12345);
    roleTrue($a->sessions->refills($f->actor('kitchen'))['items']===[]);
});

roleTest('Kitchen can prepare tickets and Cashier can serve without changing preparation or money',function(){
    $f=new Fixture();$a=$f->app;roleOrder($f);$k=$a->db->one('SELECT * FROM kitchen_order_tickets');
    roleDenied(fn()=>$a->tableService->kitchenStatus($f->actor('cashier'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>'preparing']));
    $a->tableService->kitchenStatus($f->actor('kitchen'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>'preparing']);
    $k=$a->db->record('kitchen_order_tickets',$k['id']);
    $a->tableService->kitchenStatus($f->actor('kitchen'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>'ready']);
    $k=$a->db->record('kitchen_order_tickets',$k['id']);
    $a->tableService->kitchenStatus($f->actor('cashier'),['id'=>$k['id'],'version'=>$k['record_version'],'status'=>'served']);
    roleDenied(fn()=>$a->pos->pay($f->actor('kitchen'),[]));
    roleDenied(fn()=>$a->pos->create($f->actor('kitchen'),[]));
    roleDenied(fn()=>$a->tableService->close($f->actor('kitchen'),[]));
    roleSame((int)$a->db->one('SELECT COUNT(*) AS n FROM payments')['n'],1);
});

roleTest('Cashier approval list never exposes other staff or security approval payloads',function(){
    $f=new Fixture();$a=$f->app;
    $own=roleApproval($f,'cashier','order.cancel','cashier routine request');
    roleApproval($f,'lead','order.edit','another employee request');
    roleApproval($f,'owner1','assisted.recovery','private recovery evidence',2);
    // A historical security request by a staff member demoted to Cashier also stays private.
    roleApproval($f,'cashier','owner.invite','historic private owner email',2);
    $list=$a->governance->list($f->actor('cashier'),['view'=>'all']);
    roleSame(array_map('intval',array_column($list['items'],'id')),[$own]);
    roleTrue(!str_contains(json_encode($list),'private recovery evidence')&&!str_contains(json_encode($list),'historic private owner email'));
});

roleTest('Lead approval list is requester scoped and owner retains complete security history',function(){
    $f=new Fixture();$a=$f->app;$own=roleApproval($f,'lead','order.cancel','lead request');
    roleApproval($f,'cashier','order.edit','cashier request');roleApproval($f,'owner1','owner.invite','private owner evidence',2);
    roleSame(array_map('intval',array_column($a->governance->list($f->actor('lead'),['view'=>'all'])['items'],'id')),[$own]);
    roleSame(count($a->governance->list($f->actor('owner1'),['view'=>'all'])['items']),3);
    roleDenied(fn()=>$a->governance->list($f->actor('kitchen')));
    roleDenied(fn()=>$a->governance->securityOverview($f->actor('lead')));
    roleDenied(fn()=>$a->governance->securityOverview($f->actor('cashier')));
});

roleTest('Cashier can request order corrections but cannot approve or close the business day',function(){
    $f=new Fixture();$a=$f->app;
    foreach(['order.edit','order.cancel','discount.identity']as $action){
        $r=$a->governance->propose($f->actor('cashier'),['action'=>$action,'target_id'=>1,'target_version'=>1,'payload'=>['confirm'=>true],'reason'=>'Synthetic supervisor review']);
        roleSame((int)$r['requested_by'],$f->users['cashier']);
        roleDenied(fn()=>$a->governance->decide($f->actor('cashier'),(int)$r['id'],'approve',[],'test'));
    }
    roleDenied(fn()=>$a->governance->propose($f->actor('cashier'),['action'=>'day.close','target_id'=>1,'target_version'=>1,'payload'=>['confirm'=>true],'reason'=>'Forbidden closing request']));
});

roleTest('A sole owner can approve and execute a fresh routine correction with an explicit audit flag',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->reports->open($owner,['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic correction meal','category'=>'Tests','price'=>10000]);
    $order=$a->pos->create($owner,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $payload=['items'=>[['menu_item_id'=>$menu,'quantity'=>2]]];
    $p=$a->governance->propose($owner,['action'=>'order.edit','target_id'=>$order['id'],'target_version'=>1,'payload'=>$payload,'reason'=>'Correct a quantity entered by mistake']);
    roleDenied(fn()=>$a->governance->decide($owner,(int)$p['id'],'approve',[],'test'),'SELF_APPROVAL');
    $a->db->update('staff',$f->users['owner2'],['status'=>'inactive']);
    $expired=[...$owner,'factor_at'=>gmdate('Y-m-d H:i:s',$f->clock->timestamp()-301)];
    roleDenied(fn()=>$a->governance->decide($expired,(int)$p['id'],'approve',[],'test'),'REAUTH_REQUIRED');
    $a->governance->decide($owner,(int)$p['id'],'approve',[],'test');
    $decision=$a->db->one("SELECT payload FROM audit_events WHERE action='approval.approve' AND target=?",['approval:'.$p['id']]);
    roleSame(json_decode($decision['payload'],true)['single_owner_correction'],true);
    $a->pos->edit($owner,['id'=>$order['id'],'version'=>1,'approval_id'=>$p['id'],...$payload]);
    roleSame((int)$a->db->record('customer_orders',$order['id'])['total_amount'],20000);
    roleSame($a->db->record('approval_requests',$p['id'])['status'],'consumed');
    $exception=roleApproval($f,'owner1','discount.identity','Identity still requires another reviewer');
    roleDenied(fn()=>$a->governance->decide($owner,$exception,'approve',['identity_review_confirmed'=>true],'test'),'SELF_APPROVAL');
    roleTrue($a->audit->verify()['events']>0);
});

roleTest('Employee profiles are self scoped and staff contacts require owner access',function(){
    $f=new Fixture();$a=$f->app;
    foreach(['cashier','lead','kitchen']as $who){
        $own=$a->onboarding->profile($f->actor($who));roleSame($own['user']['id'],$f->users[$who]);
        roleTrue(!isset($own['user']['password_hash']));
        roleDenied(fn()=>$a->onboarding->profile($f->actor($who),$f->users['owner1']));
        roleDenied(fn()=>$a->onboarding->staff($f->actor($who)));
        roleDenied(fn()=>$a->terminals->list($f->actor($who)));
        roleDenied(fn()=>$a->defense->preview($f->actor($who)));
        roleDenied(fn()=>$a->catalog->importPreview($f->actor($who)));
    }
    roleSame($a->onboarding->profile($f->actor('owner1'),$f->users['cashier'])['user']['id'],$f->users['cashier']);
});

roleTest('Dashboard and report choices separate sales, kitchen, and inventory scopes',function(){
    $f=new Fixture();$a=$f->app;roleStaff($f,'inventory');roleStaff($f,'inventory_viewer');
    foreach(['cashier','kitchen','inventory','inventory_viewer']as $who){
        $d=$a->reports->dashboard($f->actor($who));roleTrue(!array_key_exists('sales_today',$d));roleTrue(!array_key_exists('pending_registrations',$d));
        roleDenied(fn()=>$a->reports->days($f->actor($who)));
        roleDenied(fn()=>$a->reports->report($f->actor($who),['type'=>'activity']));
    }
    foreach(['cashier','kitchen']as $who)roleDenied(fn()=>$a->reports->options($f->actor($who)));
    foreach(['inventory','inventory_viewer']as $who)roleSame($a->reports->options($f->actor($who))['types'],['inventory']);
    roleTrue(in_array('sales',$a->reports->options($f->actor('lead'))['types'],true));
    roleTrue(array_key_exists('sales_today',$a->reports->dashboard($f->actor('lead'))));
});

roleTest('Inventory viewers read purchasing but cannot mutate stock or receive deliveries',function(){
    $f=new Fixture();$a=$f->app;roleStaff($f,'inventory');$viewer=roleStaff($f,'inventory_viewer');
    roleSame($a->inventory->list($viewer)['items'],[]);roleSame($a->purchasing->list($viewer)['orders'],[]);
    roleDenied(fn()=>$a->inventory->create($viewer,['name'=>'Denied item','unit'=>'piece']));
    roleDenied(fn()=>$a->purchasing->receive($viewer,[]));roleDenied(fn()=>$a->purchasing->save($viewer,[]));
    foreach(['cashier','kitchen']as $who){roleDenied(fn()=>$a->inventory->list($f->actor($who)));roleDenied(fn()=>$a->purchasing->list($f->actor($who)));}
});

roleTest('Role changes, suspension, and incomplete verification revoke previously valid readers',function(){
    $f=new Fixture();$a=$f->app;$stale=$f->actor('lead');
    $a->db->update('staff',$stale['id'],['role_id'=>4,'access_version'=>(int)$stale['access_version']+1]);
    roleDenied(fn()=>$a->catalog->menu($stale),'ACCESS_REVOKED');
    $fresh=$f->actor('lead');roleSame($fresh['role'],'kitchen');roleDenied(fn()=>$a->catalog->menu($fresh));
    roleSame($a->tableService->kitchen($fresh)['items'],[]);
    $a->db->update('staff',$fresh['id'],['status'=>'inactive']);roleDenied(fn()=>$a->tableService->kitchen($fresh),'ACCESS_REVOKED');
    $cashier=$f->actor('cashier');$a->db->update('staff',$cashier['id'],['email_verified_at'=>null]);roleDenied(fn()=>$a->pos->history($cashier),'ACCESS_REVOKED');
});

roleTest('Terminal allowlist admits operational tablet screens and excludes owner management',function(){
    foreach(['GET /api/service/tables','GET /api/service/kitchen','POST /api/service/kitchen/status','POST /api/orders/service','GET /api/payment-qr']as $route)
        roleTrue(in_array($route,TerminalAccess::ROUTES,true),'Terminal cannot use '.$route);
    foreach(['GET /api/staff/access','POST /api/staff/access','POST /api/payment-qr','GET /api/security','POST /api/approvals/decide','GET /api/terminals']as $route)
        roleTrue(!in_array($route,TerminalAccess::ROUTES,true),'Terminal allowlist exposes '.$route);
});

$passed=count(array_filter($results,static fn($r)=>$r['pass']));
file_put_contents(__DIR__.'/roles-v070-results.json',json_encode(['suite'=>'EC-IPOMS role and payload boundaries v0.7.0','driver'=>'SQLite fixtures','passed'=>$passed,'total'=>count($results),'checks'=>$results,'scope'=>'Service entrypoints, response minimization, real synthetic sales and kitchen transitions; the separate HTTP suite covers sessions, CSRF and routing.'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo "$passed/".count($results)." passed\n";
exit($passed===count($results)?0:1);
