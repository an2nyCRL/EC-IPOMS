<?php
declare(strict_types=1);
/** Isolated native-service regressions for direct cancellation of an unpaid pending order. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Migrator,Problem};
use Eclissi\Security\{DemoOwner,TerminalAccess};
use Eclissi\Tools\{Installer,OperationalState};
use EclissiTests\{Fixture,SqlitePdoDriver,TestClock,TestFactors};

if(!extension_loaded('pdo_sqlite')||!class_exists('Normalizer')){fwrite(STDERR,"Native PDO SQLite and intl are required; no fallback is used.\n");exit(2);}
$checks=[];
function dcTest(string $name,callable $test):void {global $checks;try{$test();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function dcSame(mixed $actual,mixed $expected,string $message='Unexpected value'):void {if($actual!==$expected)throw new RuntimeException($message);}
function dcTrue(bool $condition,string $message='Assertion failed'):void {if(!$condition)throw new RuntimeException($message);}
function dcReject(callable $call,string $code):void {try{$call();}catch(Problem $e){dcSame($e->type,$code,'Expected '.$code.', received '.$e->type);return;}throw new RuntimeException('Expected '.$code.' rejection.');}
/** Canonical bytes include every stored table unless its mutation is explicitly allowed. */
function dcStored(Fixture $f,array $except=[]):array {$out=[];$db=$f->app->db;foreach($db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $t){$name=$t['name'];if(in_array($name,$except,true))continue;$db->identifier($name);$out[$name]=Crypto::canonical($db->rows('SELECT * FROM `'.$name.'` ORDER BY rowid'));}return $out;}
/** Explicit legacy-shaped setup: current v0.6.2 close itself refuses pending work. */
function dcLegacyClose(Fixture $f,int $day):void {
    $a=$f->app;$db=$a->db;$actor=$f->actor('lead');$r=$a->reports->previewClose($actor,$day);unset($r['operational_blockers']);
    $snapshot=Crypto::canonical([...$r,'counted_cash'=>$r['expected_cash'],'variance'=>0,'variance_reason'=>'']);
    $db->transaction(function()use($f,$a,$db,$actor,$r,$snapshot,$day):void {
        $d=$db->record('business_days',$day,true);$db->update('business_days',$day,['status'=>'closed','active_slot'=>null,
            'counted_cash'=>$r['expected_cash'],'variance'=>0,'variance_reason'=>'','snapshot_json'=>$snapshot,
            'snapshot_digest'=>hash('sha256',$snapshot),'closed_by'=>$actor['id'],'closed_at'=>$f->clock->now(),'record_version'=>(int)$d['record_version']+1]);
        $db->run('UPDATE payments SET reporting_locked=1,record_version=record_version+1 WHERE business_day_id=?',[$day]);
        $db->insert('report_logs',['generated_by'=>$actor['id'],'report_type'=>'sales','date_from'=>$d['business_date'],'date_to'=>$d['business_date'],
            'snapshot_json'=>$snapshot,'created_at'=>$f->clock->now()]);
        $a->audit->record((int)$actor['id'],'day.closed','day:'.$day,['snapshot_hash'=>$r['snapshot_hash'],'snapshot_digest'=>hash('sha256',$snapshot),'variance'=>0]);
    });
}
function dcFixture(bool $closed=true):array {
    $f=new Fixture();$f->clock->time=strtotime('2026-11-19 04:00:00 UTC');$a=$f->app;$db=$a->db;$lead=$f->actor('lead');
    $day=(int)$a->reports->open($lead,['opening_float'=>'100.00'])['id'];
    $inventory=(int)$a->inventory->create($lead,['name'=>'Synthetic purchased tea powder','unit'=>'gram','reorder_level'=>'10'])['id'];
    $a->inventory->receive($lead,['inventory_id'=>$inventory,'quantity'=>'1000','purchase_date'=>$f->clock->date(),
        'supplier_name'=>'Synthetic supplier','supplier_reference'=>'DIRECT-CANCEL-TEST','submission_key'=>Crypto::token()]);
    $menu=$db->insert('menu_items',['name'=>'Synthetic solo meal','category'=>'Meals','price'=>10000,'is_unli'=>0,'stock_tracked'=>0]);
    $paid=(int)$a->pos->create($lead,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()])['id'];
    $payment=(int)$a->pos->pay($lead,['target'=>'order','id'=>$paid,'version'=>1,'method'=>'cash','amount'=>'100.00','submission_key'=>Crypto::token()])['payment_id'];
    $a->pos->invoice($lead,$payment);
    $pending=(int)$a->pos->create($lead,['items'=>[['menu_item_id'=>$menu,'quantity'=>2]],'submission_key'=>Crypto::token()])['id'];
    $a->pos->setBuyer($lead,['order_id'=>$pending,'version'=>1,'buyer'=>['name'=>'Synthetic buyer','tin'=>'','address'=>'','business_purchase'=>false,'withholding_agent'=>false]]);
    if($closed)dcLegacyClose($f,$day);
    return compact('f','day','inventory','menu','paid','payment','pending');
}
function dcData(array $x,array $overrides=[]):array {return [...['id'=>$x['pending'],
    'version'=>(int)$x['f']->app->db->record('customer_orders',$x['pending'])['record_version'],
    'reason'=>'Customer no longer wants this unpaid order','confirm'=>true],...$overrides];}
