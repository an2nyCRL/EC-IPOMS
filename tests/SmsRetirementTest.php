<?php
declare(strict_types=1);
/** SMS retirement and email-only account regression tests. No provider or SMTP connection is made. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Migrator,Problem};
use Eclissi\Http\Kernel;
use Eclissi\Security\{SemaphoreSmsProvider,SmsProvider,SmsSettings,SmsVerification};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

const RETIRE_PASSWORD='A reliable test passphrase 456!';
const RETIRE_NEW_PASSWORD='EmailOnly-875!';
const RETIRE_SMS_TABLES=['staff_verified_phones','sms_code_budgets','sms_challenges','sms_verification_grants','sms_registration_phones','sms_outbox'];
$retirementChecks=[];
function retirementTest(string $name,callable $test):void {
    global $retirementChecks;
    try{$test();$retirementChecks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$retirementChecks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function rtEq(mixed $actual,mixed $expected,string $message='Values differ'):void {if($actual!==$expected)throw new RuntimeException($message);}
function rtTrue(bool $ok,string $message='Assertion failed'):void {if(!$ok)throw new RuntimeException($message);}
function rtDeny(callable $action,string $type):Problem {
    try{$action();}catch(Problem $e){rtEq($e->type,$type,'Expected '.$type.', got '.$e->type);return $e;}
    throw new RuntimeException('Expected '.$type);
}
function rtFixture(array $config=[],bool $fresh=false):Fixture {
    $f=new Fixture();$cfg=new Config([...$f->app->config->all(),'SMS_PROVIDER'=>'semaphore','SMS_SEMAPHORE_API_KEY'=>'obsolete-synthetic-secret','SMS_SENDER_NAME'=>'Eclissi',...$config]);
    $db=$fresh?new Database(new SqlitePdoDriver()):$f->app->db;
    if($fresh){Migrator::migrate($db,$cfg);$f->users=[];}else $db->update('system_state',1,['bootstrap_complete'=>1]);
    $f->app=new Application($cfg,$db,$f->clock,new TestFactors());return $f;
}
function rtCount(Fixture $f,string $table,string $where='1=1',array $parameters=[]):int {return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table.' WHERE '.$where,$parameters)['n'];}
function rtSnapshot(Fixture $f,array $tables=RETIRE_SMS_TABLES):array {
    $rows=[];foreach($tables as $table)$rows[$table]=$f->app->db->rows('SELECT * FROM '.$table.' ORDER BY id');return $rows;
}
function rtMail(Fixture $f):array {
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));$messages=[];
    foreach($f->app->db->rows('SELECT * FROM email_outbox WHERE ciphertext IS NOT NULL ORDER BY created_at,id')as $row)$messages[]=json_decode(sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys),true,32,JSON_THROW_ON_ERROR);
    return $messages;
}
function rtLink(Fixture $f,string $email,string $purpose):string {
    $latest=null;
    foreach(rtMail($f)as $mail)if($mail['recipient']===$email&&$mail['purpose']==='account_link'&&$mail['details']['action']===$purpose&&(!$latest||$mail['details']['link_id']>$latest['details']['link_id']))$latest=$mail;
    rtTrue($latest!==null,'Expected the account email link.');parse_str((string)parse_url($latest['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}
function rtForm(string $email='newemployee@example.test',string $username='newemployee'):array {return ['kind'=>'employee','full_name'=>'Synthetic email employee','username'=>$username,'email'=>$email,'requested_role'=>'kitchen'];}
function rtComplete(Fixture $f,string $token,string $context='different-email-browser'):array {return $f->app->onboarding->complete(['token'=>$token,'password'=>RETIRE_NEW_PASSWORD,'confirmation'=>RETIRE_NEW_PASSWORD],$context,'complete-ip');}
function rtRoute(Application $app,string $method,string $path,array $data=[],?string $session=null):mixed {
    $kernel=new Kernel($app);foreach(['input'=>$data,'context'=>'route-browser','ip'=>'route-ip']as $name=>$value)(new ReflectionProperty(Kernel::class,$name))->setValue($kernel,$value);
    $_SESSION=['csrf'=>'synthetic-csrf'];if($session!==null)$_SESSION['login_token']=$session;
    return (new ReflectionMethod(Kernel::class,'dispatch'))->invoke($kernel,$method,$path);
}

/** Representative v0.7.5 rows remain historical, including an unsent encrypted delivery. */
function rtHistoricalSms(Fixture $f):array {
    $a=$f->app;$now=$f->clock->now();$phone='+639171234567';$signup=$a->db->insert('staff_signups',['email'=>'unfinished@example.test','email_key'=>'unfinished@example.test','full_name'=>'Unfinished synthetic employee','username'=>'unfinished','requested_role'=>'cashier','created_at'=>$now,'updated_at'=>$now]);
    $phoneKey=$a->crypto->digest('sms-phone:'.$phone);$challenge=Crypto::token();$proof=Crypto::token();
    $a->db->insert('sms_challenges',['id'=>$challenge,'purpose'=>'registration','phone_key'=>$phoneKey,'phone_ciphertext'=>$a->crypto->encrypt($phone,'sms-challenge:'.$challenge),'email_key'=>'unfinished@example.test','account_key'=>$a->crypto->digest('sms-account:email:unfinished@example.test'),'context_hash'=>$a->crypto->digest('sms-context:obsolete-browser'),'code_hash'=>$a->crypto->digest('obsolete-code'),'epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'status'=>'verified','verified_at'=>$now,'expires_at'=>$f->clock->after(300),'created_at'=>$now]);
    $grant=$a->db->insert('sms_verification_grants',['token_hash'=>$a->crypto->digest('sms-proof:'.$proof),'challenge_id'=>$challenge,'purpose'=>'registration','context_hash'=>$a->crypto->digest('sms-context:obsolete-browser'),'email_key'=>'unfinished@example.test','phone_key'=>$phoneKey,'epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'bound_signup_id'=>$signup,'expires_at'=>$f->clock->after(300),'created_at'=>$now,'consumed_at'=>$now]);
    $a->db->insert('sms_registration_phones',['id'=>$signup,'grant_id'=>$grant,'verified_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
    $a->db->insert('sms_code_budgets',['id'=>$a->crypto->digest('historical-attempt-budget'),'failures'=>3,'window_start'=>$f->clock->timestamp()]);
    $staff=$f->users['cashier'];$trusted='+639181234567';$trustedKey=$a->crypto->digest('sms-phone:'.$trusted);$queued=Crypto::token();
    $a->db->insert('staff_verified_phones',['id'=>$staff,'phone_key'=>$trustedKey,'phone_ciphertext'=>$a->crypto->encrypt($trusted,'sms-phone:'.$staff),'verified_at'=>$now,'updated_at'=>$now]);
    $a->db->insert('sms_challenges',['id'=>$queued,'purpose'=>'password_reset','phone_key'=>$trustedKey,'phone_ciphertext'=>$a->crypto->encrypt($trusted,'sms-challenge:'.$queued),'email_key'=>'cashier@example.test','account_key'=>$a->crypto->digest('sms-account:staff:'.$staff),'context_hash'=>$a->crypto->digest('sms-context:old-reset-browser'),'code_hash'=>$a->crypto->digest('old-reset-code'),'staff_id'=>$staff,'access_version'=>1,'phone_version'=>1,'epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'expires_at'=>$f->clock->after(300),'created_at'=>$now]);
    $a->db->insert('sms_outbox',['challenge_id'=>$queued,'ciphertext'=>$a->crypto->encrypt(Crypto::canonical(['phone'=>$trusted,'code'=>'123456']),'sms-delivery:'.$queued),'created_at'=>$now,'expires_at'=>$f->clock->after(300)]);
    return ['signup'=>$signup,'proof'=>$proof,'queued'=>$queued];
}

retirementTest('Active application and account contracts are email-only despite obsolete or broken SMS settings',function(){
    foreach(['semaphore','invalid','']as $obsoleteProvider){
        $f=rtFixture(['SMS_PROVIDER'=>$obsoleteProvider,'SMS_SEMAPHORE_API_KEY'=>'']);$a=$f->app;
        rtTrue(!property_exists($a,'sms'));rtEq((new ReflectionMethod(Application::class,'__construct'))->getNumberOfParameters(),4);
        $options=$a->onboarding->options();rtTrue(!isset($options['sms']));rtEq($options['link_expires_seconds'],300);rtTrue($options['employee_registration_allowed']);
        $a->onboarding->register(rtForm(),'registration-browser','register-ip');rtTrue(rtLink($f,'newemployee@example.test','staff_signup')!=='');rtTrue(!isset($a->onboarding->profile($f->actor('cashier'))['sms']));
        foreach(RETIRE_SMS_TABLES as $table)rtEq(rtCount($f,$table),0);
    }
});

retirementTest('All former SMS HTTP operations are unavailable and cannot change retained records',function(){
    $f=rtFixture();$a=$f->app;rtHistoricalSms($f);$login=$a->identity->login(['username'=>'owner1','password'=>RETIRE_PASSWORD],'route-browser','login-ip');$before=rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff']);
    $routes=[['POST','/api/auth/sms/request'],['POST','/api/auth/sms/verify'],['POST','/api/auth/sms/reset'],['GET','/api/account/sms'],['POST','/api/account/sms/request'],['POST','/api/account/sms/verify']];
    foreach($routes as [$method,$path]){
        rtDeny(fn()=>rtRoute($a,$method,$path,['phone'=>'09171234567','code'=>'123456','proof'=>'old-proof']), 'LOGIN_REQUIRED');
        $error=rtDeny(fn()=>rtRoute($a,$method,$path,['phone'=>'09171234567','code'=>'123456','proof'=>'old-proof'],$login['session_token']),'NOT_FOUND');rtEq($error->status,404);
    }
    rtEq(rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff']),$before);$_SESSION=[];
});

retirementTest('Compatibility implementations never send, recover an account, read provider files or mutate history',function(){
    $f=rtFixture();$a=$f->app;$history=rtHistoricalSms($f);$before=rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff','account_links']);
    $provider=new class implements SmsProvider {public int $calls=0;public function send(#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code):void {$this->calls++;throw new RuntimeException('Retired code attempted delivery.');}};
    $retired=new SmsVerification($a->db,$a->config,$a->crypto,$f->clock,$a->gate,$a->rate,$a->mail,$a->identity,$a->audit,$provider);
    rtEq($retired->options()['enabled'],false);rtEq($retired->options()['registration_required'],false);rtEq($retired->dispatch()['sent'],0);rtEq($retired->dispatch()['attempted'],0);rtEq($retired->profile($f->actor('cashier'))['verified'],false);
    foreach(['request','verify','reset']as $method)rtDeny(fn()=>$retired->$method(['proof'=>$history['proof'],'code'=>'123456'],'old-context','ip'),'FEATURE_RETIRED');
    foreach(['requestPhone','verifyPhone']as $method)rtDeny(fn()=>$retired->$method($f->actor('cashier'),['phone'=>'09171234567','code'=>'123456'],'old-context','ip'),'FEATURE_RETIRED');
    $retired->attachRegistration($history['signup'],$history['proof'],'unfinished@example.test','old-context');$retired->completeRegistration($history['signup'],$f->users['cashier'],'old-context');$retired->attachOwner($f->users['owner1'],$history['proof'],'owner1@example.test','old-context');
    rtEq($provider->calls,0);rtEq(rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff','account_links']),$before);
    $cfg=SmsSettings::load($a->config,sys_get_temp_dir().'/nonexistent-retired-sms-'.Crypto::token());rtEq($cfg->get('APP_ORIGIN'),$a->config->get('APP_ORIGIN'));rtTrue(!array_filter(array_keys($cfg->all()),fn($key)=>str_starts_with($key,'SMS_')));
    $wrappers=[];foreach(['http','https']as $scheme)if(in_array($scheme,stream_get_wrappers(),true)){stream_wrapper_unregister($scheme);$wrappers[]=$scheme;}
    try{rtEq(SemaphoreSmsProvider::configured($a->config),false);rtDeny(fn()=>(new SemaphoreSmsProvider($a->config))->send('+639171234567','123456'),'FEATURE_RETIRED');}
    finally{foreach($wrappers as $scheme)stream_wrapper_restore($scheme);}
});

retirementTest('Migration 014 remains byte-identical and populated v0.7.5 SMS history survives preflight and migration',function(){
    $root=dirname(__DIR__);
    rtEq(hash_file('sha256',$root.'/database/014_sms_verification.php'),'58292d6bc08573e6617581590fd6a82880775effc74d9563bb34e5f3776f690e','An installed migration must not be rewritten.');
    rtEq(hash_file('sha256',$root.'/database/014_sms_verification.mysql.sql'),'26e1bf5f1200d078c780f450cb1895dc0a8a1bfe78ce03371ea89efd13e8fb02','The historical MySQL companion changed.');
    $f=rtFixture();rtHistoricalSms($f);$a=$f->app;$before=rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff','staff_signups','schema_migrations']);$preflight=Migrator::preflight($a->db,$a->config);
    rtEq($preflight['migrations']['014_sms_verification'],'applied');rtEq($preflight['pending_migrations'],[]);Migrator::migrate($a->db,$a->config);rtEq(rtSnapshot($f,[...RETIRE_SMS_TABLES,'staff','staff_signups','schema_migrations']),$before);
});

retirementTest('First owner still requires the installer-selected email link and public setup closes after completion',function(){
    $f=rtFixture(['BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test'],true);$a=$f->app;rtTrue($a->onboarding->options()['owner_setup_allowed']);
    $a->onboarding->register(['kind'=>'owner','full_name'=>'Synthetic owner','username'=>'unauthorizedowner','email'=>'other@example.test'],'public-browser','public-ip');rtEq(rtCount($f,'staff'),0);rtEq(rtCount($f,'staff_signups'),0);rtEq(rtCount($f,'email_outbox'),0);
    $a->onboarding->register(['kind'=>'owner','full_name'=>'Synthetic owner','username'=>'firstowner','email'=>'firstowner@example.test'],'original-browser','register-ip');rtEq(rtCount($f,'staff'),0);
    $token=rtLink($f,'firstowner@example.test','owner_setup');rtTrue(!isset($a->onboarding->linkInfo(['token'=>$token],'inspect-ip')['sms']));rtComplete($f,$token);
    $owner=$a->db->one('SELECT * FROM staff');rtEq((int)$owner['is_owner'],1);rtEq($owner['status'],'active');rtEq((int)$a->db->record('system_state',1)['bootstrap_complete'],1);rtEq(rtCount($f,'authentication_sessions'),0);
    rtDeny(fn()=>$a->onboarding->register(['kind'=>'owner','full_name'=>'Another owner','username'=>'anotherowner','email'=>'another@example.test'],'public-browser','public-ip'),'OWNER_SETUP_CLOSED');rtEq(rtCount($f,'staff'),1);foreach(RETIRE_SMS_TABLES as $table)rtEq(rtCount($f,$table),0);
});

retirementTest('Employee self-registration uses email and still requires owner role approval',function(){
    $f=rtFixture();$a=$f->app;rtDeny(fn()=>$a->onboarding->register([...rtForm(),'requested_role'=>'owner'],'request-browser','register-ip'),'INPUT');
    rtDeny(fn()=>$a->onboarding->register([...rtForm(),'is_owner'=>1],'request-browser','register-ip'),'INPUT');$a->onboarding->register(rtForm(),'request-browser','register-ip');$token=rtLink($f,'newemployee@example.test','staff_signup');$result=rtComplete($f,$token);
    rtEq($result['awaiting_approval'],true);$staff=$a->db->one("SELECT * FROM staff WHERE username='newemployee'");rtEq($staff['status'],'pending');rtEq((int)$staff['is_owner'],0);rtDeny(fn()=>$a->identity->login(['username'=>'newemployee','password'=>RETIRE_NEW_PASSWORD],'login-browser','login-ip'),'ACCOUNT_PENDING');
    $a->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$staff['id'],'version'=>$staff['record_version'],'decision'=>'approve','role'=>'kitchen']);$login=$a->identity->login(['username'=>'newemployee','password'=>RETIRE_NEW_PASSWORD],'login-browser','login-ip');rtEq($login['user']['role'],'kitchen');rtEq($login['user']['is_owner'],0);
});

retirementTest('An unfinished SMS-era registration can complete by email without attaching its old phone proof',function(){
    $f=rtFixture();$a=$f->app;rtHistoricalSms($f);$before=rtSnapshot($f);$a->onboarding->register(rtForm('unfinished@example.test','unfinished'),'new-registration-browser','register-ip');
    $token=rtLink($f,'unfinished@example.test','staff_signup');$info=$a->onboarding->linkInfo(['token'=>$token],'inspect-ip');rtTrue(!isset($info['sms']));$result=rtComplete($f,$token,'new-email-browser');
    rtEq($result['awaiting_approval'],true);$staff=$a->db->one("SELECT * FROM staff WHERE username='unfinished'");rtEq($staff['status'],'pending');rtEq(rtCount($f,'staff_verified_phones','id=?',[$staff['id']]),0);rtEq(rtSnapshot($f),$before);
});

retirementTest('Pending employees can recover enrollment by email without an SMS gate or automatic activation',function(){
    $f=rtFixture(['SMS_PROVIDER'=>'invalid']);$a=$f->app;rtHistoricalSms($f);$id=$f->users['cashier'];$a->db->update('staff',$id,['status'=>'pending']);$before=rtSnapshot($f);
    $a->onboarding->requestReset(['identifier'=>'cashier'],'reset-ip');$token=rtLink($f,'cashier@example.test','staff_signup');$result=rtComplete($f,$token,'another-email-browser');
    rtEq($result['awaiting_approval'],true);$staff=$a->db->record('staff',$id);rtEq($staff['status'],'pending');rtTrue($a->crypto->passwordMatches(RETIRE_NEW_PASSWORD,$staff['password_hash']));rtEq(rtSnapshot($f),$before);
});

retirementTest('Password recovery uses a five-minute email link and revokes sessions without reading old SMS history',function(){
    $f=rtFixture();$a=$f->app;rtHistoricalSms($f);$id=$f->users['cashier'];$login=$a->identity->login(['username'=>'cashier','password'=>RETIRE_PASSWORD],'signed-in-browser','login-ip');$before=rtSnapshot($f);$staff=$a->db->record('staff',$id);
    $a->onboarding->requestReset(['identifier'=>'cashier'],'reset-ip');$token=rtLink($f,'cashier@example.test','password_reset');rtEq($a->mail->inspectLink($token)['expires_at'],$f->clock->after(300));rtComplete($f,$token);
    $changed=$a->db->record('staff',$id);rtTrue($a->crypto->passwordMatches(RETIRE_NEW_PASSWORD,$changed['password_hash']));rtEq($changed['is_owner'],$staff['is_owner']);rtEq($changed['role_id'],$staff['role_id']);rtEq($changed['status'],$staff['status']);rtEq(rtCount($f,'authentication_sessions','staff_id=? AND revoked_at IS NULL',[$id]),0);
    rtDeny(fn()=>$a->identity->current($login['session_token'],'signed-in-browser'),'LOGIN_REQUIRED');rtDeny(fn()=>rtComplete($f,$token),'INVALID_LINK');rtEq(rtSnapshot($f),$before);$a->audit->verify();
});

retirementTest('Additional owner accounts require a current owner invitation and the final active owner stays protected',function(){
    $f=rtFixture();$a=$f->app;$request=['email'=>'coowner@example.test','reason'=>'Synthetic owner addition'];
    foreach(['cashier','lead','admin']as $who)rtDeny(fn()=>$a->ownerAccess->invite($f->actor($who),$request,'invite-ip'),'FORBIDDEN');
    $stale=[...$f->actor('owner1'),'factor_at'=>gmdate('Y-m-d H:i:s',$f->clock->timestamp()-301)];rtDeny(fn()=>$a->ownerAccess->invite($stale,$request,'invite-ip'),'REAUTH_REQUIRED');
    $a->ownerAccess->invite($f->actor('owner1'),$request,'invite-ip');$token=rtLink($f,'coowner@example.test','owner_invite');rtTrue(!isset($a->onboarding->linkInfo(['token'=>$token],'inspect-ip')['sms']));
    $a->onboarding->complete(['token'=>$token,'full_name'=>'Synthetic co-owner','username'=>'coowner','password'=>RETIRE_NEW_PASSWORD,'confirmation'=>RETIRE_NEW_PASSWORD],'recipient-email-browser','complete-ip');rtEq(rtCount($f,'staff','is_owner=1'),3);
    $a->db->update('staff',$f->users['owner2'],['status'=>'inactive']);$coowner=$a->db->one("SELECT id FROM staff WHERE username='coowner'");$a->db->update('staff',(int)$coowner['id'],['status'=>'inactive']);$last=$a->db->record('staff',$f->users['owner1']);
    rtDeny(fn()=>$a->ownerAccess->access($f->actor('owner1'),['id'=>$last['id'],'version'=>$last['record_version'],'operation'=>'deactivate','reason'=>'Synthetic last-owner rejection']),'LAST_OWNER');rtEq($a->db->record('staff',(int)$last['id']),$last);rtEq(rtCount($f,'staff_verified_phones'),0);
});

retirementTest('Legacy code-recovery and invitation routes remain retired after removing SMS',function(){
    $f=rtFixture();$a=$f->app;
    foreach(['/api/auth/verify-email','/api/auth/register-password','/api/auth/reset-complete','/api/auth/assisted-request','/api/auth/assisted-complete','/api/auth/enrollment-resume']as $path)rtDeny(fn()=>rtRoute($a,'POST',$path,['code'=>'123456','role_id'=>1,'is_owner'=>1]),'LINK_REQUIRED');
    $login=$a->identity->login(['username'=>'owner1','password'=>RETIRE_PASSWORD],'route-browser','login-ip');foreach(['/api/users/invite','/api/users/review']as $path)rtDeny(fn()=>rtRoute($a,'POST',$path,['role_id'=>1,'is_owner'=>1],$login['session_token']),'WORKFLOW_UPDATED');rtEq(rtCount($f,'staff','is_owner=1'),2);$_SESSION=[];
});

retirementTest('Old worker and check CLI commands exit disabled before opening any configuration or database',function(){
    $console=dirname(__DIR__).'/bin/console.php';
    foreach(['sms-worker','sms-check','sms-status']as $command){
        $process=proc_open([PHP_BINARY,'-n',$console,$command,'--config=/does-not-exist/retired-app.env','--sms-config=/does-not-exist/retired-provider.env','--limit=99999999'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        rtTrue(is_resource($process));$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);rtEq(proc_close($process),0,$command.' did not retire cleanly.');rtEq($err,'');$data=json_decode($out,true,32,JSON_THROW_ON_ERROR);rtEq($data['status'],'retired');rtEq($data['enabled'],false);rtEq($data['attempted'],0);rtEq($data['sent'],0);
    }
});

retirementTest('Live bindings and Composer commands cannot re-enable retired transport or SMS tests',function(){
    $root=dirname(__DIR__);
    foreach(['app/Application.php','app/Http/Kernel.php','app/Security/Onboarding.php','app/Security/OwnerAccess.php']as $file)rtTrue(!preg_match('/SmsVerification|SmsSettings|SmsProvider|SemaphoreSmsProvider|phone_proof|\/api\/(?:auth|account)\/sms/',$source=file_get_contents($root.'/'.$file)),$file.' still references the removed workflow.');
    $transport=file_get_contents($root.'/app/Security/SemaphoreSmsProvider.php');rtTrue(!preg_match('/https?:\/\/|fopen\s*\(|curl_|stream_context_create/',$transport),'The compatibility adapter still contains a network transport.');
    $composer=json_decode(file_get_contents($root.'/composer.json'),true,32,JSON_THROW_ON_ERROR);$tests=implode('\n',$composer['scripts']['test']);rtTrue(str_contains($tests,'tests/SmsRetirementTest.php'));foreach(['SmsVerificationTest.php','SemaphoreSmsProviderTest.php','SmsSettingsTest.php']as $old)rtTrue(!str_contains($tests,$old));rtTrue(!isset($composer['scripts']['test:sms-http'])&&!isset($composer['scripts']['test:sms-ui']));
});

$report=['suite'=>'Email-only account and SMS retirement v0.7.6','generated_at'=>gmdate(DATE_ATOM),'passed'=>count(array_filter($retirementChecks,fn($check)=>$check['pass'])),'failed'=>count(array_filter($retirementChecks,fn($check)=>!$check['pass'])),'scope'=>'Native PHP, sodium, Argon2id, disposable SQLite, in-process HTTP route dispatch and actual CLI subprocesses. Historical migration bytes and populated rows are checked. No real SMTP, SMS, provider network, rendered browser or MySQL server validation.','checks'=>$retirementChecks];
file_put_contents(__DIR__.'/sms-retirement-service-v076-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$report['passed'],'failed'=>$report['failed']])."\n";exit($report['failed']?1:0);
