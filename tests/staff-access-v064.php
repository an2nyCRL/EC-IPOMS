<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Migrator,Problem};
use Eclissi\Security\{Gate,MailProofs,MailWorker};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors,TestClock};

$passed=0;$failed=0;
function check(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function equal(mixed $a,mixed $b,string $message='Values differ'):void {check($a===$b,$message.'; actual '.json_encode($a).' expected '.json_encode($b));}
function denied(callable $fn,string $code):Problem {try{$fn();}catch(Problem $e){equal($e->type,$code,'Wrong rejection');return $e;}throw new RuntimeException('Operation unexpectedly allowed: '.$code);}
function test(string $name,callable $fn):void {global $passed,$failed;try{$fn();$passed++;echo "PASS $name\n";}catch(Throwable $e){$failed++;echo "FAIL $name: ".$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n";}}
function linkPayload(Application $app,Config $worker,string $recipient,?string $action=null):array {
    $found=null;$key=sodium_crypto_box_keypair_from_secretkey_and_publickey($worker->key('OUTBOX_PRIVATE_KEY'),$app->config->key('OUTBOX_PUBLIC_KEY'));
    foreach($app->db->rows("SELECT ciphertext FROM email_outbox WHERE recipient=? AND purpose='account_link' AND ciphertext IS NOT NULL",[$recipient])as $row){
        $raw=sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$key);$payload=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if($action!==null&&$payload['details']['action']!==$action)continue;
        if(!$found||$payload['details']['link_id']>$found['details']['link_id'])$found=$payload;
    }
    check($found!==null,'Expected encrypted link email');parse_str((string)parse_url($found['details']['url'],PHP_URL_QUERY),$query);$found['token']=$query['account_link'];return $found;
}
function employee(Fixture $f,string $name,string $role='cashier'):array {
    $a=$f->app;$f->clock->advance(61);
    $a->onboarding->register(['kind'=>'employee','full_name'=>ucfirst($name).' Person','username'=>$name,'email'=>$name.'@example.test','requested_role'=>$role],'request-browser','ip-'.$name);
    $payload=linkPayload($a,$f->worker,$name.'@example.test','staff_signup');
    return ['token'=>$payload['token'],'email'=>$name.'@example.test','name'=>$name];
}
function finishEmployee(Fixture $f,array $signup):array {
    $f->app->onboarding->complete(['token'=>$signup['token'],'password'=>'Personal-2026!','confirmation'=>'Personal-2026!'],'different-browser','finish-'.$signup['name']);
    return $f->app->db->one('SELECT * FROM staff WHERE username=?',[$signup['name']]);
}

$f=new Fixture();$a=$f->app;
test('Blank login fields use one uniform validation response',function()use($a){
    $e=denied(fn()=>$a->identity->login(['username'=>'','password'=>''],'ctx','test-ip'),'VALIDATION');
    equal(array_keys($e->details['fields']),['username','password']);
    $e=denied(fn()=>$a->identity->login(['username'=>'owner1','password'=>''],'ctx','test-ip'),'VALIDATION');equal(array_keys($e->details['fields']),['password']);
});
test('Whitespace-only new password fields use the same blank validation',function()use($a,$f){
    $e=denied(fn()=>$a->onboarding->changePassword($f->actor('owner1'),['current_password'=>'A reliable test passphrase 456!','password'=>str_repeat(' ',15),'confirmation'=>str_repeat(' ',15)],'blank-password-test'),'VALIDATION');
    equal(array_keys($e->details['fields']),['password','confirmation']);
});
test('Owner login is conventional password access and retains enrolled factors',function()use($a,$f){
    $before=$a->db->rows('SELECT * FROM authenticators ORDER BY id');
    $r=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],'owner-browser','login-owner');
    equal($r['scope'],'normal');$current=$a->identity->current($r['session_token'],'owner-browser');equal($current['factor_at'],$f->clock->now());
    equal($a->db->rows('SELECT * FROM authenticators ORDER BY id'),$before);
});
test('Actual role IDs remain distinct and client-forged owner fields fail',function()use($a,$f){
    equal($a->gate->user($f->users['cashier'])['role'],'cashier');equal($a->gate->user($f->users['kitchen'])['role'],'kitchen');
    equal($a->gate->user($f->users['admin'])['role'],'unassigned');
    $forged=[...$f->actor('cashier'),'role'=>'owner','is_owner'=>1,'role_id'=>1];denied(fn()=>$a->gate->owner($forged),'FORBIDDEN');
    denied(fn()=>$a->gate->check($f->actor('kitchen'),['cashier']),'FORBIDDEN');
});
test('Registration rejects effective role injection and public owner-role requests',function()use($a){
    $d=['kind'=>'employee','full_name'=>'New Person','username'=>'newperson','email'=>'new@example.test','requested_role'=>'cashier'];
    denied(fn()=>$a->onboarding->register([...$d,'is_owner'=>1],'ctx','inject'),'INPUT');
    denied(fn()=>$a->onboarding->register([...$d,'requested_role'=>'owner'],'ctx','inject'),'INPUT');
});
$signup=employee($f,'newcash','cashier');
test('Registration email is a single hashed link with exactly 300 seconds validity',function()use($a,$f,$signup){
    $p=linkPayload($a,$f->worker,$signup['email']);check(!isset($p['details']['code']));equal(strlen($p['token']),43);
    $r=$a->mail->inspectLink($signup['token']);equal(strtotime($r['expires_at'].' UTC')-strtotime($r['created_at'].' UTC'),300);
    equal($r['token_hash'],$a->crypto->digest($signup['token']));check(!str_contains(json_encode($r),$signup['token']),'Raw token leaked into link record');
});
test('Repeated link previews never consume the link',function()use($a,$signup){
    $a->onboarding->linkInfo(['token'=>$signup['token']],'preview');$a->onboarding->linkInfo(['token'=>$signup['token']],'preview');
    equal($a->mail->inspectLink($signup['token'])['consumed_at'],null);
});
test('Short or overlong passwords are rejected without burning the email link',function()use($a,$signup){
    foreach([str_repeat('a',5),str_repeat('a',16)]as $password){$e=denied(fn()=>$a->onboarding->complete(['token'=>$signup['token'],'password'=>$password,'confirmation'=>$password],'other','invalid-password'),'VALIDATION');check(isset($e->details['fields']['password']));}
    equal($a->mail->inspectLink($signup['token'])['consumed_at'],null);
});
$newUser=null;
test('Cross-browser completion verifies email but waits for owner approval',function()use($f,$a,$signup,&$newUser){
    $newUser=finishEmployee($f,$signup);equal($newUser['status'],'pending');check($newUser['email_verified_at']!==null);
    denied(fn()=>$a->identity->login(['username'=>$signup['name'],'password'=>'Personal-2026!'],'new-browser','new-login'),'ACCOUNT_PENDING');
    denied(fn()=>$a->onboarding->complete(['token'=>$signup['token'],'password'=>'Personal-2026!','confirmation'=>'Personal-2026!'],'other','replay'),'INVALID_LINK');
});
test('Only an owner approves the role, with optimistic concurrency',function()use($a,$f,&$newUser){
    $d=['staff_id'=>$newUser['id'],'version'=>1,'decision'=>'approve','role'=>'kitchen'];
    denied(fn()=>$a->onboarding->reviewStaff($f->actor('lead'),$d),'FORBIDDEN');
    $a->onboarding->reviewStaff($f->actor('owner1'),$d);$newUser=$a->gate->user((int)$newUser['id']);equal($newUser['role'],'kitchen');equal($newUser['status'],'active');
    denied(fn()=>$a->onboarding->reviewStaff($f->actor('owner1'),$d),'STALE_RECORD');
});
test('Read-only inventory roles cannot gain stock-writing or financial report permissions',function()use($f,$a){
    $s=employee($f,'stockviewer','inventory_viewer');$u=finishEmployee($f,$s);$a->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$u['id'],'version'=>1,'decision'=>'approve','role'=>'inventory_viewer']);
    $u=$a->gate->user((int)$u['id']);equal($u['role'],'inventory_viewer');$a->gate->check($u,['inventory','inventory_viewer']);
    denied(fn()=>$a->gate->check($u,['inventory']),'FORBIDDEN');denied(fn()=>$a->gate->check($u,['lead','owner']),'FORBIDDEN');check(!in_array('inventory.write',Gate::publicUser($u)['capabilities'],true));
});
test('Private contact data is encrypted and readable only by self or owner',function()use($a,$f){
    $u=$f->actor('cashier');$saved=$a->onboarding->updateProfile($u,['version'=>$u['record_version'],'full_name'=>'Cashier Test','phone'=>'+63 912 345 6789','emergency_name'=>'Trusted Contact','emergency_relationship'=>'Sibling','emergency_phone'=>'09123456789']);
    equal($saved['contacts']['emergency_name'],'Trusted Contact');
    $raw=$a->db->record('staff_profiles',(int)$u['id']);check(!str_contains($raw['contact_ciphertext'],'Trusted Contact'));check(!array_key_exists('phone',Gate::publicUser($u)));
    denied(fn()=>$a->onboarding->profile($f->actor('lead'),(int)$u['id']),'FORBIDDEN');
    equal($a->onboarding->profile($f->actor('owner1'),(int)$u['id'])['contacts']['emergency_name'],'Trusted Contact');
    denied(fn()=>$a->onboarding->updateProfile($u,['version'=>1,'full_name'=>'Changed']),'STALE_RECORD');
});
test('PIN setup confirms a password and never sends an email verification code',function()use($a,$f){
    $n=(int)$a->db->one('SELECT COUNT(*) AS n FROM email_challenges')['n'];
    $a->terminals->setPin($f->actor('cashier'),['current_password'=>'A reliable test passphrase 456!','pin'=>'492817','confirmation'=>'492817'],'pin-ip');
    equal((int)$a->db->record('pos_credentials',$f->users['cashier'])['enabled'],1);equal((int)$a->db->one('SELECT COUNT(*) AS n FROM email_challenges')['n'],$n);
});
test('Password reauthentication replaces a stale session without a hardware key',function()use($a,$f){
    $login=$a->identity->login(['username'=>'owner2','password'=>'A reliable test passphrase 456!'],'owner2-browser','owner2-ip');
    $f->clock->advance(300);$u=$a->identity->current($login['session_token'],'owner2-browser');denied(fn()=>$a->gate->owner($u),'REAUTH_REQUIRED');
    $new=$a->identity->reauthenticate($u,['password'=>'A reliable test passphrase 456!'],'owner2-browser','reauth','owner2-ip');
    denied(fn()=>$a->identity->current($login['session_token'],'owner2-browser'),'LOGIN_REQUIRED');
    $a->gate->owner($a->identity->current($new['session_token'],'owner2-browser'));
});