function dcCancel(array $x,array $overrides=[],?array $actor=null):array {return $x['f']->app->pos->edit($actor??$x['f']->actor('lead'),dcData($x,$overrides),true);}
function dcAuditCount(Fixture $f):int {return (int)$f->app->db->one("SELECT COUNT(*) AS n FROM audit_events WHERE action='order.cancelled'")['n'];}
function dcOwnerLogin(Fixture $f):array {
    $a=$f->app;$context='direct-cancellation-owner';$r=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],$context,'local-test');
    $u=$a->identity->current($r['session_token'],$context,false,['preauth']);$ch=$a->factors->webOptions($u,$context,'get','login');
    $done=$a->identity->finishLogin($u,['challenge_id'=>$ch['challenge_id'],'credential'=>[
        'rawId'=>rtrim(strtr(base64_encode('owner1:0'),'+/','-_'),'='),'test_verified'=>true]],$context);
    return $a->identity->current($done['session_token'],$context);
}

dcTest('Lead cancels a legacy closed-day unpaid order and preserves all financial, stock and approval history',function():void {
    $x=dcFixture();$f=$x['f'];$a=$f->app;$db=$a->db;$order=$db->record('customer_orders',$x['pending']);
    $a->governance->propose($f->actor('lead'),['action'=>'order.cancel','target_id'=>$x['pending'],'target_version'=>$order['record_version'],
        'payload'=>['confirm'=>true],'reason'=>'Historical request retained without requiring a decision']);
    dcSame(array_column(OperationalState::blockers($db),'code'),['PENDING_ORDERS']);
    foreach(['payments','financial_entries','invoice_snapshots','inventory_transactions','report_logs','approval_requests']as $table)
        dcTrue((int)$db->one('SELECT COUNT(*) AS n FROM '.$table)['n']>0,'Fixture lacks '.$table);
    $before=dcStored($f,['customer_orders','audit_events','system_state']);$other=$db->record('customer_orders',$x['paid']);
    $audits=$db->rows('SELECT * FROM audit_events ORDER BY id');$result=dcCancel($x,['reason'=>'  Customer changed their order  ']);
    dcSame($db->record('customer_orders',$x['pending']),[...$order,'status'=>'cancelled','record_version'=>(int)$order['record_version']+1]);
    dcSame($db->record('customer_orders',$x['paid']),$other);dcSame(dcStored($f,['customer_orders','audit_events','system_state']),$before);
    $after=$db->rows('SELECT * FROM audit_events ORDER BY id');dcSame(count($after),count($audits)+1);dcSame(array_slice($after,0,count($audits)),$audits);
    $last=$after[array_key_last($after)];dcSame($last['action'],'order.cancelled');dcSame($last['target'],'order:'.$x['pending']);dcSame((int)$last['actor_id'],(int)$f->users['lead']);
    dcSame(json_decode($last['payload'],true),['previous_version'=>(int)$order['record_version'],'reason'=>'Customer changed their order','version'=>(int)$order['record_version']+1]);
    dcSame($result['version'],(int)$order['record_version']+1);dcSame(OperationalState::blockers($db),[]);$a->audit->verify();
});

dcTest('Owner can cancel directly without a new hardware ceremony while protected owner operations remain protected',function():void {
    $x=dcFixture();$f=$x['f'];$owner=[...$f->actor('owner1'),'factor_at'=>null];
    dcReject(fn()=>$f->app->gate->owner($owner,true),'REAUTH_REQUIRED');dcCancel($x,actor:$owner);
    dcSame($f->app->db->record('customer_orders',$x['pending'])['status'],'cancelled');
    dcSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM approval_decisions')['n'],0);dcSame(dcAuditCount($f),1);
});

