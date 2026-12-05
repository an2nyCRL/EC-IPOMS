<?php
declare(strict_types=1);
/** Actual application/CLI and role services with isolated SQLite, never a live classroom. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Decimal,Migrator,Problem};
use Eclissi\Http\Kernel;
use Eclissi\Security\Gate;
use Eclissi\Tools\{ClassroomAccounts,ClassroomInventory,Installer};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

const TA_EXISTING_PASSWORD='A reliable test passphrase 456!';
const TA_CONTEXT='teacher-account-test-browser';
const TA_EXPECTED=[
    'teacherowner'=>['role'=>'owner','password'=>'OwnerDemo26!'],
    'teacherlead'=>['role'=>'lead','password'=>'LeadDemo26!'],
    'teachercashier'=>['role'=>'cashier','password'=>'CashDemo26!'],
    'teacherkitchen'=>['role'=>'kitchen','password'=>'KitchenDemo26!'],
    'teacherstock'=>['role'=>'inventory','password'=>'StockDemo26!'],
    'teacherviewer'=>['role'=>'inventory_viewer','password'=>'ViewDemo26!'],
];
$checks=[];
$sourceFiles=['app/Tools/ClassroomAccounts.php','app/Security/ClassroomAccess.php','app/Security/Gate.php','app/Security/Identity.php','app/Security/OwnerAccess.php','bin/console.php','database/teacher_accounts.json','tests/teacher-accounts-v0711.php','tests/Fixtures.php','tests/SqlitePdoDriver.php','composer.json'];
$sourceBefore=array_combine($sourceFiles,array_map(static fn($path)=>hash_file('sha256',dirname(__DIR__).'/'.$path),$sourceFiles));

function taTest(string $name,callable $run):void {
    global $checks;
    try{$run();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $error){$checks[]=['name'=>$name,'pass'=>false,'error'=>$error->getMessage(),'at'=>basename($error->getFile()).':'.$error->getLine()];echo "FAIL $name: {$error->getMessage()}\n";}
}
function taSame(mixed $actual,mixed $expected,string $message='Values differ'):void {
    if($actual!==$expected)throw new RuntimeException($message.'; expected '.json_encode($expected).' got '.json_encode($actual));
}
function taAssert(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);}
function taDeny(callable $run,string|array $type):void {
    try{$run();}catch(Problem $error){
        taAssert(in_array($error->type,(array)$type,true),'Expected rejection '.json_encode($type).'; got '.$error->type);
        taAssert($error->status>=400&&$error->status<500,'Expected a controlled refusal');return;
    }
    throw new RuntimeException('Expected rejection '.json_encode($type));
}
function taFixture(bool $fresh=false,string $path=':memory:',array $overrides=[]):Fixture {
    $f=new Fixture($fresh?':memory:':$path);
    $f->clock->time=(new DateTimeImmutable('2026-12-05 10:00:00',new DateTimeZone('Asia/Manila')))->getTimestamp();
    $config=new Config([...$f->app->config->all(),'APP_ENV'=>'development','BILLING_MODE'=>'demo','BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test',...$overrides]);
    if($fresh){$db=new Database(new SqlitePdoDriver($path));Migrator::migrate($db,$config);$f->users=[];}
    else {$db=$f->app->db;$db->update('system_state',1,['bootstrap_complete'=>1]);}
    $f->app=new Application($config,$db,$f->clock,new TestFactors());
    return $f;
}
function taReconfigure(Fixture $f,array $values):void {
    $f->app=new Application(new Config([...$f->app->config->all(),...$values]),$f->app->db,$f->clock,new TestFactors());
}
function taCount(Fixture $f,string $table):int {
    $f->app->db->identifier($table);return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];
}
function taSnapshot(Fixture $f):array {
    $out=[];
    foreach($f->app->db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $row){
        $table=$row['name'];$f->app->db->identifier($table);$out[$table]=$f->app->db->rows('SELECT * FROM `'.$table.'` ORDER BY rowid');
    }
    return $out;
}
function taStockSnapshot(Fixture $f):array {
    return array_filter(taSnapshot($f),static fn($table)=>str_starts_with($table,'inventory_')||in_array($table,['purchases','suppliers','supplier_details','customer_orders','payments','table_visits','dining_sessions'],true),ARRAY_FILTER_USE_KEY);
}
function taPrepare(Fixture $f):array {return ClassroomAccounts::prepare($f->app,['confirm-demo'=>'1']);}
function taDisable(Fixture $f):array {return ClassroomAccounts::disable($f->app,['confirm-demo'=>'1']);}
function taUser(Fixture $f,string $name):array {
    $row=$f->app->db->one('SELECT id FROM staff WHERE username=?',[$name]);taAssert($row!==null,'Missing account '.$name);
    return [...$f->app->gate->user((int)$row['id']),'factor_at'=>$f->clock->now()];
}
function taManifest(Fixture $f):?array {
    $row=$f->app->db->one('SELECT summary_json FROM catalog_setup_runs WHERE source_key=?',[ClassroomAccounts::SOURCE_KEY]);
    return $row?json_decode($row['summary_json'],true,128,JSON_THROW_ON_ERROR):null;
}
function taDispatch(Fixture $f,string $method,string $path,array $data=[],?string $token=null,array $query=[]):mixed {
    $_SESSION=['csrf'=>'synthetic-csrf'];if($token!==null)$_SESSION['login_token']=$token;$_COOKIE=[];$_GET=$query;
    $kernel=new Kernel($f->app);
    foreach(['input'=>$data,'context'=>TA_CONTEXT,'ip'=>'teacher-account-test-ip']as $property=>$value)(new ReflectionProperty($kernel,$property))->setValue($kernel,$value);
    return (new ReflectionMethod($kernel,'dispatch'))->invoke($kernel,$method,$path);
}
function taLogin(Fixture $f,string $name,string $password=''):array {
    $password=$password!==''?$password:(TA_EXPECTED[$name]['password']??TA_EXISTING_PASSWORD);
    return taDispatch($f,'POST','/api/auth/login',['username'=>$name,'password'=>$password]);
}
function taCurrent(Fixture $f,array $login):array {
    return $f->app->identity->current($login['session_token'],TA_CONTEXT);
}
function taSavedBilling(Fixture $f,string $mode):void {
    $profile=$f->app->billing->profile();$profile['mode']=$mode;
    $values=['payload'=>Crypto::canonical($profile),'updated_by'=>$f->users['owner1']??1,'updated_at'=>$f->clock->now()];
    if($f->app->db->one('SELECT id FROM billing_settings WHERE id=1'))$f->app->db->update('billing_settings',1,$values);
    else $f->app->db->insert('billing_settings',['id'=>1,'record_version'=>1,...$values]);
}
function taNoFinancialKeys(mixed $value):void {
    if(!is_array($value))return;
    foreach($value as $key=>$child){
        taAssert(!in_array($key,['total_amount','subtotal','unit_price','line_total','paid_total','sales_today','amount_paid','settled_amount','change_amount','tax_json','billing_profile'],true),'Kitchen exposed financial key '.$key);
        taNoFinancialKeys($child);
    }
}
function taRegularSale(Fixture $f,string $cashierToken):array {
    $f->app->reports->open($f->actor('owner1'),['opening_float'=>'500.00']);
    $item=$f->app->db->insert('menu_items',['name'=>'Synthetic teacher meal','category'=>'Food','price'=>12500,'is_unli'=>0,'stock_tracked'=>0]);
    $table=$f->app->db->insert('dining_tables',['table_number'=>1]);
    $order=taDispatch($f,'POST','/api/orders',['items'=>[['menu_item_id'=>$item,'quantity'=>1]],'table_id'=>$table,'submission_key'=>Crypto::token()],$cashierToken);
    $record=$f->app->db->record('customer_orders',(int)$order['id']);
    $paid=taDispatch($f,'POST','/api/payments',['target'=>'order','id'=>$record['id'],'version'=>$record['record_version'],'method'=>'cash','amount'=>'150.00','submission_key'=>Crypto::token()],$cashierToken);
    return ['order'=>$record,'paid'=>$paid,'table'=>$table];
}
function taCommand(array $command):array {
    $process=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot run isolated PHP command');
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($process),$out,$err];
}
function taEnv(Fixture $f,string $path,string $database):void {
    $text='';foreach([...$f->app->config->all(),'DB_DSN'=>'sqlite:'.$database,'DB_USER'=>'','DB_PASSWORD'=>'']as $key=>$value)$text.=$key.'='.$value."\n";
    file_put_contents($path,$text);chmod($path,0600);
}
function taRemove(string $path):void {
    if(is_dir($path)&&!is_link($path)){foreach(scandir($path)as $entry)if($entry!=='.'&&$entry!=='..')taRemove($path.'/'.$entry);rmdir($path);}
    elseif(file_exists($path)||is_link($path))unlink($path);
}
function taEmailToken(Fixture $f):string {
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    $latest=null;
    foreach($f->app->db->rows("SELECT ciphertext FROM email_outbox WHERE purpose='account_link' AND ciphertext IS NOT NULL")as $row){
        $payload=json_decode(sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys),true,64,JSON_THROW_ON_ERROR);
        if($latest===null||(int)$payload['details']['link_id']>(int)$latest['details']['link_id'])$latest=$payload;
    }
    taAssert($latest!==null,'No encrypted account link found');
    parse_str((string)parse_url($latest['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}

taTest('Exactly six dedicated role accounts use the documented valid passwords and preserve all existing records',function(){
    $f=taFixture();ClassroomInventory::prepare($f->app);$before=taSnapshot($f);$result=taPrepare($f);
    taSame($result['status'],'created');taSame($result['applied'],true);taSame(count($result['accounts']),6);taSame(taCount($f,'staff'),count($before['staff'])+6);
    $rows=array_column($result['accounts'],null,'username');$names=array_keys($rows);$expectedNames=array_keys(TA_EXPECTED);sort($names);sort($expectedNames);taSame($names,$expectedNames);
    foreach(TA_EXPECTED as $name=>$expected){
        $account=$rows[$name];$user=taUser($f,$name);taSame($user['role'],$expected['role']);taSame($account['role'],$expected['role']);
        taSame($account['password'],$expected['password']);taSame($account['password_status'],'original');taAssert(Crypto::validNewPassword($expected['password']),'Invalid published password length');
        taAssert($f->app->crypto->passwordMatches($expected['password'],$user['password_hash']),'Published password does not match stored verifier');
        taSame($user['status'],'active');taSame((int)$user['is_owner'],$expected['role']==='owner'?1:0);taAssert($user['email_verified_at']!==null&&$user['security_ready_at']!==null,'Synthetic account is not ready for its fixture sign-in');
    }
    $after=taSnapshot($f);
    foreach($before as $table=>$rows){
        if(in_array($table,['staff','audit_events','catalog_setup_runs'],true))taSame(array_slice($after[$table],0,count($rows)),$rows,'Existing '.$table.' rows changed');
        elseif($table==='system_state'){
            $old=$rows[0];$new=$after[$table][0];taSame((int)$new['audit_sequence'],(int)$old['audit_sequence']+1);
            unset($old['audit_sequence'],$new['audit_sequence'],$old['audit_hash'],$new['audit_hash']);taSame($new,$old,'Setup changed non-audit system state');
        }
        else taSame($after[$table],$rows,'Unexpected setup mutation in '.$table);
    }
    foreach(['authentication_sessions','pos_credentials','staff_signups','account_links','email_outbox']as $table)taSame(count($after[$table]),count($before[$table]),'Setup created auth/mail state in '.$table);
    $manifest=taManifest($f);taAssert($manifest!==null,'No persistent fixture manifest');taSame(count($manifest['accounts']),6);
    $stored=json_encode([$manifest,$after['audit_events']]);foreach(TA_EXPECTED as $row)taAssert(!str_contains($stored,$row['password']),'A password was persisted in manifest/audit');
    $f->app->audit->verify();
});

taTest('Every published teacher credential signs in through actual POST login and returns its real role and capabilities',function(){
    $f=taFixture();taPrepare($f);
    foreach(TA_EXPECTED as $name=>$expected){
        $login=taLogin($f,$name);taSame($login['scope'],'normal');taSame($login['user']['username'],$name);taSame($login['user']['role'],$expected['role']);
        taSame($login['user']['capabilities'],Gate::capabilities($expected['role']));taSame(taCurrent($f,$login)['role'],$expected['role']);
        taAssert(!isset($login['user']['password_hash'])&&!isset($login['user']['password']),'Login response exposed a credential');
    }
    taDeny(fn()=>taLogin($f,'teacherviewer','WrongDemo26!'),'INVALID_LOGIN');
    taSame(taCount($f,'email_outbox'),0);taSame(taCount($f,'pos_credentials'),0);
});

taTest('Teacher owner and lead reach operational reports while only the owner reaches staff and owner administration',function(){
    $f=taFixture();taPrepare($f);
    foreach(['teacherowner','teacherlead']as $name){
        $login=taLogin($f,$name);$token=$login['session_token'];
        taAssert(isset(taDispatch($f,'GET','/api/orders',[],$token)['items']),'Order history unavailable');
        taSame(taDispatch($f,'GET','/api/reports/options',[],$token)['types'],['sales','transactions','inventory','session','activity']);
        $report=taDispatch($f,'POST','/api/reports',['type'=>'sales','from'=>$f->clock->date(),'to'=>$f->clock->date()],$token);taSame($report['generated_by']['id'],$login['user']['id']);
        if($name==='teacherowner'){
            taAssert(isset(taDispatch($f,'GET','/api/staff/access',[],$token)['users']),'Owner staff screen unavailable');
            taAssert(is_array(taDispatch($f,'GET','/api/owners',[],$token)),'Owner management unavailable');
        }else{
            taDeny(fn()=>taDispatch($f,'GET','/api/staff/access',[],$token),'FORBIDDEN');taDeny(fn()=>taDispatch($f,'GET','/api/owners',[],$token),'FORBIDDEN');
        }
    }
});

taTest('Teacher cashier creates and pays an actual table order with named attribution but cannot enter inventory or management reports',function(){
    $f=taFixture();taPrepare($f);$login=taLogin($f,'teachercashier');$token=$login['session_token'];$sale=taRegularSale($f,$token);
    taSame((int)$sale['order']['cashier_id'],$login['user']['id']);taSame($sale['paid']['change'],2500);
    $payment=$f->app->db->record('payments',(int)$sale['paid']['payment_id']);taSame((int)$payment['cashier_id'],$login['user']['id']);
    foreach(['/api/inventory','/api/staff/access','/api/reports/options']as $route)taDeny(fn()=>taDispatch($f,'GET',$route,[],$token),'FORBIDDEN');
    $f->app->audit->verify();
});

taTest('Teacher kitchen prepares actual paid work while financial fields and cashier actions remain unavailable',function(){
    $f=taFixture();taPrepare($f);$cashier=taLogin($f,'teachercashier');$sale=taRegularSale($f,$cashier['session_token']);
    $kitchen=taLogin($f,'teacherkitchen');$token=$kitchen['session_token'];$queue=taDispatch($f,'GET','/api/service/kitchen',[],$token);
    taSame(count($queue['items']),1);taNoFinancialKeys($queue);taNoFinancialKeys(taDispatch($f,'GET','/api/service/tables',[],$token));taNoFinancialKeys(taDispatch($f,'GET','/api/dashboard',[],$token));
    $ticket=$queue['items'][0];taDispatch($f,'POST','/api/service/kitchen/status',['id'=>$ticket['id'],'version'=>$ticket['record_version'],'status'=>'preparing'],$token);
    $saved=$f->app->db->record('kitchen_order_tickets',(int)$ticket['id']);taSame($saved['status'],'preparing');taSame((int)$saved['updated_by'],$kitchen['user']['id']);
    foreach(['/api/orders','/api/reports/options','/api/inventory']as $route)taDeny(fn()=>taDispatch($f,'GET',$route,[],$token),'FORBIDDEN');
    taDeny(fn()=>taDispatch($f,'POST','/api/payments',[],$token),'FORBIDDEN');
});

taTest('Teacher inventory staff can create edit receive and use stock with their identity but cannot sell or administer accounts',function(){
    $f=taFixture();taPrepare($f);$login=taLogin($f,'teacherstock');$token=$login['session_token'];
    $item=taDispatch($f,'POST','/api/inventory',['name'=>'Synthetic teacher paper cups','unit'=>'piece','expiry_mode'=>'none','reorder_level'=>'2','target_stock'=>'10'],$token);
    taDispatch($f,'POST','/api/inventory/edit',['id'=>$item['id'],'version'=>1,'name'=>'Synthetic teacher edited cups','expiry_mode'=>'none'],$token);
    taDispatch($f,'POST','/api/inventory/receive',['inventory_id'=>$item['id'],'quantity'=>'10','unit_cost'=>'2.50','purchase_date'=>$f->clock->date(),'no_expiry'=>true,'lot_code'=>'TEACHER-QA','submission_key'=>Crypto::token()],$token);
    $stock=$f->app->db->record('inventory_items',(int)$item['id']);taSame($stock['name'],'Synthetic teacher edited cups');taSame((int)$stock['current_stock'],100000);
    taDispatch($f,'POST','/api/inventory/use',['inventory_id'=>$item['id'],'version'=>$stock['record_version'],'quantity'=>'2','kind'=>'usage','reason'=>'Teacher role fixture','submission_key'=>Crypto::token()],$token);
    taSame((int)$f->app->db->record('inventory_items',(int)$item['id'])['current_stock'],80000);
    $event=$f->app->db->one("SELECT actor_id FROM audit_events WHERE target=? ORDER BY id DESC LIMIT 1",['inventory:'.$item['id']]);taSame((int)$event['actor_id'],$login['user']['id']);
    taSame(taDispatch($f,'GET','/api/reports/options',[],$token)['types'],['inventory']);
    foreach(['/api/orders','/api/staff/access']as $route)taDeny(fn()=>taDispatch($f,'GET',$route,[],$token),'FORBIDDEN');
    taDeny(fn()=>taDispatch($f,'POST','/api/reports',['type'=>'sales'],$token),'FORBIDDEN');
});

taTest('Teacher inventory viewer sees the same sample stock and inventory report but every mutation stays forbidden',function(){
    $f=taFixture();ClassroomInventory::prepare($f->app);taPrepare($f);$login=taLogin($f,'teacherviewer');$token=$login['session_token'];
    $read=taDispatch($f,'GET','/api/inventory',[],$token);taSame(array_column($read['items'],'id'),array_column($f->app->inventory->list($f->actor('owner1'))['items'],'id'));
    taAssert(is_array(taDispatch($f,'GET','/api/inventory/purchase-orders',[],$token)),'Purchases cannot be read');
    taSame(taDispatch($f,'GET','/api/reports/options',[],$token)['types'],['inventory']);
    $report=taDispatch($f,'POST','/api/reports',['type'=>'inventory'],$token);taSame($report['type'],'inventory');
    $before=taStockSnapshot($f);
    foreach(['/api/inventory','/api/inventory/edit','/api/inventory/receive','/api/inventory/use','/api/inventory/count','/api/suppliers','/api/inventory/purchase-orders/save','/api/inventory/purchase-orders/transition']as $route)taDeny(fn()=>taDispatch($f,'POST',$route,[],$token),'FORBIDDEN');
    taSame(taStockSnapshot($f),$before);taDeny(fn()=>taDispatch($f,'GET','/api/staff/access',[],$token),'FORBIDDEN');
});

taTest('Teacher setup requires explicit local confirmation and rejects unexpected arguments without writing',function(){
    $f=taFixture();$before=taSnapshot($f);
    foreach([[],['confirm-demo'=>'0']]as $options)taDeny(fn()=>ClassroomAccounts::prepare($f->app,$options),'TEACHER_CONFIRMATION');
    taDeny(fn()=>ClassroomAccounts::prepare($f->app,['confirm-demo'=>'1','username'=>'owner1']),'INPUT');
    taSame(taSnapshot($f),$before);taSame(ClassroomAccounts::SOURCE_KEY,'teacher-accounts-v0711-v1');
});

taTest('Production configuration and saved non-demo billing refuse all teacher-account creation without changes',function(){
    foreach([['APP_ENV'=>'production'],['APP_ENV'=>'test'],['BILLING_MODE'=>'live'],['BILLING_MODE'=>'']]as $values){
        $f=taFixture(false,':memory:',$values);$before=taSnapshot($f);taDeny(fn()=>taPrepare($f),'TEACHER_DEMO_ONLY');taSame(taSnapshot($f),$before);
    }
    $f=taFixture();taSavedBilling($f,'verified');$before=taSnapshot($f);taDeny(fn()=>taPrepare($f),'TEACHER_DEMO_ONLY');taSame(taSnapshot($f),$before);
});

taTest('A fresh ownerless installation and unusable existing owners cannot be replaced by a shared teacher owner',function(){
    $f=taFixture(true);$before=taSnapshot($f);taDeny(fn()=>taPrepare($f),'TEACHER_OWNER_REQUIRED');taSame(taSnapshot($f),$before);taSame($f->app->onboarding->options()['owner_setup_allowed'],true);
    foreach(['status','email_verified_at','security_ready_at','quarantine_until']as $field){
        $f=taFixture();$value=match($field){'status'=>'inactive','quarantine_until'=>'2099-01-01 00:00:00',default=>null};
        foreach(['owner1','owner2']as $name)$f->app->db->update('staff',$f->users[$name],[$field=>$value]);
        $before=taSnapshot($f);taDeny(fn()=>taPrepare($f),'TEACHER_OWNER_REQUIRED');taSame(taSnapshot($f),$before);
    }
});

taTest('Reserved username or email collisions refuse the complete roster and retain the existing identity',function(){
    foreach(['username','email']as $kind){
        $f=taFixture();$values=$kind==='username'?['username'=>'teacherkitchen']:['email'=>'teacherstock@example.test','email_key'=>'teacherstock@example.test'];
        $f->app->db->update('staff',$f->users['cashier'],$values);$before=taSnapshot($f);
        taDeny(fn()=>taPrepare($f),'TEACHER_ACCOUNT_COLLISION');taSame(taSnapshot($f),$before);taSame(taManifest($f),null);
    }
});

taTest('An outstanding personal registration reservation is not overwritten by demo-account setup',function(){
    $f=taFixture();$f->app->onboarding->register(['kind'=>'employee','full_name'=>'Existing applicant','username'=>'teacherstock','email'=>'applicant@example.test','requested_role'=>'inventory'],'applicant-browser','applicant-ip');
    $before=taSnapshot($f);taDeny(fn()=>taPrepare($f),'TEACHER_ACCOUNT_COLLISION');taSame(taSnapshot($f),$before);
});

taTest('A failure during roster creation rolls back every new identity and audit entry before a clean retry',function(){
    $f=taFixture();$f->app->db->run("CREATE TRIGGER teacher_roster_failure BEFORE INSERT ON staff WHEN NEW.username='teacherkitchen' BEGIN SELECT RAISE(ABORT,'synthetic teacher setup fault'); END");$before=taSnapshot($f);
    try{taPrepare($f);throw new RuntimeException('Injected failure did not occur');}catch(PDOException $error){taAssert(str_contains($error->getMessage(),'synthetic teacher setup fault'),'Unexpected database failure');}
    taSame(taSnapshot($f),$before);taSame(taManifest($f),null);$f->app->db->run('DROP TRIGGER teacher_roster_failure');taSame(taPrepare($f)['status'],'created');$f->app->audit->verify();
});

taTest('Repeated preparation preserves changed passwords profiles roles and deactivations and does not republish obsolete passwords',function(){
    $f=taFixture();taPrepare($f);$login=taLogin($f,'teacherstock');$actor=taCurrent($f,$login);
    $f->app->onboarding->changePassword($actor,['current_password'=>'StockDemo26!','password'=>'ChangedStock26!','confirmation'=>'ChangedStock26!'],'teacher-change-ip');
    $viewer=taUser($f,'teacherviewer');$f->app->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$viewer['id'],'version'=>$viewer['record_version'],'decision'=>'deactivate']);
    $lead=taUser($f,'teacherlead');$f->app->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$lead['id'],'version'=>$lead['record_version'],'decision'=>'role','role'=>'cashier']);
    $f->app->db->update('staff',(int)$actor['id'],['full_name'=>'Teacher edited this profile']);
    $before=taSnapshot($f);$result=taPrepare($f);taSame($result['applied'],false);taSame($result['replayed'],true);taSame(taSnapshot($f),$before);
    $rows=array_column($result['accounts'],null,'username');taSame($rows['teacherstock']['password_status'],'changed');taSame($rows['teacherviewer']['status'],'inactive');taSame($rows['teacherlead']['role'],'cashier');
    foreach($rows as $row)taAssert(!isset($row['password'])||$row['password']===null,'Replay disclosed an original password as current');
    taDeny(fn()=>taLogin($f,'teacherstock'),'INVALID_LOGIN');taSame(taLogin($f,'teacherstock','ChangedStock26!')['user']['full_name'],'Teacher edited this profile');
});

taTest('Changing environment or effective billing blocks teacher password login active sessions and direct role gates',function(){
    foreach(['production','configured-billing','saved-billing']as $change){
        $f=taFixture();taPrepare($f);$login=taLogin($f,'teacherlead');$actor=taCurrent($f,$login);
        if($change==='production')taReconfigure($f,['APP_ENV'=>'production']);
        elseif($change==='configured-billing')taReconfigure($f,['BILLING_MODE'=>'live']);
        else taSavedBilling($f,'verified');
        taDeny(fn()=>taLogin($f,'teacherlead'),'TEACHER_DEMO_DISABLED');
        taDeny(fn()=>taCurrent($f,$login),'TEACHER_DEMO_DISABLED');
        taDeny(fn()=>$f->app->gate->check($actor,['lead']),'TEACHER_DEMO_DISABLED');
        $ordinary=taLogin($f,'owner1');taSame($ordinary['user']['username'],'owner1');
    }
});

taTest('Persisted teacher identity restrictions survive changes to username email password and assigned role',function(){
    $f=taFixture();taPrepare($f);$user=taUser($f,'teacherlead');
    $f->app->db->update('staff',(int)$user['id'],['username'=>'renamed_evaluator','email'=>'renamed@example.test','email_key'=>'renamed@example.test','password_hash'=>$f->app->crypto->password('ChangedRole26!'),'role_id'=>5]);
    $login=taLogin($f,'renamed_evaluator','ChangedRole26!');taSame($login['user']['role'],'inventory');$before=taSnapshot($f);$replay=taPrepare($f);taSame(taSnapshot($f),$before);
    taAssert(in_array('renamed_evaluator',array_column($replay['accounts'],'username'),true),'Replay lost persisted identity');
    taReconfigure($f,['APP_ENV'=>'production']);taDeny(fn()=>taLogin($f,'renamed_evaluator','ChangedRole26!'),'TEACHER_DEMO_DISABLED');taDeny(fn()=>taCurrent($f,$login),'TEACHER_DEMO_DISABLED');
});

taTest('Malformed or redirected teacher manifests fail closed without changing any existing identity or history',function(){
    foreach(['malformed-json','redirected-staff-id','altered-audit-event']as $damage){
        $f=taFixture();taPrepare($f);$login=taLogin($f,'teacherlead');$actor=taCurrent($f,$login);$manifest=taManifest($f);
        $row=$f->app->db->one('SELECT id FROM catalog_setup_runs WHERE source_key=?',[ClassroomAccounts::SOURCE_KEY]);
        if($damage==='malformed-json')$f->app->db->update('catalog_setup_runs',(int)$row['id'],['summary_json'=>'{broken']);
        elseif($damage==='redirected-staff-id'){
            $manifest['accounts'][0]['staff_id']=$f->users['owner1'];
            $f->app->db->update('catalog_setup_runs',(int)$row['id'],['summary_json'=>Crypto::canonical($manifest)]);
        }else{
            $event=$f->app->db->one('SELECT * FROM audit_events WHERE action=?',['classroom.teacher_accounts_prepared']);
            $payload=json_decode($event['payload'],true,64,JSON_THROW_ON_ERROR);$payload['accounts'][0]['staff_id']=$f->users['owner1'];
            $f->app->db->update('audit_events',(int)$event['id'],['payload'=>Crypto::canonical($payload)]);
        }
        $before=taSnapshot($f);
        taDeny(fn()=>taPrepare($f),'TEACHER_ACCOUNT_STATE');taDeny(fn()=>taDisable($f),'TEACHER_ACCOUNT_STATE');
        taDeny(fn()=>taCurrent($f,$login),'TEACHER_ACCOUNT_STATE');
        taDeny(fn()=>$f->app->gate->check($actor,['lead']),'TEACHER_ACCOUNT_STATE');
        taSame(taSnapshot($f),$before,'A corrupt roster changed existing records');
    }
});

taTest('A teacher owner blocked by the environment cannot make the last usable ordinary owner removable',function(){
    foreach(['production','saved-billing']as $change){
        $f=taFixture();taPrepare($f);$f->app->db->update('staff',$f->users['owner2'],['status'=>'inactive']);
        taSame($f->app->ownerAccess->list($f->actor('owner1'))['active_owner_count'],2);
        if($change==='production')taReconfigure($f,['APP_ENV'=>'production']);else taSavedBilling($f,'verified');
        $list=$f->app->ownerAccess->list($f->actor('owner1'));taSame($list['active_owner_count'],1);
        $items=array_column($list['items'],null,'username');taSame($items['teacherowner']['usable'],false);taSame($items['owner1']['can_deactivate'],false);taSame($items['owner1']['can_demote'],false);
        $before=taSnapshot($f);$owner=$f->app->db->record('staff',$f->users['owner1']);
        foreach(['deactivate','demote']as $operation){
            $data=['id'=>$owner['id'],'version'=>$owner['record_version'],'operation'=>$operation,'reason'=>'Synthetic last-owner protection check'];
            if($operation==='demote')$data['role']='lead';
            taDeny(fn()=>$f->app->ownerAccess->access($f->actor('owner1'),$data),'LAST_OWNER');
        }
        taSame(taSnapshot($f),$before);
    }
});

taTest('Pending owner invitations cannot promote a teacher recipient or use a teacher inviter after demo mode ends',function(){
    foreach(['inviter','recipient']as $identity){
        $f=taFixture();taPrepare($f);
        $email=$identity==='inviter'?'new_owner_test@example.test':'teacherlead@example.test';
        $inviter=$identity==='inviter'?taUser($f,'teacherowner'):$f->actor('owner1');
        $invitation=$f->app->ownerAccess->invite($inviter,['email'=>$email,'reason'=>'Synthetic owner invitation boundary check'],'teacher-invite-ip');
        $token=taEmailToken($f);taSame($f->app->onboarding->linkInfo(['token'=>$token],'teacher-info-ip')['purpose'],'owner_invite');
        $f->clock->advance(61);taSavedBilling($f,'verified');$before=taSnapshot($f);
        $listing=$f->app->ownerAccess->list($f->actor('owner1'));taSame($listing['invitations'][0]['status'],'invalidated');
        taDeny(fn()=>$f->app->onboarding->linkInfo(['token'=>$token],'teacher-info-ip'),'INVALID_LINK');
        $data=$identity==='recipient'?['token'=>$token,'current_password'=>'LeadDemo26!']
            :['token'=>$token,'full_name'=>'Synthetic invited owner','username'=>'new_owner_test','password'=>'InvitedOwner26!','confirmation'=>'InvitedOwner26!'];
        taDeny(fn()=>$f->app->onboarding->complete($data,'teacher-link-browser','teacher-complete-ip'),'INVALID_LINK');
        if($identity==='recipient')taDeny(fn()=>$f->app->ownerAccess->invite($f->actor('owner1'),['email'=>$email,'reason'=>'Synthetic blocked recipient request'],'teacher-reinvite-ip'),'OWNER_RECIPIENT');
        $after=taSnapshot($f);unset($before['rate_limits'],$after['rate_limits']);taSame($after,$before,'Rejected invitation changed accounts, links, email or history');
        taSame($f->app->db->record('owner_invitations',(int)$invitation['invitation']['id'])['status'],'pending');
    }
});

taTest('Teacher PIN setup uses the normal password flow and existing POS sessions and new unlocks stop outside demo mode',function(){
    $f=taFixture();taPrepare($f);taSame(taCount($f,'pos_credentials'),0);
    $login=taLogin($f,'teachercashier');$actor=taCurrent($f,$login);
    $f->app->terminals->setPin($actor,['current_password'=>'CashDemo26!','pin'=>'693827','confirmation'=>'693827'],'teacher-pin-ip');
    $owner=taCurrent($f,taLogin($f,'owner1'));
    $terminal=$f->app->terminals->enroll($owner,['label'=>'Synthetic teacher counter','confirm'=>true]);
    $device=$terminal['terminal_token'];$pos=$f->app->terminals->unlock($device,['staff_id'=>$actor['id'],'pin'=>'693827'],'teacher-pos-browser','teacher-pos-ip');
    taSame($f->app->identity->current($pos['session_token'],'teacher-pos-browser',false,['pos'],$device)['role'],'cashier');
    taSavedBilling($f,'verified');
    taDeny(fn()=>$f->app->identity->current($pos['session_token'],'teacher-pos-browser',false,['pos'],$device),'TEACHER_DEMO_DISABLED');
    taDeny(fn()=>$f->app->terminals->unlock($device,['staff_id'=>$actor['id'],'pin'=>'693827'],'teacher-pos-browser','teacher-pos-ip'),'TEACHER_DEMO_DISABLED');
});

taTest('Disabling deactivates and revokes only the six tracked accounts while preserving ordinary users credentials and business history',function(){
    $f=taFixture();ClassroomInventory::prepare($f->app);taPrepare($f);$owner=taLogin($f,'teacherowner');$cashier=taLogin($f,'teachercashier');$actor=taCurrent($f,$cashier);
    $f->app->terminals->setPin($actor,['current_password'=>'CashDemo26!','pin'=>'693827','confirmation'=>'693827'],'disable-pin-ip');
    $before=taSnapshot($f);$business=taStockSnapshot($f);$result=taDisable($f);taSame($result['status'],'disabled');taSame($result['applied'],true);
    foreach($before['staff']as $row){
        $after=$f->app->db->record('staff',(int)$row['id']);
        if(isset(TA_EXPECTED[$row['username']])){
            taSame($after['status'],'inactive');taSame($after['password_hash'],$row['password_hash']);taSame($after['full_name'],$row['full_name']);taAssert((int)$after['access_version']>(int)$row['access_version'],'Access version did not advance');
        }else taSame($after,$row,'Ordinary user was changed');
    }
    taSame(taStockSnapshot($f),$business);taSame(taCount($f,'email_outbox'),count($before['email_outbox']),'Disable sent unexpected mail');
    taDeny(fn()=>taCurrent($f,$owner),'LOGIN_REQUIRED');taDeny(fn()=>taCurrent($f,$cashier),'LOGIN_REQUIRED');taDeny(fn()=>taLogin($f,'teacherowner'),'INVALID_LOGIN');
    taSame((int)$f->app->db->record('pos_credentials',(int)$actor['id'])['enabled'],0);taSame(taLogin($f,'owner1')['user']['username'],'owner1');$f->app->audit->verify();
});

taTest('Repeated disable and prepare preserve inactive teacher accounts without additional writes or automatic reactivation',function(){
    $f=taFixture();taPrepare($f);taDisable($f);$before=taSnapshot($f);
    $again=taDisable($f);taSame($again['applied'],false);taSame($again['replayed'],true);taSame(taSnapshot($f),$before);
    $prepare=taPrepare($f);taSame($prepare['status'],'disabled');taSame(taSnapshot($f),$before);
    foreach($prepare['accounts']as $account)taSame($account['status'],'inactive');
});

taTest('Disabling shared teacher accounts cannot remove the only remaining usable owner',function(){
    $f=taFixture();taPrepare($f);
    foreach(['owner1','owner2']as $name)$f->app->db->update('staff',$f->users[$name],['status'=>'inactive']);
    $before=taSnapshot($f);taDeny(fn()=>taDisable($f),'TEACHER_OWNER_REQUIRED');taSame(taSnapshot($f),$before);
    taSame(taLogin($f,'teacherowner')['user']['role'],'owner');
});

taTest('Normal owner sign-in and public reads do not implicitly create any teacher accounts',function(){
    $f=taFixture();$count=taCount($f,'staff');taDispatch($f,'GET','/api/auth/options');taDispatch($f,'GET','/api/state');$owner=taLogin($f,'owner1');
    taSame(taCount($f,'staff'),$count);taSame(taManifest($f),null);
    taDeny(fn()=>taDispatch($f,'POST','/api/teacher/accounts',[],$owner['session_token']),'NOT_FOUND');taSame(taCount($f,'staff'),$count);
});

taTest('Genuine first-owner creation and ordinary employee verification still work independently of the demo roster',function(){
    $f=taFixture(true);
    $f->app->onboarding->register(['kind'=>'owner','full_name'=>'Genuine test owner','username'=>'firstowner','email'=>'firstowner@example.test'],'first-browser','first-ip');
    $f->app->onboarding->complete(['token'=>taEmailToken($f),'password'=>'FirstOwner26!','confirmation'=>'FirstOwner26!'],'first-browser','first-ip');
    taSame(taCount($f,'staff'),1);$f->users['owner1']=(int)$f->app->db->one('SELECT id FROM staff')['id'];$original=$f->app->db->record('staff',$f->users['owner1']);
    taPrepare($f);taSame(taCount($f,'staff'),7);taSame($f->app->db->record('staff',$f->users['owner1']),$original);taSame((int)$f->app->db->record('system_state',1)['bootstrap_complete'],1);
    taSame(taLogin($f,'firstowner','FirstOwner26!')['user']['role'],'owner');
    $f->app->onboarding->register(['kind'=>'employee','full_name'=>'Personal evaluator','username'=>'personal_evaluator','email'=>'personal@example.test','requested_role'=>'inventory_viewer'],'personal-browser','personal-ip');
    $done=$f->app->onboarding->complete(['token'=>taEmailToken($f),'password'=>'PersonalTest26!','confirmation'=>'PersonalTest26!'],'personal-browser','personal-ip');taSame($done['awaiting_approval'],true);
    taDeny(fn()=>taLogin($f,'personal_evaluator','PersonalTest26!'),'ACCOUNT_PENDING');
    $pending=$f->app->db->one('SELECT * FROM staff WHERE username=?',['personal_evaluator']);
    $f->app->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$pending['id'],'version'=>$pending['record_version'],'decision'=>'approve','role'=>'inventory_viewer']);
    taSame(taLogin($f,'personal_evaluator','PersonalTest26!')['user']['role'],'inventory_viewer');
});

taTest('The existing enabled legacy demoowner remains usable and its generated credential file is never replaced',function(){
    $temporary=sys_get_temp_dir().'/ecipoms-teacher-legacy-'.bin2hex(random_bytes(7));mkdir($temporary,0700);mkdir($temporary.'/storage',0700);mkdir($temporary.'/storage/private',0700);
    try{
        $f=taFixture(true,':memory:',['DEMO_OWNER_SHOWCASE'=>'1']);Installer::demo($f->app,$temporary);Installer::demoOwner($f->app,$temporary);
        $ownerFile=file_get_contents($temporary.'/storage/private/demo-owner-access.json');$employeeFile=file_get_contents($temporary.'/storage/private/demo-access.json');$access=json_decode($ownerFile,true,64,JSON_THROW_ON_ERROR);
        $owner=$f->app->db->one("SELECT * FROM staff WHERE username='demoowner'");taPrepare($f);taSame(taCount($f,'staff'),9);
        taSame($f->app->db->record('staff',(int)$owner['id']),$owner);taSame(file_get_contents($temporary.'/storage/private/demo-owner-access.json'),$ownerFile);taSame(file_get_contents($temporary.'/storage/private/demo-access.json'),$employeeFile);
        $login=taLogin($f,'demoowner',$access['password']);taSame($login['user']['role'],'owner');$actor=taCurrent($f,$login);
        taSame((int)$f->app->db->record('system_state',1)['bootstrap_complete'],0,'Teacher preparation completed real owner setup');
        $staff=$f->app->db->rows('SELECT * FROM staff ORDER BY id');
        taDeny(fn()=>$f->app->ownerAccess->invite($actor,['email'=>'future-owner@example.test','reason'=>'Synthetic legacy owner invitation'],'legacy-teacher-ip'),'OWNER_SETUP_REQUIRED');
        taDeny(fn()=>$f->app->ownerAccess->access($actor,['id'=>$owner['id'],'version'=>$owner['record_version'],'operation'=>'deactivate','reason'=>'Synthetic legacy removal']),'OWNER_SETUP_REQUIRED');
        taSame($f->app->db->rows('SELECT * FROM staff ORDER BY id'),$staff);taSame(taCount($f,'owner_invitations'),0);taSame(taCount($f,'owner_access_history'),0);
    }finally{taRemove($temporary);}
});

taTest('The actual console creates and disables the roster without a username argument and refuses an ownerless database',function(){
    $root=dirname(__DIR__);$temporary=sys_get_temp_dir().'/ecipoms-teacher-cli-'.bin2hex(random_bytes(7));mkdir($temporary,0700);
    try{
        $database=$temporary.'/existing.sqlite';$f=taFixture(false,$database);$config=$temporary.'/existing.env';taEnv($f,$config,$database);
        $command=[PHP_BINARY,$root.'/bin/console.php','prepare-teacher-accounts','--config='.$config,'--confirm-demo=1'];
        [$code,$out,$err]=taCommand($command);taSame($code,0,$out.$err);$result=json_decode($out,true,128,JSON_THROW_ON_ERROR);taSame($result['status'],'created');taSame(count($result['accounts']),6);taSame(taCount($f,'staff'),12);
        [$code,$out,$err]=taCommand($command);taSame($code,0,$out.$err);taSame(json_decode($out,true,128)['replayed'],true);
        [$code,$out,$err]=taCommand([PHP_BINARY,$root.'/bin/console.php','disable-teacher-accounts','--config='.$config,'--confirm-demo=1']);taSame($code,0,$out.$err);taSame(json_decode($out,true,128)['status'],'disabled');
        $empty=$temporary.'/fresh.sqlite';$fresh=taFixture(true,$empty);$emptyConfig=$temporary.'/fresh.env';taEnv($fresh,$emptyConfig,$empty);
        [$code,$out,$err]=taCommand([PHP_BINARY,$root.'/bin/console.php','prepare-teacher-accounts','--config='.$emptyConfig,'--confirm-demo=1']);taAssert($code!==0,'Ownerless console setup unexpectedly succeeded');taAssert(str_contains($out.$err,'TEACHER_OWNER_REQUIRED'),'CLI did not explain the required existing owner');taSame(taCount($fresh,'staff'),0);
    }finally{taRemove($temporary);}
});

taTest('Two concurrent real console processes create only one six-account roster and one persistent manifest',function(){
    $temporary=sys_get_temp_dir().'/ecipoms-teacher-concurrent-'.bin2hex(random_bytes(7));mkdir($temporary,0700);$processes=[];
    try{
        $database=$temporary.'/shared.sqlite';$f=taFixture(false,$database);$config=$temporary.'/shared.env';taEnv($f,$config,$database);
        $command=[PHP_BINARY,dirname(__DIR__).'/bin/console.php','prepare-teacher-accounts','--config='.$config,'--confirm-demo=1'];
        for($n=0;$n<2;$n++){
            $p=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes);taAssert(is_resource($p),'Cannot start concurrent command');$processes[]=[$p,$pipes];
        }
        $results=[];
        foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);taSame(proc_close($p),0,$out.$err);$results[]=json_decode($out,true,128,JSON_THROW_ON_ERROR);}
        $processes=[];taSame(count(array_filter($results,static fn($r)=>$r['applied'])),1);taSame(taCount($f,'staff'),12);taSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM catalog_setup_runs WHERE source_key=?',[ClassroomAccounts::SOURCE_KEY])['n'],1);
        taSame(array_column($results[0]['accounts'],'staff_id'),array_column($results[1]['accounts'],'staff_id'));$f->app->audit->verify();
    }finally{foreach($processes as [$p,$pipes]){foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($p))proc_terminate($p);}taRemove($temporary);}
});

$root=dirname(__DIR__);
$sourceAfter=array_combine($sourceFiles,array_map(static fn($path)=>hash_file('sha256',$root.'/'.$path),$sourceFiles));
$changed=array_keys(array_filter($sourceBefore,static fn($hash,$path)=>$sourceAfter[$path]!==$hash,ARRAY_FILTER_USE_BOTH));
if($changed)$checks[]=['name'=>'Executed source stays unchanged during the test run','pass'=>false,'changed'=>$changed];
$result=['release'=>'0.7.11','generated_at'=>gmdate('c'),'passed'=>count(array_filter($checks,static fn($r)=>$r['pass'])),'failed'=>count(array_filter($checks,static fn($r)=>!$r['pass'])),
    'scope'=>'Actual application password sign-in, Kernel route dispatch, local CLI and inventory/order/kitchen/report/PIN services with disposable SQLite. Includes real concurrent PHP processes. No live host, Docker, MySQL concurrency, real inbox, payment transfer, native browser or GitHub operation.',
    'source_sha256'=>$sourceAfter,'source_changed_during_run'=>$changed,'checks'=>$checks];
$output=getenv('ECIPOMS_TEACHER_ACCOUNTS_QA_OUTPUT')?:$root.'/docs/qa/v0.7.11/teacher-accounts-results.json';
if(!is_dir(dirname($output)))mkdir(dirname($output),0777,true);
file_put_contents($output,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$result['passed'],'failed'=>$result['failed']],JSON_THROW_ON_ERROR)."\n";
exit($result['failed']?1:0);