$resetFixture=new Fixture();$r=$resetFixture->app;
test('Password reset requests give identical account-existence responses',function()use($r){
    equal($r->onboarding->requestReset(['identifier'=>'owner1'],'reset-ip'),$r->onboarding->requestReset(['identifier'=>'missing-user'],'reset-ip'));
});
$firstReset=linkPayload($r,$resetFixture->worker,'owner1@example.test','password_reset')['token'];
test('Resend cooldown is enforced and a later resend invalidates the old link',function()use($r,$resetFixture,$firstReset){
    $r->onboarding->requestReset(['identifier'=>'owner1'],'reset-ip');equal(linkPayload($r,$resetFixture->worker,'owner1@example.test')['token'],$firstReset);
    $resetFixture->clock->advance(60);$r->onboarding->requestReset(['identifier'=>'owner1'],'reset-ip');
    denied(fn()=>$r->mail->inspectLink($firstReset),'INVALID_LINK');
});
test('Owner recovery uses the link, preserves authenticators and revokes sessions',function()use($r,$resetFixture){
    $token=linkPayload($r,$resetFixture->worker,'owner1@example.test')['token'];$before=$r->db->rows('SELECT * FROM authenticators ORDER BY id');
    $login=$r->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],'before-reset','reset-login');
    $result=$r->onboarding->complete(['token'=>$token,'password'=>'Owner-2026!','confirmation'=>'Owner-2026!'],'another-browser','reset-completion');equal($result['logout'],true);
    equal($r->db->rows('SELECT * FROM authenticators ORDER BY id'),$before);denied(fn()=>$r->identity->current($login['session_token'],'before-reset'),'LOGIN_REQUIRED');
    denied(fn()=>$r->onboarding->complete(['token'=>$token,'password'=>'Owner-2026!','confirmation'=>'Owner-2026!'],'another-browser','reset-replay'),'INVALID_LINK');
    equal($r->identity->login(['username'=>'owner1','password'=>'Owner-2026!'],'after-reset','reset-new-login')['scope'],'normal');
});
test('Expiry is valid at 299 seconds and invalid at exactly 300 seconds',function()use($r,$resetFixture){
    $r->onboarding->requestReset(['identifier'=>'owner2'],'expiry-ip');$token=linkPayload($r,$resetFixture->worker,'owner2@example.test')['token'];
    $resetFixture->clock->advance(299);$r->mail->inspectLink($token);$resetFixture->clock->advance(1);denied(fn()=>$r->mail->inspectLink($token),'INVALID_LINK');
});
test('A disabled account cannot be revived by an outstanding reset link',function()use($r,$resetFixture){
    $r->onboarding->requestReset(['identifier'=>'cashier'],'disabled-ip');$token=linkPayload($r,$resetFixture->worker,'cashier@example.test')['token'];
    $r->db->update('staff',$resetFixture->users['cashier'],['status'=>'inactive']);
    denied(fn()=>$r->onboarding->complete(['token'=>$token,'password'=>'Replace-2026!','confirmation'=>'Replace-2026!'],'cross','disabled-complete'),'RECOVERY_UNAVAILABLE');equal($r->db->record('staff',$resetFixture->users['cashier'])['status'],'inactive');
});
test('Trusted link origins reject userinfo and insecure production URLs',function()use($r,$resetFixture){
    foreach([['APP_ORIGIN'=>'https://name@example.test'],['APP_ENV'=>'production','APP_ORIGIN'=>'http://example.test']]as $change){
        $cfg=new Config([...$r->config->all(),...$change]);$mail=new MailProofs($r->db,$cfg,$r->crypto,$resetFixture->clock,$r->rate);denied(fn()=>$mail->trustedOrigin(),'MAIL_ORIGIN');
    }
});