dcTest('Actual Installer demo owner with no hardware factors can cancel directly after normal account login',function():void {
    $clock=new TestClock();$clock->time=strtotime('2026-11-19 04:00:00 UTC');$pair=sodium_crypto_box_keypair();
    $values=['APP_ENV'=>'development','APP_ORIGIN'=>'http://localhost:8088','WEBAUTHN_RP_ID'=>'localhost','DEMO_OWNER_SHOWCASE'=>'1',
        'DEPLOYMENT_EPOCH'=>Crypto::token(),'BILLING_MODE'=>'demo','BILLING_PROFILE_VERSION'=>'demo-1','BUSINESS_NAME'=>'Synthetic fixture',
        'BUSINESS_ADDRESS'=>'Synthetic test location','INVOICE_PREFIX'=>'TEST','VAT_REGISTERED'=>'0'];
    foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY']as $key)$values[$key]=base64_encode(random_bytes(32));
    $values['OUTBOX_PUBLIC_KEY']=base64_encode(sodium_crypto_box_publickey($pair));$cfg=new Config($values);$db=new Database(new SqlitePdoDriver());
    Migrator::migrate($db,$cfg);$a=new Application($cfg,$db,$clock,new TestFactors());$directory=sys_get_temp_dir().'/ecipoms-direct-cancel-'.bin2hex(random_bytes(10));mkdir($directory,0700);
    try {Installer::demo($a,$directory);Installer::demoOwner($a,$directory);
        $private=json_decode(file_get_contents($directory.'/storage/private/demo-owner-access.json'),true,512,JSON_THROW_ON_ERROR);
        $login=$a->identity->login(['username'=>$private['username'],'password'=>$private['password']],'demo-owner-test','local-test');
        $owner=$a->identity->current($login['session_token'],'demo-owner-test');
    } finally {foreach(glob($directory.'/storage/private/*')?:[]as $file)unlink($file);@rmdir($directory.'/storage/private');@rmdir($directory.'/storage');@rmdir($directory);}
    dcSame($owner['scope'],'normal');dcSame($owner['factor_at'],null);dcTrue(DemoOwner::account($cfg,$owner));dcSame($a->factors->ready($owner),false);
    $day=$a->reports->open($owner,['opening_float'=>'0.00']);$menu=$db->insert('menu_items',['name'=>'Synthetic snack','category'=>'Snacks','price'=>10000,'is_unli'=>0,'stock_tracked'=>0]);
    $order=$a->pos->create($owner,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $response=$a->pos->edit($owner,['id'=>$order['id'],'version'=>1,'reason'=>'Customer requested cancellation','confirm'=>true],true);
    dcSame($db->record('customer_orders',(int)$order['id'])['status'],'cancelled');dcSame($a->factors->ready($owner),false);dcSame($owner['factor_at'],null);
    dcSame((int)$db->one('SELECT COUNT(*) AS n FROM approval_requests')['n'],0);
    $evidence=json_encode([$response,$db->rows('SELECT * FROM audit_events')],JSON_THROW_ON_ERROR);
    dcTrue(!str_contains($evidence,$private['password'])&&!str_contains($evidence,'current_password'),'A private fixture credential was exposed.');$a->audit->verify();
});

dcTest('A real enrolled terminal PIN session can cancel and revoked terminal access is rejected',function():void {
    $x=dcFixture();$f=$x['f'];$a=$f->app;$lead=$f->actor('lead');$context='pin-direct-cancel';
    $mail=$a->terminals->requestPin($lead,['current_password'=>'A reliable test passphrase 456!'],$context,'local-test');
    $grant=$a->mail->verify($mail['challenge_id'],$f->mailCode($mail['challenge_id']),$context,'local-test');
    $a->terminals->completePin($lead,['proof'=>$grant['proof'],'pin'=>'482915','confirmation'=>'482915'],$context);
    $terminal=$a->terminals->enroll(dcOwnerLogin($f),['label'=>'Synthetic counter','confirm'=>true]);
    $session=$a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$f->users['lead'],'pin'=>'482915'],$context,'local-test');
    $operator=$a->identity->current($session['session_token'],$context,false,['pos'],$terminal['terminal_token']);
    dcSame($operator['scope'],'pos');dcTrue(in_array('POST /api/orders/cancel',TerminalAccess::ROUTES,true));dcCancel($x,actor:$operator);
    dcSame(dcAuditCount($f),1);$t=$a->terminals->terminal($terminal['terminal_token']);$a->db->update('pos_terminals',(int)$t['id'],['revoked_at'=>$f->clock->now()]);
    $before=dcStored($f);dcReject(fn()=>dcCancel($x,actor:$operator),'ACCESS_REVOKED');dcSame(dcStored($f),$before);
});

