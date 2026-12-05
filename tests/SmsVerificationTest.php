<?php
declare(strict_types=1);
/** Native PHP/SQLite security tests. All delivery uses the injected fake; no real SMS is sent. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Driver,Migrator,Problem};
use Eclissi\Security\{SemaphoreSmsProvider,SmsProvider,SmsVerification};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

const SMS_TEST_PASSWORD='A reliable test passphrase 456!';
const SMS_NEW_PASSWORD='A different SMS account password 789!';
$smsChecks=[];
function smsTest(string $name,callable $fn):void {
    global $smsChecks;
    try{$fn();$smsChecks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$smsChecks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function smsEq(mixed $actual,mixed $expected,string $message='Values differ'):void {if($actual!==$expected)throw new RuntimeException($message);}
function smsTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function smsDeny(callable $fn,string $type):Problem {
    try{$fn();}catch(Problem $e){smsEq($e->type,$type,'Expected '.$type.', got '.$e->type);return $e;}
    throw new RuntimeException('Expected '.$type);
}
final class SmsFakeProvider implements SmsProvider {
    public array $messages=[];
    public bool $fail=false;
    public function __construct(private Database $db){}
    public function send(#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code):void {
        smsTrue(!$this->db->inTransaction(),'Provider network call occurred inside a database transaction.');
        smsTrue(preg_match('/^\+639[0-9]{9}$/D',$phone)===1,'Provider received a noncanonical number.');
        smsTrue(preg_match('/^[0-9]{6}$/D',$code)===1,'Provider received an invalid code.');
        $this->messages[]=['phone'=>$phone,'code'=>$code];
        if($this->fail)throw new RuntimeException('SYNTHETIC_PRIVATE_PROVIDER_BODY '.$phone.' '.$code);
    }
    public function lastCode():string {smsTrue($this->messages!==[],'No fake SMS was dispatched.');return $this->messages[array_key_last($this->messages)]['code'];}
}
function smsFixture(array $extra=[],bool $fresh=false):array {
    $f=new Fixture();$cfg=new Config([...$f->app->config->all(),'SMS_PROVIDER'=>'semaphore','SMS_SEMAPHORE_API_KEY'=>'synthetic-private-api-key','SMS_SENDER_NAME'=>'Eclissi',...$extra]);
    $db=$fresh?new Database(new SqlitePdoDriver()):$f->app->db;
    if($fresh){Migrator::migrate($db,$cfg);$f->users=[];}else $db->update('system_state',1,['bootstrap_complete'=>1]);
    $provider=new SmsFakeProvider($db);$f->app=new Application($cfg,$db,$f->clock,new TestFactors(),$provider);
    return [$f,$provider];
}
function smsCount(Fixture $f,string $table,string $where='1=1',array $params=[]):int {return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table.' WHERE '.$where,$params)['n'];}
function smsNoDelivery(Fixture $f,callable $request):array {
    $before=$f->app->db->rows('SELECT * FROM sms_outbox ORDER BY id');$challenges=$f->app->db->rows('SELECT * FROM sms_challenges ORDER BY id');$response=$request();
    smsEq($f->app->db->rows('SELECT * FROM sms_outbox ORDER BY id'),$before,'A denied public request changed a delivery job.');
    smsEq($f->app->db->rows('SELECT * FROM sms_challenges ORDER BY id'),$challenges,'A denied public request superseded a legitimate challenge.');
    smsEq(strlen($response['challenge_id']),43);smsEq($response['expires_seconds'],300);smsEq($response['resend_after_seconds'],60);return $response;
}
function smsRow(Fixture $f,string $id):array {return $f->app->db->one('SELECT * FROM sms_challenges WHERE id=?',[$id]);}
function smsWrong(string $code):string {return $code==='000000'?'111111':'000000';}
function smsRegistration(Fixture $f,SmsFakeProvider $provider,string $email='newstaff@example.test',string $phone='09171234567',string $context='sms-browser'):array {
    $request=$f->app->sms->request(['purpose'=>'registration','email'=>$email,'phone'=>$phone],$context,'registration-ip');
    $f->app->sms->dispatch();$verified=$f->app->sms->verify(['challenge_id'=>$request['challenge_id'],'code'=>$provider->lastCode()],$context,'verification-ip');
    return [...$verified,'request'=>$request];
}
function smsSignup(Fixture $f,string $email='newstaff@example.test',string $username='newstaff'):int {
    return $f->app->db->insert('staff_signups',['email'=>$email,'email_key'=>strtolower($email),'full_name'=>'Synthetic employee','username'=>$username,'requested_role'=>'cashier','created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
}
function smsSeedPhone(Fixture $f,string $who='cashier',string $phone='+639171234567'):void {
    $id=$f->users[$who];$f->app->db->insert('staff_verified_phones',['id'=>$id,'phone_key'=>$f->app->crypto->digest('sms-phone:'.$phone),'phone_ciphertext'=>$f->app->crypto->encrypt($phone,'sms-phone:'.$id),'verified_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
}
function smsMail(Fixture $f):array {
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));$items=[];
    foreach($f->app->db->rows('SELECT * FROM email_outbox WHERE ciphertext IS NOT NULL ORDER BY created_at,id')as $row)$items[]=json_decode(sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys),true,32,JSON_THROW_ON_ERROR);
    return $items;
}
function smsLink(Fixture $f,string $email,string $purpose):string {
    $latest=null;
    foreach(smsMail($f)as $mail)if($mail['recipient']===$email&&$mail['purpose']==='account_link'&&$mail['details']['action']===$purpose&&(!$latest||$mail['details']['link_id']>$latest['details']['link_id']))$latest=$mail;
    smsTrue($latest!==null,'Expected an encrypted email link.');parse_str((string)parse_url($latest['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}
function smsForm(string $email='newstaff@example.test',string $username='newstaff'):array {return ['kind'=>'employee','full_name'=>'Synthetic employee','username'=>$username,'email'=>$email,'requested_role'=>'cashier'];}
function smsPassword(string $proof):array {return ['proof'=>$proof,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD];}
function smsPublicFailure(Fixture $f,string $challenge,string $context,string $ip='public-check-ip',?string $code=null):array {
    if($code===null){
        $job=$f->app->db->one('SELECT ciphertext FROM sms_outbox WHERE challenge_id=?',[$challenge]);
        if($job&&$job['ciphertext']!==null){$payload=json_decode($f->app->crypto->decrypt($job['ciphertext'],'sms-delivery:'.$challenge),true,8,JSON_THROW_ON_ERROR);$code=smsWrong($payload['code']);}
        else $code='000000';
    }
    $error=smsDeny(fn()=>$f->app->sms->verify(['challenge_id'=>$challenge,'code'=>$code],$context,$ip),'INVALID_CODE');
    return ['type'=>$error->type,'status'=>$error->status,'message'=>$error->getMessage(),'details'=>$error->details];
}
function smsComparableRequest(array $response):array {unset($response['challenge_id']);return $response;}
function smsIdentitySnapshot(Fixture $f):array {
    $snapshot=[];
    foreach(['staff','staff_signups','staff_verified_phones','sms_registration_phones','sms_verification_grants','sms_challenges','sms_outbox','account_links','authentication_sessions','audit_events','email_outbox','system_state']as $table)$snapshot[$table]=$f->app->db->rows('SELECT * FROM '.$table.' ORDER BY id');
    return $snapshot;
}

smsTest('Disabled is the default; broken configured SMS fails closed and status sends nothing',function(){
    $f=new Fixture();smsEq($f->app->sms->options()['enabled'],false);smsEq($f->app->sms->options()['registration_required'],false);smsEq($f->app->sms->dispatch()['enabled'],false);
    foreach([['SMS_PROVIDER'=>'invalid'],['SMS_SEMAPHORE_API_KEY'=>''],['SMS_SENDER_NAME'=>'bad sender']]as $extra){
        [$f,$provider]=smsFixture($extra);$options=$f->app->sms->options();smsEq($options['enabled'],false);smsEq($options['registration_required'],true);smsEq($options['unavailable'],true);
        smsDeny(fn()=>$f->app->sms->request(['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'],'ctx','ip'),'SMS_CONFIG');
        smsEq($f->app->sms->status()['queue']['pending'],0);smsEq($provider->messages,[]);
        smsDeny(fn()=>$f->app->onboarding->register(smsForm(),'ctx','ip'),'SMS_CONFIG');smsEq(smsCount($f,'staff_signups'),0);
    }
});

smsTest('Only correctly normalized Philippine mobile numbers are accepted',function(){
    foreach(['09171234567','+639171234567','639171234567','(0917) 123-4567','+63 917 123 4567']as $number)smsEq(SmsVerification::normalizePhone($number),'+639171234567');
    foreach(['','9171234567','+14155552671','0917123456','091712345678','+63++9171234567','0917\n1234567','0917/1234567',9171234567,null]as $number)smsDeny(fn()=>SmsVerification::normalizePhone($number),'VALIDATION');
});

smsTest('Requests only queue encrypted delivery; dispatch sends once outside a transaction and purges payloads',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$r=$a->sms->request(['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'],'ctx','ip');
    smsEq($provider->messages,[]);smsEq($r['expires_seconds'],300);smsEq($r['resend_after_seconds'],60);smsEq(strlen($r['challenge_id']),43);
    $challenge=smsRow($f,$r['challenge_id']);$job=$a->db->one('SELECT * FROM sms_outbox');
    smsTrue($job['ciphertext']!==null&&!str_contains($job['ciphertext'],'09171234567'));smsTrue(!str_contains(json_encode($challenge),'+639171234567'));
    smsTrue(!array_key_exists('code',$challenge)&&!array_key_exists('phone',$challenge));smsEq(strlen($challenge['code_hash']),64);
    smsEq($a->sms->dispatch()['sent'],1);smsEq(count($provider->messages),1);smsEq($a->db->one('SELECT ciphertext FROM sms_outbox')['ciphertext'],null);
    smsEq($a->sms->dispatch()['attempted'],0);smsEq(count($provider->messages),1);smsEq($a->sms->status()['queue']['sent'],1);
    $v=$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'ctx','verify-ip');smsEq($v['purpose'],'registration');smsEq(strlen($v['proof']),43);
    $audit=json_encode($a->db->rows('SELECT * FROM audit_events'));smsTrue(!str_contains($audit,$v['proof'])&&!str_contains($audit,'+639171234567'));
    $a->audit->verify();
});

smsTest('Codes expire at exactly five minutes and a successful code is single-use',function(){
    [$f,$provider]=smsFixture();$r=$f->app->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'ctx','ip');$f->app->sms->dispatch();$code=$provider->lastCode();
    $f->clock->advance(300);smsDeny(fn()=>$f->app->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip'),'INVALID_CODE');smsEq(smsCount($f,'sms_verification_grants'),0);
    $r=$f->app->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'ctx','ip');$f->app->sms->dispatch();$code=$provider->lastCode();
    $f->clock->advance(299);$f->app->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip');smsDeny(fn()=>$f->app->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip'),'INVALID_CODE');
});

smsTest('Wrong attempts commit, survive resends and browser changes, and block paid resends after five',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$r=$a->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'ctx','ip');$a->sms->dispatch();$code=$provider->lastCode();
    for($i=0;$i<3;$i++){$e=smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>smsWrong($code)],'ctx','verify-ip'),'INVALID_CODE');smsTrue(!array_key_exists('attempts_remaining',$e->details));smsEq((int)$a->db->one('SELECT MAX(failures) AS n FROM sms_code_budgets')['n'],$i+1);}
    smsEq((int)smsRow($f,$r['challenge_id'])['attempts'],3);
    $f->clock->advance(61);$next=$a->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'other-browser','ip');$a->sms->dispatch();$nextCode=$provider->lastCode();
    smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip'),'INVALID_CODE');
    for($i=0;$i<2;$i++)$e=smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$next['challenge_id'],'code'=>smsWrong($nextCode)],'other-browser','verify-ip'),'INVALID_CODE');
    smsEq((int)$a->db->one('SELECT MAX(failures) AS n FROM sms_code_budgets')['n'],5);smsEq($e->details['retryable'],true);smsTrue(!array_key_exists('attempts_remaining',$e->details)&&!array_key_exists('retry_after_seconds',$e->details));
    smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$next['challenge_id'],'code'=>$nextCode],'other-browser','verify-ip'),'INVALID_CODE');
    $f->clock->advance(61);$before=smsCount($f,'sms_outbox');smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>'different@example.test','phone'=>'09171234567'],'third-browser','other-ip'));smsEq(smsCount($f,'sms_outbox'),$before);
    smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09181234567'],'fourth-browser','another-ip'));smsEq(smsCount($f,'sms_outbox'),$before);
    $f->clock->advance(3601);$fresh=$a->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'ctx','ip');$a->sms->dispatch();smsEq($a->sms->verify(['challenge_id'=>$fresh['challenge_id'],'code'=>$provider->lastCode()],'ctx','verify-ip')['purpose'],'registration');
});

smsTest('Context, purpose and deployment epoch cannot be exchanged between verification paths',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$r=$a->sms->request(['purpose'=>'registration','email'=>'a@example.test','phone'=>'09171234567'],'ctx','ip');$a->sms->dispatch();$code=$provider->lastCode();
    smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'other-context','verify-ip'),'INVALID_CODE');smsEq((int)smsRow($f,$r['challenge_id'])['attempts'],0);
    $v=$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip');smsDeny(fn()=>$a->sms->reset(smsPassword($v['proof']),'ctx','reset-ip'),'INVALID_PROOF');
    $signup=smsSignup($f,'a@example.test');smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->attachRegistration($signup,$v['proof'],'a@example.test','other-context')),'INVALID_PROOF');
    $different=new Application(new Config([...$a->config->all(),'DEPLOYMENT_EPOCH'=>'different-epoch']),$a->db,$f->clock,new TestFactors(),$provider);
    smsDeny(fn()=>$a->db->transaction(fn()=>$different->sms->attachRegistration($signup,$v['proof'],'a@example.test','ctx')),'INVALID_PROOF');
});

smsTest('Registration proof binds one signup and email, supports identical retry, and expires after five minutes',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$v=smsRegistration($f,$provider);$signup=smsSignup($f);$other=smsSignup($f,'other@example.test','otherstaff');
    smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->attachRegistration($other,$v['proof'],'other@example.test','sms-browser')),'INVALID_PROOF');
    for($i=0;$i<2;$i++)$a->db->transaction(fn()=>$a->sms->attachRegistration($signup,$v['proof'],'newstaff@example.test','sms-browser'));
    smsEq(smsCount($f,'sms_registration_phones'),1);smsTrue($a->db->one('SELECT consumed_at FROM sms_verification_grants')['consumed_at']!==null);
    smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->attachRegistration($other,$v['proof'],'newstaff@example.test','sms-browser')),'INVALID_PROOF');
    $f->clock->advance(300);smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->attachRegistration($signup,$v['proof'],'newstaff@example.test','sms-browser')),'INVALID_PROOF');
});

smsTest('A rolled-back signup does not consume proof; phone verification alone grants no employee access',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$v=smsRegistration($f,$provider);$signup=smsSignup($f);
    try{$a->db->transaction(function()use($a,$signup,$v){$a->sms->attachRegistration($signup,$v['proof'],'newstaff@example.test','sms-browser');throw new RuntimeException('Synthetic account save failure');});}catch(RuntimeException $e){smsEq($e->getMessage(),'Synthetic account save failure');}
    smsEq(smsCount($f,'sms_registration_phones'),0);smsEq($a->db->one('SELECT consumed_at FROM sms_verification_grants')['consumed_at'],null);
    smsEq(smsCount($f,'staff'),6);smsEq(smsCount($f,'authentication_sessions'),0);$a->db->transaction(fn()=>$a->sms->attachRegistration($signup,$v['proof'],'newstaff@example.test','sms-browser'));
    smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->completeRegistration($signup,$f->users['cashier'],'sms-browser')),'INVALID_PROOF');
    $unverified=$a->db->insert('staff',['full_name'=>'Unverified synthetic employee','username'=>'unverifiedstaff','email'=>'newstaff@example.test','email_key'=>'newstaff@example.test','password_hash'=>$a->db->record('staff',$f->users['cashier'])['password_hash'],'role_id'=>2,'status'=>'pending','created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->completeRegistration($signup,$unverified,'sms-browser')),'INVALID_PROOF');smsEq(smsCount($f,'staff_verified_phones'),0);
});

smsTest('Employee registration still requires email and independent approval after the phone proof',function(){
    [$f,$provider]=smsFixture();$a=$f->app;smsDeny(fn()=>$a->onboarding->register(smsForm(),'sms-browser','registration-ip'),'SMS_PROOF_REQUIRED');smsEq(smsCount($f,'staff_signups'),0);
    $f->clock->advance(61);$v=smsRegistration($f,$provider);$a->onboarding->register([...smsForm(),'phone_proof'=>$v['proof']],'sms-browser','registration-ip');
    smsEq(smsCount($f,'staff'),6);smsEq(smsCount($f,'staff_verified_phones'),0);
    $token=smsLink($f,'newstaff@example.test','staff_signup');$out=$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'sms-browser','complete-ip');
    smsEq($out['awaiting_approval'],true);smsEq($out['logout'],true);$staff=$a->db->one("SELECT * FROM staff WHERE username='newstaff'");smsEq($staff['status'],'pending');smsEq((int)$staff['is_owner'],0);smsEq(smsCount($f,'staff_verified_phones','id=?',[$staff['id']]),1);
    smsDeny(fn()=>$a->identity->login(['username'=>'newstaff','password'=>SMS_NEW_PASSWORD],'login-browser','login-ip'),'ACCOUNT_PENDING');$a->audit->verify();
});

smsTest('Pending employees can repeat phone and email setup without replacing trusted phone early',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$v=smsRegistration($f,$provider);$a->onboarding->register([...smsForm(),'phone_proof'=>$v['proof']],'sms-browser','register-ip');$token=smsLink($f,'newstaff@example.test','staff_signup');
    $a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'sms-browser','complete-ip');$staff=$a->db->one("SELECT * FROM staff WHERE username='newstaff'");$old=$a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$staff['id']]);
    $f->clock->advance(61);$v=smsRegistration($f,$provider,'newstaff@example.test','09181234567');$a->onboarding->register([...smsForm(),'phone_proof'=>$v['proof']],'sms-browser','register-ip');
    smsEq($a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$staff['id']]),$old);smsEq(smsCount($f,'staff'),7);
    $token=smsLink($f,'newstaff@example.test','staff_signup');$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'sms-browser','complete-ip');
    $phone=$a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$staff['id']]);smsTrue($phone['phone_key']!==$old['phone_key']);smsEq($a->db->record('staff',(int)$staff['id'])['status'],'pending');smsEq(smsCount($f,'staff'),7);smsEq(smsCount($f,'sms_verification_grants','bound_signup_id IS NOT NULL'),2);
});

smsTest('Fresh owner creation remains bound to the installer mailbox and the email link',function(){
    [$f,$provider]=smsFixture(['BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test'],true);$a=$f->app;
    $bad=smsRegistration($f,$provider,'other@example.test');$a->onboarding->register(['kind'=>'owner','full_name'=>'Synthetic owner','username'=>'owner','email'=>'other@example.test','phone_proof'=>$bad['proof']],'sms-browser','register-ip');smsEq(smsCount($f,'staff'),0);smsEq(smsCount($f,'staff_signups'),0);smsEq(smsCount($f,'email_outbox'),0);
    $f->clock->advance(61);$v=smsRegistration($f,$provider,'firstowner@example.test');$a->onboarding->register(['kind'=>'owner','full_name'=>'Synthetic owner','username'=>'owner','email'=>'firstowner@example.test','phone_proof'=>$v['proof']],'sms-browser','register-ip');smsEq(smsCount($f,'staff'),0);
    $token=smsLink($f,'firstowner@example.test','owner_setup');$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'sms-browser','complete-ip');$owner=$a->db->one('SELECT * FROM staff');
    smsEq((int)$owner['is_owner'],1);smsEq($owner['status'],'active');smsEq(smsCount($f,'staff_verified_phones'),1);smsEq((int)$a->db->record('system_state',1)['bootstrap_complete'],1);smsEq(smsCount($f,'authentication_sessions'),0);
});

smsTest('New invited owners need phone proof; existing employee promotions retain separate invitation authorization',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$a->ownerAccess->invite($f->actor('owner1'),['email'=>'invited@example.test','reason'=>'Synthetic owner invitation'],'owner-ip');$token=smsLink($f,'invited@example.test','owner_invite');
    $data=['token'=>$token,'full_name'=>'Invited synthetic owner','username'=>'invitedowner','password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD];
    smsDeny(fn()=>$a->onboarding->complete($data,'owner-browser','complete-ip'),'SMS_PROOF_REQUIRED');smsEq(smsCount($f,'staff'),6);smsTrue($a->mail->inspectLink($token)!==null);
    $v=smsRegistration($f,$provider,'invited@example.test','09171234567','owner-browser');$a->onboarding->complete([...$data,'phone_proof'=>$v['proof']],'owner-browser','complete-ip');
    smsEq(smsCount($f,'staff','is_owner=1'),3);smsEq(smsCount($f,'staff_verified_phones'),1);
    $f->clock->advance(61);$a->ownerAccess->invite($f->actor('owner1'),['email'=>'cashier@example.test','reason'=>'Synthetic promotion'],'owner-ip');$existing=smsLink($f,'cashier@example.test','owner_invite');
    $a->onboarding->complete(['token'=>$existing,'current_password'=>SMS_TEST_PASSWORD],'existing-browser','complete-ip');smsEq((int)$a->db->record('staff',$f->users['cashier'])['is_owner'],1);smsEq(smsCount($f,'staff_verified_phones'),1);
});

smsTest('Ordinary profile and emergency contacts never become trusted recovery destinations',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$id=$f->users['cashier'];$a->db->insert('staff_profiles',['id'=>$id,'contact_ciphertext'=>$a->crypto->encrypt(Crypto::canonical(['phone'=>'09171234567','emergency_phone'=>'09181234567']),'staff-contact:'.$id),'updated_at'=>$f->clock->now()]);
    smsEq($a->sms->profile($f->actor('cashier'))['verified'],false);$r=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'reset-browser','reset-ip');smsEq((int)smsRow($f,$r['challenge_id'])['is_decoy'],1);smsEq($a->sms->dispatch()['sent'],0);smsEq($provider->messages,[]);
});

smsTest('Unknown, dormant, unverified and quarantined recovery requests use the same public response and decoys',function(){
    foreach(['missing','inactive','unverified','quarantined','no_phone']as $kind){
        [$f,$provider]=smsFixture();$a=$f->app;$id=$f->users['cashier'];if($kind!=='no_phone')smsSeedPhone($f);
        if($kind==='inactive')$a->db->update('staff',$id,['status'=>'inactive']);if($kind==='unverified')$a->db->update('staff',$id,['email_verified_at'=>null]);if($kind==='quarantined')$a->db->update('staff',$id,['quarantine_until'=>$f->clock->after(3600)]);
        $r=$a->sms->request(['purpose'=>'password_reset','identifier'=>$kind==='missing'?'absent-user':'cashier'],'reset-browser','reset-ip');smsEq($r['expires_seconds'],300);smsEq($r['resend_after_seconds'],60);smsTrue(!array_key_exists('masked_phone',$r));smsEq((int)smsRow($f,$r['challenge_id'])['is_decoy'],1);smsEq(smsCount($f,'sms_outbox'),0);
        $e=smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>'123456'],'reset-browser','verify-ip'),'INVALID_CODE');smsEq($e->details['retryable'],true);smsTrue(!array_key_exists('attempts_remaining',$e->details));smsEq($a->sms->dispatch()['sent'],0);smsEq($provider->messages,[]);
    }
});

smsTest('Every failed public verification has one response even for absent, exhausted, expired and aliased accounts',function(){
    [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f);$known=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'known-context','known-ip');
    $job=$a->db->one('SELECT ciphertext FROM sms_outbox WHERE challenge_id=?',[$known['challenge_id']]);$code=json_decode($a->crypto->decrypt($job['ciphertext'],'sms-delivery:'.$known['challenge_id']),true)['code'];
    $unknown=$a->sms->request(['purpose'=>'password_reset','identifier'=>'not-an-account'],'unknown-context','unknown-ip');
    $reference=smsPublicFailure($f,$unknown['challenge_id'],'unknown-context');
    smsEq(array_keys($reference['details']),['fields','retryable']);smsEq($reference['details']['retryable'],true);
    smsEq(smsPublicFailure($f,Crypto::token(),'missing-context'),$reference);smsEq(smsPublicFailure($f,$known['challenge_id'],'wrong-browser'),$reference);
    for($i=0;$i<5;$i++)smsEq(smsPublicFailure($f,$known['challenge_id'],'known-context'),$reference);
    smsEq(smsPublicFailure($f,$known['challenge_id'],'known-context','public-check-ip',$code),$reference);smsEq(smsCount($f,'sms_verification_grants'),0);
    $f->clock->advance(61);$alias=smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier@example.test'],'alias-context','alias-ip'));
    smsEq(smsPublicFailure($f,$alias['challenge_id'],'alias-context'),$reference);smsEq((int)$a->db->one('SELECT MAX(failures) AS n FROM sms_code_budgets')['n'],5);
    $f->clock->advance(300);smsEq(smsPublicFailure($f,$unknown['challenge_id'],'unknown-context'),$reference);smsEq(smsPublicFailure($f,$known['challenge_id'],'known-context'),$reference);
});

smsTest('Candidate-phone probes have equal public responses in both reset and registration directions',function(){
    $forward=[];$reverse=[];
    foreach([true,false]as $matches){
        [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f,'cashier',$matches?'+639171234567':'+639181234567');
        $candidate=$a->sms->request(['purpose'=>'registration','email'=>'probe@example.test','phone'=>'09171234567'],'probe-browser','probe-ip');
        $original=smsRow($f,$candidate['challenge_id']);$reset=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'reset-browser','reset-ip');
        $forward[]=['request'=>smsComparableRequest($reset),'failure'=>smsPublicFailure($f,$reset['challenge_id'],'reset-browser')];
        smsEq(smsRow($f,$candidate['challenge_id']),$original,'A denied recovery probe changed the legitimate registration challenge.');smsEq($provider->messages,[]);
        [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f,'cashier',$matches?'+639171234567':'+639181234567');
        $reset=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'reset-browser','reset-ip');$original=smsRow($f,$reset['challenge_id']);
        $candidate=$a->sms->request(['purpose'=>'registration','email'=>'probe@example.test','phone'=>'09171234567'],'probe-browser','probe-ip');
        $reverse[]=['request'=>smsComparableRequest($candidate),'failure'=>smsPublicFailure($f,$candidate['challenge_id'],'probe-browser')];
        smsEq(smsRow($f,$reset['challenge_id']),$original,'A denied registration probe changed the legitimate recovery challenge.');smsEq($provider->messages,[]);
    }
    smsEq($forward[0],$forward[1],'Reset exposed whether the account used the candidate phone.');smsEq($reverse[0],$reverse[1],'Registration exposed whether a reset used the candidate phone.');
});

smsTest('SMS-backed employee links reject another browser and roll back account, link, audit and phone changes',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$proof=smsRegistration($f,$provider,'newstaff@example.test','09171234567','original-browser');
    $a->onboarding->register([...smsForm(),'phone_proof'=>$proof['proof']],'original-browser','registration-ip');$token=smsLink($f,'newstaff@example.test','staff_signup');
    smsEq($a->onboarding->linkInfo(['token'=>$token],'link-info-ip')['sms']['same_browser_required'],true);$before=smsIdentitySnapshot($f);
    $error=smsDeny(fn()=>$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'other-browser','complete-ip'),'INVALID_LINK');smsTrue(str_contains($error->getMessage(),'same browser'));smsEq(smsIdentitySnapshot($f),$before);smsEq(smsCount($f,'staff_verified_phones'),0);
    $a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'original-browser','complete-ip');smsEq(smsCount($f,'staff_verified_phones'),1);smsEq($a->db->one("SELECT status FROM staff WHERE username='newstaff'")['status'],'pending');
});

smsTest('First-owner phone binding remains browser-bound even if SMS is disabled before email completion',function(){
    [$f,$provider]=smsFixture(['BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test'],true);$a=$f->app;$proof=smsRegistration($f,$provider,'firstowner@example.test','09171234567','original-browser');
    $a->onboarding->register(['kind'=>'owner','full_name'=>'Synthetic first owner','username'=>'firstowner','email'=>'firstowner@example.test','phone_proof'=>$proof['proof']],'original-browser','register-ip');$token=smsLink($f,'firstowner@example.test','owner_setup');
    $f->app=new Application(new Config([...$a->config->all(),'SMS_PROVIDER'=>'disabled']),$a->db,$f->clock,new TestFactors(),$provider);$a=$f->app;$info=$a->onboarding->linkInfo(['token'=>$token],'link-info-ip');smsEq($info['sms']['registration_required'],false);smsEq($info['sms']['same_browser_required'],true);$before=smsIdentitySnapshot($f);
    smsDeny(fn()=>$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'other-browser','complete-ip'),'INVALID_LINK');smsEq(smsIdentitySnapshot($f),$before);smsEq(smsCount($f,'staff'),0);smsEq(smsCount($f,'staff_verified_phones'),0);smsEq((int)$a->db->record('system_state',1)['bootstrap_complete'],0);
    $a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'original-browser','complete-ip');smsEq(smsCount($f,'staff','is_owner=1'),1);smsEq(smsCount($f,'staff_verified_phones'),1);
});

smsTest('Another browser cannot replace a pending employee phone or password through a restarted email signup',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$proof=smsRegistration($f,$provider,'newstaff@example.test','09171234567','original-browser');$a->onboarding->register([...smsForm(),'phone_proof'=>$proof['proof']],'original-browser','register-ip');$token=smsLink($f,'newstaff@example.test','staff_signup');
    $a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'original-browser','complete-ip');$staff=$a->db->one("SELECT * FROM staff WHERE username='newstaff'");$oldPhone=$a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$staff['id']]);
    $f->clock->advance(61);$proof=smsRegistration($f,$provider,'newstaff@example.test','09181234567','replacement-browser');$a->onboarding->register([...smsForm(),'phone_proof'=>$proof['proof']],'replacement-browser','register-ip');$token=smsLink($f,'newstaff@example.test','staff_signup');$before=smsIdentitySnapshot($f);
    smsDeny(fn()=>$a->onboarding->complete(['token'=>$token,'password'=>SMS_TEST_PASSWORD,'confirmation'=>SMS_TEST_PASSWORD],'other-browser','complete-ip'),'INVALID_LINK');smsEq(smsIdentitySnapshot($f),$before);smsEq($a->db->record('staff',(int)$staff['id'])['password_hash'],$staff['password_hash']);smsEq($a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$staff['id']]),$oldPhone);
    $a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'replacement-browser','complete-ip');smsEq(smsCount($f,'staff'),7);smsTrue($a->db->one('SELECT phone_key FROM staff_verified_phones WHERE id=?',[$staff['id']])['phone_key']!==$oldPhone['phone_key']);
});

smsTest('Email-only registration remains usable in another browser when no SMS proof was attached',function(){
    [$f,$provider]=smsFixture(['SMS_PROVIDER'=>'disabled']);$a=$f->app;$a->onboarding->register(smsForm(),'request-browser','register-ip');$token=smsLink($f,'newstaff@example.test','staff_signup');smsEq($a->onboarding->linkInfo(['token'=>$token],'link-info-ip')['sms']['same_browser_required'],false);
    $out=$a->onboarding->complete(['token'=>$token,'password'=>SMS_NEW_PASSWORD,'confirmation'=>SMS_NEW_PASSWORD],'email-browser','complete-ip');smsEq($out['awaiting_approval'],true);smsEq(smsCount($f,'staff'),7);smsEq(smsCount($f,'staff_verified_phones'),0);smsEq($provider->messages,[]);
});

smsTest('SMS password reset requires a verified destination, preserves role/status and revokes every session and stale proof',function(){
    [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f);$id=$f->users['cashier'];$before=$a->db->record('staff',$id);
    $login=$a->identity->login(['username'=>'cashier','password'=>SMS_TEST_PASSWORD],'login-browser','login-ip');$a->identity->login(['username'=>'cashier','password'=>SMS_TEST_PASSWORD],'second-browser','login-ip');
    $a->mail->issueLink('password_reset','cashier@example.test','email-ip',$before);$link=smsLink($f,'cashier@example.test','password_reset');
    $r=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier@example.test'],'reset-browser','reset-ip');$a->sms->dispatch();$proof=$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'reset-browser','verify-ip')['proof'];
    $stale=$a->sms->requestPhone($f->actor('cashier'),['phone'=>'09181234567','current_password'=>SMS_TEST_PASSWORD],'change-browser','change-ip');
    smsDeny(fn()=>$a->sms->reset(['proof'=>$proof,'password'=>SMS_NEW_PASSWORD,'confirmation'=>'mismatch'],'reset-browser','reset-ip'),'VALIDATION');
    $result=$a->sms->reset(smsPassword($proof),'reset-browser','reset-ip');smsEq($result['logout'],true);$after=$a->db->record('staff',$id);smsTrue($a->crypto->passwordMatches(SMS_NEW_PASSWORD,$after['password_hash']));smsEq($after['role_id'],$before['role_id']);smsEq($after['is_owner'],$before['is_owner']);smsEq($after['status'],$before['status']);
    smsEq(smsCount($f,'authentication_sessions','staff_id=? AND revoked_at IS NULL',[$id]),0);smsDeny(fn()=>$a->identity->current($login['session_token'],'login-browser'),'LOGIN_REQUIRED');smsDeny(fn()=>$a->mail->inspectLink($link),'INVALID_LINK');smsDeny(fn()=>$a->sms->reset(smsPassword($proof),'reset-browser','reset-ip'),'INVALID_PROOF');smsEq($a->sms->dispatch()['sent'],0);
    smsEq(smsRow($f,$stale['challenge_id'])['status'],'superseded');smsTrue((bool)array_filter(smsMail($f),fn($m)=>$m['recipient']==='cashier@example.test'&&$m['purpose']==='security_notice'));$a->audit->verify();
});

smsTest('Recovery grants expire and become invalid after access or verified-phone changes',function(){
    foreach(['expiry','access','phone','inactive']as $kind){
        [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f);$r=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'ctx','ip');$a->sms->dispatch();$v=$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'ctx','verify-ip');$id=$f->users['cashier'];
        if($kind==='expiry')$f->clock->advance(300);if($kind==='access')$a->db->update('staff',$id,['access_version'=>2]);if($kind==='phone')$a->db->update('staff_verified_phones',$id,['record_version'=>2]);if($kind==='inactive')$a->db->update('staff',$id,['status'=>'inactive']);
        smsDeny(fn()=>$a->sms->reset(smsPassword($v['proof']),'ctx','reset-ip'),'INVALID_PROOF');smsTrue($a->crypto->passwordMatches(SMS_TEST_PASSWORD,$a->db->record('staff',$id)['password_hash']));
    }
});

smsTest('Phone changes require normal-session password proof and cannot be verified by another account or public endpoint',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$actor=$f->actor('cashier');$data=['phone'=>'09171234567','current_password'=>SMS_TEST_PASSWORD];
    smsDeny(fn()=>$a->sms->requestPhone([...$actor,'scope'=>'pos'],$data,'ctx','ip'),'BACKOFFICE_REQUIRED');smsDeny(fn()=>$a->sms->profile([...$actor,'scope'=>'pos']),'BACKOFFICE_REQUIRED');smsDeny(fn()=>$a->sms->requestPhone($actor,[...$data,'current_password'=>'incorrect'],'ctx','ip'),'PASSWORD');
    $r=$a->sms->requestPhone($actor,$data,'ctx','ip');$a->sms->dispatch();$code=$provider->lastCode();smsDeny(fn()=>$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip'),'INVALID_CODE');smsDeny(fn()=>$a->sms->verifyPhone($f->actor('lead'),['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip'),'INVALID_CODE');
    $privateError=smsDeny(fn()=>$a->sms->verifyPhone($actor,['challenge_id'=>$r['challenge_id'],'code'=>smsWrong($code)],'ctx','verify-ip'),'INVALID_CODE');smsEq($privateError->details['attempts_remaining'],4);smsEq($privateError->details['retryable'],true);
    $login=$a->identity->login(['username'=>'cashier','password'=>SMS_TEST_PASSWORD],'login-browser','login-ip');$r=$a->sms->verifyPhone($actor,['challenge_id'=>$r['challenge_id'],'code'=>$code],'ctx','verify-ip');smsEq($r['logout'],true);smsDeny(fn()=>$a->identity->current($login['session_token'],'login-browser'),'LOGIN_REQUIRED');
    $profile=$a->sms->profile($f->actor('cashier'));smsEq($profile['verified'],true);smsEq($profile['masked_phone'],'+63 ••• ••• 4567');smsTrue(!str_contains(json_encode($profile),'9171234567'));smsTrue((bool)array_filter(smsMail($f),fn($m)=>$m['purpose']==='security_notice'));
});

smsTest('A verified phone belongs to one staff account and failed changes leave the old number intact',function(){
    [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f,'cashier');smsSeedPhone($f,'lead','+639181234567');$old=$a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$f->users['lead']]);
    smsDeny(fn()=>$a->sms->requestPhone($f->actor('lead'),['phone'=>'09171234567','current_password'=>SMS_TEST_PASSWORD],'ctx','ip'),'PHONE_UNAVAILABLE');smsEq($a->db->one('SELECT * FROM staff_verified_phones WHERE id=?',[$f->users['lead']]),$old);smsEq($provider->messages,[]);
    $error=null;try{$a->db->update('staff_verified_phones',$f->users['lead'],['phone_key'=>$a->crypto->digest('sms-phone:+639171234567')]);}catch(Throwable $e){$error=$e;}smsTrue($error!==null,'Database uniqueness must reject a second owner of the number.');
});

smsTest('Provider failures are redacted, consume committed allowance and never retry automatically',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$provider->fail=true;$r=$a->sms->request(['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'],'ctx','ip');$result=$a->sms->dispatch();
    smsEq($result['failed'],1);smsTrue(!str_contains(json_encode($result),'SYNTHETIC_PRIVATE_PROVIDER_BODY'));smsEq($a->db->one('SELECT ciphertext FROM sms_outbox')['ciphertext'],null);smsEq($a->sms->dispatch()['attempted'],0);smsEq(count($provider->messages),1);
    smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'],'ctx','ip'));smsTrue((int)$a->db->one('SELECT SUM(count) AS n FROM rate_limits')['n']>0);
    // A response timeout is ambiguous: a correctly received code is still usable until expiry.
    smsEq($a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'ctx','verify-ip')['purpose'],'registration');
});

smsTest('Expired, superseded and interrupted delivery jobs are purged without duplicate sends',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$data=['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'];$r=$a->sms->request($data,'ctx','ip');$f->clock->advance(61);$next=$a->sms->request($data,'ctx','ip');smsEq($a->sms->status()['queue']['cancelled'],1);smsEq($a->sms->dispatch()['sent'],1);smsEq(count($provider->messages),1);
    $f->clock->advance(61);$pending=$a->sms->request($data,'ctx','ip');$job=$a->db->one('SELECT * FROM sms_outbox WHERE challenge_id=?',[$pending['challenge_id']]);$a->db->update('sms_outbox',(int)$job['id'],['status'=>'attempting','attempt_started_at'=>$f->clock->now()]);smsEq($a->sms->dispatch()['attempted'],0);
    $f->clock->advance(300);smsEq($a->sms->dispatch()['expired'],1);smsEq($a->db->record('sms_outbox',(int)$job['id'])['ciphertext'],null);smsEq(count($provider->messages),1);
    $r=$a->sms->request($data,'ctx','ip');$f->clock->advance(300);smsEq($a->sms->dispatch()['expired'],1);smsEq(count($provider->messages),1);
    $r=$a->sms->request($data,'ctx','ip');$job=$a->db->one('SELECT * FROM sms_outbox WHERE challenge_id=?',[$r['challenge_id']]);$a->db->update('sms_outbox',(int)$job['id'],['ciphertext'=>'invalid encrypted bytes']);smsEq($a->sms->dispatch()['failed'],1);smsEq(count($provider->messages),1);smsEq($a->db->record('sms_outbox',(int)$job['id'])['ciphertext'],null);
    [$f,$provider]=smsFixture();$a=$f->app;$a->sms->request($data,'ctx','ip');$f->clock->advance(300);
    $disabled=new Application(new Config([...$a->config->all(),'SMS_PROVIDER'=>'disabled']),$a->db,$f->clock,new TestFactors(),$provider);$result=$disabled->sms->dispatch();smsEq($result['enabled'],false);smsEq($result['expired'],1);smsEq($a->db->one('SELECT ciphertext FROM sms_outbox')['ciphertext'],null);smsEq($provider->messages,[]);
});

smsTest('Queued recovery is cancelled if account eligibility changes before delivery',function(){
    [$f,$provider]=smsFixture();$a=$f->app;smsSeedPhone($f);$r=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'ctx','ip');$a->db->update('staff',$f->users['cashier'],['access_version'=>2]);smsEq($a->sms->dispatch()['cancelled'],1);smsEq($provider->messages,[]);smsEq($a->db->one('SELECT ciphertext FROM sms_outbox')['ciphertext'],null);
});

smsTest('Hourly and daily global caps remain effective across different IPs, accounts and numbers',function(){
    [$f,$provider]=smsFixture();$a=$f->app;
    for($i=1;$i<=40;$i++)$a->sms->request(['purpose'=>'registration','email'=>'hour'.$i.'@example.test','phone'=>'+63917'.str_pad((string)$i,7,'0',STR_PAD_LEFT)],'ctx-'.$i,'ip-'.$i);
    smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>'over-hour@example.test','phone'=>'+639181000000'],'other-context','other-ip'));smsEq(smsCount($f,'sms_outbox'),40);smsEq($provider->messages,[]);
    [$f,$provider]=smsFixture();$a=$f->app;$sent=0;
    for($hour=0;$hour<3;$hour++){
        $count=$hour<2?40:20;
        for($i=0;$i<$count;$i++){$sent++;$a->sms->request(['purpose'=>'registration','email'=>'person'.$sent.'@example.test','phone'=>'+63917'.str_pad((string)$sent,7,'0',STR_PAD_LEFT)],'ctx-'.$sent,'ip-'.$sent);}
        if($hour<2)$f->clock->advance(3601);
    }
    smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>'over-day@example.test','phone'=>'+639181000001'],'other-context','other-ip'));smsEq(smsCount($f,'sms_outbox'),100);smsEq($provider->messages,[]);
});

smsTest('IP, account, number and one-minute cooldown limits cannot be bypassed by varying the other dimensions',function(){
    foreach(['ip'=>10,'account'=>5,'phone'=>5]as $scope=>$limit){
        [$f,$provider]=smsFixture();$a=$f->app;
        for($i=1;$i<=$limit;$i++){
            $phone=$scope==='phone'?'09171234567':'+63917'.str_pad((string)$i,7,'0',STR_PAD_LEFT);$email=$scope==='account'?'same@example.test':'person'.$i.'@example.test';$ip=$scope==='ip'?'same-ip':'ip-'.$i;
            $a->sms->request(['purpose'=>'registration','email'=>$email,'phone'=>$phone],'ctx-'.$i,$ip);$f->clock->advance(61);
        }
        $phone=$scope==='phone'?'09171234567':'+639181000000';$email=$scope==='account'?'same@example.test':'new@example.test';$ip=$scope==='ip'?'same-ip':'other-ip';
        smsNoDelivery($f,fn()=>$a->sms->request(['purpose'=>'registration','email'=>$email,'phone'=>$phone],'other-context',$ip));smsEq($provider->messages,[]);
    }
    [$f,$provider]=smsFixture();$a=$f->app;$data=['purpose'=>'registration','email'=>'cooldown@example.test','phone'=>'09171234567'];$a->sms->request($data,'ctx','ip');$f->clock->advance(59);smsNoDelivery($f,fn()=>$a->sms->request($data,'ctx','ip'));$f->clock->advance(1);$a->sms->request($data,'ctx','ip');smsEq(smsCount($f,'sms_outbox'),2);
});

final class SmsLockTraceDriver implements Driver {
    public array $transactions=[];private ?int $active=null;
    public function __construct(private Driver $inner){}
    public function execute(string $sql,array $params=[]):array {if($this->active!==null)$this->transactions[$this->active][]=$sql;return $this->inner->execute($sql,$params);}
    public function lastId():int{return $this->inner->lastId();}
    public function dialect():string{return $this->inner->dialect();}
    public function begin():void{$this->inner->begin();$this->transactions[]=[];$this->active=array_key_last($this->transactions);}
    public function commit():void{$this->inner->commit();$this->active=null;}
    public function rollback():void{$this->inner->rollback();$this->active=null;}
}
smsTest('Phone and recovery mutations take the shared system-state lock before account or SMS row locks',function(){
    [$f,$unused]=smsFixture();$trace=new SmsLockTraceDriver($f->app->db->driver);$db=new Database($trace);$provider=new SmsFakeProvider($db);$f->app=new Application($f->app->config,$db,$f->clock,new TestFactors(),$provider);$a=$f->app;
    $r=$a->sms->requestPhone($f->actor('cashier'),['phone'=>'09171234567','current_password'=>SMS_TEST_PASSWORD],'ctx','ip');$a->sms->dispatch();$a->sms->verifyPhone($f->actor('cashier'),['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'ctx','verify-ip');$f->clock->advance(61);
    $r=$a->sms->request(['purpose'=>'password_reset','identifier'=>'cashier'],'reset-context','reset-ip');$a->sms->dispatch();$proof=$a->sms->verify(['challenge_id'=>$r['challenge_id'],'code'=>$provider->lastCode()],'reset-context','verify-ip')['proof'];$a->sms->reset(smsPassword($proof),'reset-context','reset-ip');
    $checked=0;
    foreach($trace->transactions as $queries){
        if(!array_filter($queries,fn($sql)=>preg_match('/^(INSERT INTO|UPDATE) `?(sms_|staff_verified_phones)/',$sql)))continue;
        $checked++;smsEq($queries[0],'SELECT * FROM system_state WHERE id=1','An SMS transaction did not serialize shared state first.');
    }
    smsTrue($checked>=6,'Expected queue, claim, finish, verification and account mutation transactions.');$a->audit->verify();
});

smsTest('Request and worker APIs reject nested transactions so send budgets cannot be rolled back',function(){
    [$f,$provider]=smsFixture();$a=$f->app;$request=['purpose'=>'registration','email'=>'new@example.test','phone'=>'09171234567'];
    smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->request($request,'ctx','ip')),'TRANSACTION');smsDeny(fn()=>$a->db->transaction(fn()=>$a->sms->dispatch()),'TRANSACTION');smsEq($provider->messages,[]);smsEq(smsCount($f,'sms_outbox'),0);
});

smsTest('The new migration is additive, contains unique phone/proof constraints and translates to MySQL',function(){
    $schema=require dirname(__DIR__).'/database/014_sms_verification.php';smsEq(count($schema),6);$sql=Migrator::tableSql($schema,'mysql');smsEq(count($sql),6);
    smsTrue(str_contains(implode('\n',$schema['staff_verified_phones']),'phone_key VARCHAR(64) NOT NULL UNIQUE'));smsTrue(str_contains(implode('\n',$schema['sms_verification_grants']),'token_hash VARCHAR(64) NOT NULL UNIQUE'));
    foreach($sql as $statement){smsTrue(str_starts_with($statement,'CREATE TABLE IF NOT EXISTS'));smsTrue(str_contains($statement,'ENGINE=InnoDB'));smsTrue(!str_contains($statement,'@TEXT@')&&!str_contains($statement,'@ID@'));}
});

$smsResult=['suite'=>'SMS verification v0.7.5','generated_at'=>gmdate(DATE_ATOM),'passed'=>count(array_filter($smsChecks,fn($c)=>$c['pass'])),'failed'=>count(array_filter($smsChecks,fn($c)=>!$c['pass'])),'scope'=>'Native PHP, Argon2id, sodium and disposable SQLite with constructor-injected fake SMS provider. No real SMS, provider network, handset, browser or MySQL server validation.','checks'=>$smsChecks];
file_put_contents(__DIR__.'/sms-verification-v075-results.json',json_encode($smsResult,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['passed'=>$smsResult['passed'],'failed'=>$smsResult['failed']])."\n";exit($smsResult['failed']?1:0);