$base=new Fixture();$clock=new TestClock();$cfg=new Config([...$base->app->config->all(),'BOOTSTRAP_OWNER_EMAIL'=>'installer-selected@example.test']);
$emptyDb=new Database(new SqlitePdoDriver());Migrator::migrate($emptyDb,$cfg);$empty=new Application($cfg,$emptyDb,$clock,new TestFactors());
test('First-owner setup advertises availability but never exposes installer email',function()use($empty){
    $o=$empty->onboarding->options();equal($o['owner_setup_allowed'],true);check(!str_contains(json_encode($o),'installer-selected'));
});
test('An arbitrary website visitor cannot claim the first owner',function()use($empty){
    $empty->onboarding->register(['kind'=>'owner','full_name'=>'Wrong Person','username'=>'wrongowner','email'=>'wrong@example.test'],'public-browser','wrong-ip');
    equal((int)$empty->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);equal((int)$empty->db->one('SELECT COUNT(*) AS n FROM account_links')['n'],0);
});
test('Installer-allowlisted email claims one owner and permanently seals bootstrap',function()use($empty,$base){
    $empty->onboarding->register(['kind'=>'owner','full_name'=>'Real Owner','username'=>'realowner','email'=>'installer-selected@example.test'],'setup-browser','setup-ip');
    $token=linkPayload($empty,$base->worker,'installer-selected@example.test')['token'];
    $empty->onboarding->complete(['token'=>$token,'password'=>str_repeat('A',15),'confirmation'=>str_repeat('A',15)],'email-browser','finish-setup');
    equal((int)$empty->db->one('SELECT COUNT(*) AS n FROM staff WHERE is_owner=1')['n'],1);equal((int)$empty->db->record('system_state',1)['bootstrap_complete'],1);
    denied(fn()=>$empty->onboarding->complete(['token'=>$token,'password'=>str_repeat('A',15),'confirmation'=>str_repeat('A',15)],'replay-browser','replay-setup'),'INVALID_LINK');
    $empty->db->update('system_state',1,['bootstrap_complete'=>0]);equal($empty->onboarding->options()['owner_setup_allowed'],false);
});
test('Expired/replaced link emails are discarded; worker sends a link, never a code',function(){
    $f=new Fixture();$a=$f->app;$a->onboarding->requestReset(['identifier'=>'owner1'],'worker-ip');$f->clock->advance(60);$a->onboarding->requestReset(['identifier'=>'owner1'],'worker-ip');
    $worker=new MailWorker($a->db,$a->config,$f->worker,$f->clock);$result=$worker->run();equal($result['expired'],1);equal($result['accepted'],1);
    $files=glob($f->worker->get('MAIL_SINK_DIR').'/*.eml');equal(count($files),1);$mail=file_get_contents($files[0]);check(str_contains($mail,'/?account_link='));check(!str_contains($mail,'Code: '));check(str_contains($mail,'5 minutes'));
    foreach($files as $file)unlink($file);rmdir($f->worker->get('MAIL_SINK_DIR'));
});
$ef=new Fixture();$ea=$ef->app;$emailToken=null;
test('Email changes require the current password and reject an occupied mailbox',function()use($ef,$ea){
    denied(fn()=>$ea->onboarding->requestEmailChange($ef->actor('cashier'),['current_password'=>'wrong-password','new_email'=>'new-box@example.test'],'email-ip'),'PASSWORD');
    equal((int)$ea->db->one('SELECT COUNT(*) AS n FROM account_links')['n'],0);
    denied(fn()=>$ea->onboarding->requestEmailChange($ef->actor('cashier'),['current_password'=>'A reliable test passphrase 456!','new_email'=>'owner1@example.test'],'email-ip'),'VALIDATION');
});
test('The current email stays active until the new mailbox is explicitly confirmed',function()use($ef,$ea,&$emailToken){
    $ea->onboarding->requestEmailChange($ef->actor('cashier'),['current_password'=>'A reliable test passphrase 456!','new_email'=>'new-box@example.test'],'email-ip');
    equal($ea->db->record('staff',$ef->users['cashier'])['email'],'cashier@example.test');
    $emailToken=linkPayload($ea,$ef->worker,'new-box@example.test','email_change')['token'];
    equal($ea->onboarding->linkInfo(['token'=>$emailToken],'email-preview')['new_email'],'new-box@example.test');
    check((bool)$ea->db->one("SELECT id FROM email_outbox WHERE recipient='cashier@example.test' AND purpose='security_notice'"));
});
test('A second email-change request invalidates a link sent to another mailbox',function()use($ef,$ea,&$emailToken){
    $old=$emailToken;$ef->clock->advance(60);
    $ea->onboarding->requestEmailChange($ef->actor('cashier'),['current_password'=>'A reliable test passphrase 456!','new_email'=>'newer-box@example.test'],'email-ip');
    denied(fn()=>$ea->mail->inspectLink($old),'INVALID_LINK');$emailToken=linkPayload($ea,$ef->worker,'newer-box@example.test','email_change')['token'];
});
test('Email confirmation works across browsers, signs out sessions, and preserves factors',function()use($ef,$ea,&$emailToken){
    $login=$ea->identity->login(['username'=>'cashier','password'=>'A reliable test passphrase 456!'],'email-login-browser','email-login-ip');
    $factors=$ea->db->rows('SELECT * FROM authenticators ORDER BY id');
    $result=$ea->onboarding->complete(['token'=>$emailToken],'email-other-browser','email-confirm-ip');equal($result['logout'],true);
    equal($ea->db->record('staff',$ef->users['cashier'])['email'],'newer-box@example.test');equal($ea->db->rows('SELECT * FROM authenticators ORDER BY id'),$factors);
    denied(fn()=>$ea->identity->current($login['session_token'],'email-login-browser'),'LOGIN_REQUIRED');
    denied(fn()=>$ea->onboarding->complete(['token'=>$emailToken],'email-other-browser','email-confirm-ip'),'INVALID_LINK');
});
test('Legacy pending employee resumes its existing ID and still needs owner approval',function(){
    $f=new Fixture();$a=$f->app;$id=$f->users['cashier'];
    $a->db->update('staff',$id,['status'=>'pending','email_verified_at'=>null,'security_ready_at'=>null]);
    $before=$a->db->record('staff',$id);$factors=$a->db->rows('SELECT * FROM authenticators ORDER BY id');
    $a->onboarding->register(['kind'=>'employee','full_name'=>'Untrusted replacement','username'=>'untrustedname','email'=>$before['email'],'requested_role'=>'lead'],'legacy-start','legacy-ip');
    equal($a->db->record('staff',$id),$before,'Request alone altered the existing employee');
    $token=linkPayload($a,$f->worker,$before['email'],'staff_signup')['token'];
    equal($a->onboarding->linkInfo(['token'=>$token],'legacy-info')['username'],'cashier');
    $a->onboarding->complete(['token'=>$token,'password'=>'Renewed-2026!','confirmation'=>'Renewed-2026!'],'legacy-other-browser','legacy-complete');
    $u=$a->db->record('staff',$id);equal($u['status'],'pending');equal((int)$u['role_id'],2);equal($u['username'],'cashier');check($u['email_verified_at']!==null);equal((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n'],6);
    equal($a->db->rows('SELECT * FROM authenticators ORDER BY id'),$factors);
    denied(fn()=>$a->identity->login(['username'=>'cashier','password'=>'Renewed-2026!'],'legacy-login','legacy-login-ip'),'ACCOUNT_PENDING');
    $a->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$id,'version'=>$u['record_version'],'decision'=>'approve','role'=>'cashier']);
    equal($a->identity->login(['username'=>'cashier','password'=>'Renewed-2026!'],'legacy-login','legacy-login-ip')['scope'],'normal');
});
test('Forgot password can finish unverified legacy staff without activating them',function(){
    $f=new Fixture();$a=$f->app;$id=$f->users['kitchen'];
    $a->db->update('staff',$id,['email_verified_at'=>null,'security_ready_at'=>null]);
    $known=$a->onboarding->requestReset(['identifier'=>'kitchen'],'legacy-forgot');
    equal($known,$a->onboarding->requestReset(['identifier'=>'missing-person'],'legacy-unknown'));
    $token=linkPayload($a,$f->worker,'kitchen@example.test','staff_signup')['token'];
    $a->onboarding->complete(['token'=>$token,'password'=>'Another-2026!','confirmation'=>'Another-2026!'],'legacy-verify','legacy-verify-ip');
    equal($a->db->record('staff',$id)['status'],'pending');
});
test('A legacy continuation cannot reactivate disabled staff or unapproved owners',function(){
    $f=new Fixture();$a=$f->app;$id=$f->users['cashier'];
    $a->db->update('staff',$id,['status'=>'pending','email_verified_at'=>null,'security_ready_at'=>null]);
    $a->onboarding->requestReset(['identifier'=>'cashier'],'legacy-disabled');$token=linkPayload($a,$f->worker,'cashier@example.test','staff_signup')['token'];
    $a->db->update('staff',$id,['status'=>'inactive']);
    denied(fn()=>$a->onboarding->complete(['token'=>$token,'password'=>'Another-2026!','confirmation'=>'Another-2026!'],'disabled-complete','disabled-complete-ip'),'REGISTRATION_UNAVAILABLE');
    $a->db->update('staff',$f->users['owner2'],['status'=>'pending','email_verified_at'=>null,'security_ready_at'=>null]);
    $a->onboarding->requestReset(['identifier'=>'owner2'],'pending-owner');
    equal((int)$a->db->one("SELECT COUNT(*) AS n FROM account_links WHERE recipient='owner2@example.test'")['n'],0);
});
test('New audit chains still verify after account operations',function()use($a,$r,$empty){$a->audit->verify();$r->audit->verify();$empty->audit->verify();});

echo "\n$passed passed; $failed failed. SQLite account behavior only; live SMTP and MySQL concurrency are separate checks.\n";
exit($failed?1:0);