dcTest('Reason, explicit confirmation, record identifiers and request fields are validated without writes',function():void {
    $x=dcFixture();$f=$x['f'];$before=dcStored($f);
    foreach([['reason'=>''],['reason'=>'   '],['reason'=>str_repeat('x',256)],['id'=>0],['version'=>0],['approval_id'=>1]]as $bad)
        dcReject(fn()=>dcCancel($x,$bad),'INPUT');
    foreach([false,1,'true',null]as $confirm)dcReject(fn()=>dcCancel($x,['confirm'=>$confirm]),'CONFIRM');
    $missing=dcData($x);unset($missing['confirm']);dcReject(fn()=>$f->app->pos->edit($f->actor('lead'),$missing,true),'CONFIRM');
    unset($missing['reason']);dcReject(fn()=>$f->app->pos->edit($f->actor('lead'),$missing,true),'INPUT');
    dcReject(fn()=>dcCancel($x,['id'=>999999]),'NOT_FOUND');dcSame(dcStored($f),$before);
});

dcTest('Paid orders and even pending-labelled orders with a payment cannot be cancelled',function():void {
    $x=dcFixture();$f=$x['f'];$db=$f->app->db;$paid=$db->record('customer_orders',$x['paid']);$before=dcStored($f);
    dcReject(fn()=>dcCancel($x,['id'=>$paid['id'],'version'=>$paid['record_version']]),'ORDER_STATE');dcSame(dcStored($f),$before);
    $db->update('customer_orders',(int)$paid['id'],['status'=>'pending']);$before=dcStored($f);
    dcReject(fn()=>dcCancel($x,['id'=>$paid['id'],'version'=>$paid['record_version']]),'ORDER_STATE');dcSame(dcStored($f),$before);
});

dcTest('A dining-session link blocks cancellation including after its table has been released',function():void {
    $x=dcFixture();$f=$x['f'];$db=$f->app->db;$table=$db->insert('dining_tables',['table_number'=>88]);
    $session=$db->insert('dining_sessions',['order_id'=>$x['pending'],'table_id'=>$table,'participants'=>1,'status'=>'ended',
        'start_time'=>$f->clock->now(),'deadline'=>$f->clock->now(),'end_time'=>$f->clock->now()]);
    $before=dcStored($f);dcReject(fn()=>dcCancel($x),'ORDER_STATE');dcSame(dcStored($f),$before);
    $db->update('dining_sessions',$session,['released_at'=>$f->clock->now()]);$before=dcStored($f);
    dcReject(fn()=>dcCancel($x),'ORDER_STATE');dcSame(dcStored($f),$before);
});

dcTest('Stale views and repeated cancellation cannot overwrite newer data or append a second cancellation event',function():void {
    $x=dcFixture();$f=$x['f'];$data=dcData($x);$before=dcStored($f);
    dcReject(fn()=>dcCancel($x,['version'=>$data['version']+1]),'STALE_RECORD');dcSame(dcStored($f),$before);
    dcCancel($x);$before=dcStored($f);dcReject(fn()=>$f->app->pos->edit($f->actor('lead'),$data,true),'STALE_RECORD');
    dcReject(fn()=>dcCancel($x),'ORDER_STATE');dcSame(dcStored($f),$before);dcSame(dcAuditCount($f),1);
});

dcTest('Incomplete scope, inactive account and revoked access version cannot cancel',function():void {
    $x=dcFixture();$f=$x['f'];$actor=$f->actor('lead');$before=dcStored($f);
    foreach(['preauth','recovery','onboarding']as $scope)dcReject(fn()=>dcCancel($x,actor:[...$actor,'scope'=>$scope]),'LOGIN_REQUIRED');
    dcReject(fn()=>dcCancel($x,actor:[...$actor,'scope'=>'pos','auth_session_id'=>999999]),'ACCESS_REVOKED');dcSame(dcStored($f),$before);
    $f->app->db->update('staff',(int)$actor['id'],['status'=>'inactive']);$before=dcStored($f);dcReject(fn()=>dcCancel($x,actor:$actor),'ACCESS_REVOKED');dcSame(dcStored($f),$before);
    $f->app->db->update('staff',(int)$actor['id'],['status'=>'active','access_version'=>(int)$actor['access_version']+1]);$before=dcStored($f);
    dcReject(fn()=>dcCancel($x,actor:$actor),'ACCESS_REVOKED');dcSame(dcStored($f),$before);
});

dcTest('Audit storage failure rolls back cancellation completely and a later retry records one event',function():void {
    $x=dcFixture();$f=$x['f'];$db=$f->app->db;$before=dcStored($f);
    $db->run("CREATE TRIGGER fail_direct_cancel BEFORE INSERT ON audit_events WHEN NEW.action='order.cancelled' BEGIN SELECT RAISE(ABORT,'Synthetic cancellation audit failure'); END");
    $failed=false;try{dcCancel($x);}catch(PDOException $e){$failed=str_contains($e->getMessage(),'Synthetic cancellation audit failure');}finally{$db->run('DROP TRIGGER fail_direct_cancel');}
    dcSame($failed,true);dcSame(dcStored($f),$before);$f->app->audit->verify();dcCancel($x);dcSame(dcAuditCount($f),1);$f->app->audit->verify();
});

dcTest('Editing still needs independent approval and an open day; payment still requires an open day',function():void {
    $x=dcFixture();$f=$x['f'];$a=$f->app;$data=dcData($x);$edit=['id'=>$data['id'],'version'=>$data['version'],'items'=>[['menu_item_id'=>$x['menu'],'quantity'=>1]]];
    $before=dcStored($f);dcReject(fn()=>$a->pos->edit($f->actor('lead'),$edit),'INPUT');dcSame(dcStored($f),$before);
    $p=$f->approve('lead','order.edit',$data['id'],$data['version'],['items'=>$edit['items']]);$before=dcStored($f);
    dcReject(fn()=>$a->pos->edit($f->actor('lead'),[...$edit,'approval_id'=>$p['id']]),'DAY_CLOSED');dcSame(dcStored($f),$before);
    dcReject(fn()=>$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$data['id'],'version'=>$data['version'],'method'=>'cash','amount'=>'200.00','submission_key'=>Crypto::token()]),'DAY_CLOSED');
    dcSame(dcStored($f),$before);dcSame($a->db->record('approval_requests',(int)$p['id'])['status'],'pending');
});

dcTest('Normal open-day cancellation keeps the day open and preserves receipts, stock and payment totals',function():void {
    $x=dcFixture(false);$f=$x['f'];$before=dcStored($f,['customer_orders','audit_events','system_state']);dcCancel($x);
    dcSame(dcStored($f,['customer_orders','audit_events','system_state']),$before);dcSame($f->app->db->record('business_days',$x['day'])['status'],'open');
    dcSame($f->app->db->record('customer_orders',$x['pending'])['status'],'cancelled');dcSame(dcAuditCount($f),1);
});

dcTest('An order paid after a cancellation view was opened remains paid and financially unchanged',function():void {
    $x=dcFixture(false);$f=$x['f'];$a=$f->app;$data=dcData($x);
    $a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$data['id'],'version'=>$data['version'],'method'=>'cash','amount'=>'200.00','submission_key'=>Crypto::token()]);
    $before=dcStored($f);dcReject(fn()=>$a->pos->edit($f->actor('lead'),$data,true),'STALE_RECORD');dcReject(fn()=>dcCancel($x),'ORDER_STATE');
    dcSame(dcStored($f),$before);dcSame(dcAuditCount($f),0);
});

$failed=count(array_filter($checks,static fn(array $check):bool=>!$check['pass']));
$report=['suite'=>'direct operational cancellation of unpaid pending orders','generated_at'=>gmdate(DATE_ATOM),
    'passed'=>count($checks)-$failed,'failed'=>$failed,'total'=>count($checks),
    'runtime'=>['php'=>PHP_VERSION,'database'=>'native PDO SQLite','normalization'=>'native intl','ffi_fallback'=>false],
    'source_sha256'=>['Pos.php'=>hash_file('sha256',dirname(__DIR__).'/app/Modules/Pos.php'),
        'Factors.php'=>hash_file('sha256',dirname(__DIR__).'/app/Security/Factors.php'),'Governance.php'=>hash_file('sha256',dirname(__DIR__).'/app/Security/Governance.php')],
    'fixture'=>'Native services with isolated legacy-shaped closed-day snapshots. One actual Installer::demo/demoOwner account logs in with randomly generated private credentials; files are removed immediately. PIN flow uses the real enrollment/email-proof/unlock services, with fixture mail proof and synthetic owner-factor provider.',
    'scope'=>'Direct Lead Operator and Owner cancellation, terminal access, strict confirmation/reason/version/state validation, integrity guards, byte-preserved financial and inventory history, audit atomicity, replay rejection, unchanged governed editing and day/payment constraints.',
    'not_tested'=>['Target MySQL or concurrent transactions','Live Docker installation','Native browser or physical tablet','Real SMTP delivery','Physical owner hardware'],
    'checks'=>$checks];
file_put_contents(__DIR__.'/direct-cancellation-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['passed'=>$report['passed'],'failed'=>$failed,'total'=>$report['total']],JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
