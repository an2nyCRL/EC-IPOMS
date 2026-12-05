<?php
declare(strict_types=1);
/** Real PHP account services, disposable PDO SQLite records and encrypted local outbox only. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Migrator,Problem};
use Eclissi\Security\AccountPassword;
use Eclissi\Tools\Installer;
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

const PP_LEGACY='A reliable test passphrase 456!';
const PP_SIX='k9T!x7';
const PP_FIFTEEN='Cafe!8R7x2Q4m9Z';
$checks=[];
function ppTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function ppTrue(bool $v,string $message='Assertion failed'):void {if(!$v)throw new RuntimeException($message);}
function ppEqual(mixed $actual,mixed $expected,string $message='Values differ'):void {ppTrue($actual===$expected,$message);}
function ppDenied(callable $fn,string $code='VALIDATION'):Problem {
    try{$fn();}catch(Problem $e){ppEqual($e->type,$code,'Wrong error: '.$e->type);return $e;}
    throw new RuntimeException('Expected rejection: '.$code);
}
function ppToken(Fixture $f,string $purpose,string $recipient):string {
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    foreach($f->app->db->rows("SELECT ciphertext FROM email_outbox WHERE purpose='account_link' AND recipient=? ORDER BY created_at DESC,id DESC",[$recipient])as $row){
        $raw=sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys);
        $payload=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if($payload['details']['action']!==$purpose)continue;
        parse_str((string)parse_url($payload['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
    }
    throw new RuntimeException('Expected synthetic encrypted account link.');
}
function ppFixture(bool $fresh=false,array $changes=[]):Fixture {
    $f=new Fixture();
    if($fresh){
        $config=new Config([...$f->app->config->all(),'BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test',...$changes]);
        $db=new Database(new SqlitePdoDriver());Migrator::migrate($db,$config);
        $f->app=new Application($config,$db,$f->clock,new TestFactors());$f->users=[];
    }else $f->app->db->update('system_state',1,['bootstrap_complete'=>1]);
    return $f;
}
function ppPrepare(Fixture $f,string $flow):array {
    $a=$f->app;
    if($flow==='profile')return ['username'=>'cashier','current_password'=>PP_LEGACY];
    if($flow==='reset'){
        $a->onboarding->requestReset(['identifier'=>'cashier'],'synthetic-reset-ip');
        return ['username'=>'cashier','token'=>ppToken($f,'password_reset','cashier@example.test')];
    }
    if($flow==='owner_invite'){
        $a->ownerAccess->invite($f->actor('owner1'),['email'=>'newowner@example.test','reason'=>'Synthetic policy coverage'],'synthetic-invite-ip');
        return ['username'=>'newowner','full_name'=>'Synthetic New Owner','token'=>ppToken($f,'owner_invite','newowner@example.test')];
    }
    $owner=$flow==='first_owner';$email=$owner?'firstowner@example.test':'newemployee@example.test';
    $input=['kind'=>$owner?'owner':'employee','full_name'=>'Synthetic New Account','username'=>$owner?'firstowner':'newemployee','email'=>$email];
    if(!$owner)$input['requested_role']='cashier';
    $a->onboarding->register($input,'synthetic-registration-browser','synthetic-registration-ip');
    return ['username'=>$input['username'],'token'=>ppToken($f,$owner?'owner_setup':'staff_signup',$email)];
}
function ppComplete(Fixture $f,string $flow,array $prepared,string $password,?string $confirmation=null):array {
    $data=['password'=>$password,'confirmation'=>$confirmation??$password];
    if($flow==='profile')return $f->app->onboarding->changePassword($f->actor('cashier'),['current_password'=>$prepared['current_password'],...$data],'synthetic-profile-ip');
    $data=['token'=>$prepared['token'],...$data];
    if($flow==='owner_invite')$data+=['full_name'=>$prepared['full_name'],'username'=>$prepared['username']];
    return $f->app->onboarding->complete($data,'different-synthetic-browser','synthetic-completion-ip');
}
function ppSnapshot(Fixture $f):array {
    return ['staff'=>$f->app->db->rows('SELECT id,password_hash,access_version,status,is_owner FROM staff ORDER BY id'),
        'links'=>$f->app->db->rows('SELECT id,consumed_at FROM account_links ORDER BY id')];
}
function ppRemove(string $path):void {
    if(is_dir($path)){foreach(scandir($path)as $item)if($item!=='.'&&$item!=='..')ppRemove($path.'/'.$item);rmdir($path);}
    elseif(is_file($path))unlink($path);
}

ppTest('One server policy advertises 6–15 and hashes exactly both accepted boundaries with Argon2id',function(){
    $f=ppFixture();$options=$f->app->onboarding->options();
    ppEqual([$options['password_min'],$options['password_max']],[6,15]);
    ppEqual([strlen(PP_SIX),strlen(PP_FIFTEEN)],[6,15]);
    foreach([PP_SIX,PP_FIFTEEN]as $password){$hash=$f->app->crypto->password($password);ppEqual(password_get_info($hash)['algoName'],'argon2id');ppTrue($f->app->crypto->passwordMatches($password,$hash));}
    foreach(['k9T!x',PP_FIFTEEN.'6']as $password)ppDenied(fn()=>$f->app->crypto->password($password),'PASSWORD_POLICY');
});
ppTest('Empty password and confirmation share field errors; mismatches never create a hash',function(){
    $f=ppFixture();
    foreach(['   ',str_repeat("\u{00A0}",6),str_repeat("\u{3000}",6),str_repeat("\u{FEFF}",6)]as $blank){
        $e=ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>$blank,'confirmation'=>$blank]));
        ppEqual($e->details['fields'],['password'=>'Enter a password.','confirmation'=>'Confirm your password.']);
        ppDenied(fn()=>$f->app->crypto->password($blank),'PASSWORD_POLICY');
    }
    $e=ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>PP_SIX,'confirmation'=>'Other!']));ppEqual(array_keys($e->details['fields']),['confirmation']);
    ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>"a\0bcd!",'confirmation'=>"a\0bcd!"]));
    ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>"bad\xFFutf8",'confirmation'=>"bad\xFFutf8"]));
});
ppTest('New Unicode passwords count normalized characters and accept equivalent confirmation text',function(){
    ppTrue(class_exists(Normalizer::class),'intl is required for Unicode policy coverage.');
    $f=ppFixture();
    foreach([str_repeat('🍗',6),str_repeat('🍗',15),str_repeat("e\u{0301}",15)]as $password){
        $hash=AccountPassword::hash($f->app->crypto,['password'=>$password,'confirmation'=>Crypto::normalizePassword($password)]);
        ppTrue($f->app->crypto->passwordMatches($password,$hash));ppTrue($f->app->crypto->passwordMatches(Crypto::normalizePassword($password),$hash));
    }
    foreach([str_repeat('🍗',5),str_repeat('🍗',16),str_repeat("e\u{0301}",5),str_repeat("e\u{0301}",16)]as $password)
        ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>$password,'confirmation'=>$password]));
});
ppTest('Common 6–15 character passwords remain blocked and a missing blocklist is a service error',function(){
    $f=ppFixture();foreach(['123456','password','PASSWORD123']as $password){$e=ppDenied(fn()=>AccountPassword::hash($f->app->crypto,['password'=>$password,'confirmation'=>$password]));ppEqual($e->details['fields']['password'],'Choose a less common password.');}
    $crypto=new Crypto(new Config([...$f->app->config->all(),'PASSWORD_BLOCKLIST'=>__DIR__.'/deliberately-missing-blocklist.txt']));
    $e=ppDenied(fn()=>AccountPassword::hash($crypto,['password'=>PP_SIX,'confirmation'=>PP_SIX]),'PASSWORD_POLICY');ppEqual($e->status,503);
});
foreach(['first_owner','employee','owner_invite','reset','profile']as $flow)ppTest($flow.': rejects 5/16 and mismatch without consuming access; accepts 6 and 15',function()use($flow){
    foreach([PP_SIX,PP_FIFTEEN]as $accepted){
        $f=ppFixture($flow==='first_owner');$prepared=ppPrepare($f,$flow);$before=ppSnapshot($f);
        if(isset($prepared['token'])){$info=$f->app->onboarding->linkInfo(['token'=>$prepared['token']],'synthetic-inspect-ip');ppEqual([$info['password_min'],$info['password_max']],[6,15]);}
        foreach(['k9T!x',PP_FIFTEEN.'6']as $invalid){
            $e=ppDenied(fn()=>ppComplete($f,$flow,$prepared,$invalid));ppTrue(isset($e->details['fields']['password']));ppEqual(ppSnapshot($f),$before,'Invalid password mutated staff/link state.');
        }
        $e=ppDenied(fn()=>ppComplete($f,$flow,$prepared,PP_SIX,'Other!'));ppTrue(isset($e->details['fields']['confirmation']));ppEqual(ppSnapshot($f),$before);
        ppComplete($f,$flow,$prepared,$accepted);$staff=$f->app->db->one('SELECT * FROM staff WHERE username=?',[$prepared['username']]);
        ppTrue($staff!==null);ppTrue($f->app->crypto->passwordMatches($accepted,$staff['password_hash']));ppEqual(password_get_info($staff['password_hash'])['algoName'],'argon2id');
        if($flow==='employee'){ppEqual($staff['status'],'pending');ppEqual((int)$staff['is_owner'],0);}
        if(in_array($flow,['first_owner','owner_invite'],true)){ppEqual($staff['status'],'active');ppEqual((int)$staff['is_owner'],1);}
        $f->app->audit->verify();
    }
});
ppTest('Existing long passwords still support login, current-password proof and reauthentication unchanged',function(){
    $f=ppFixture();$a=$f->app;$id=$f->users['owner1'];$before=$a->db->record('staff',$id)['password_hash'];
    $login=$a->identity->login(['username'=>'owner1','password'=>PP_LEGACY],'legacy-browser','legacy-login-ip');
    $user=$a->identity->current($login['session_token'],'legacy-browser');ppEqual($login['scope'],'normal');
    $a->identity->verifyCurrentPassword($user,PP_LEGACY,'legacy-current-ip');
    $a->identity->reauthenticate($user,['password'=>PP_LEGACY],'legacy-browser','reauth','legacy-reauth-ip');
    ppEqual($a->db->record('staff',$id)['password_hash'],$before,'Existing credential changed.');
    ppDenied(fn()=>$a->identity->verifyCurrentPassword($user,PP_LEGACY.'wrong','legacy-wrong-ip'),'PASSWORD');
});
ppTest('Existing employee accepts an owner invitation with a long password without resetting that password',function(){
    $f=ppFixture();$a=$f->app;$before=$a->db->record('staff',$f->users['cashier']);
    $a->ownerAccess->invite($f->actor('owner1'),['email'=>'cashier@example.test','reason'=>'Synthetic existing-account policy coverage'],'existing-invite-ip');
    $a->onboarding->complete(['token'=>ppToken($f,'owner_invite','cashier@example.test'),'current_password'=>PP_LEGACY],'existing-recipient-browser','existing-complete-ip');
    $after=$a->db->record('staff',$f->users['cashier']);ppEqual($after['password_hash'],$before['password_hash']);ppEqual((int)$after['is_owner'],1);
});
ppTest('Development demo employee and owner generators create valid random 15-character passwords',function(){
    $f=ppFixture(true,['APP_ENV'=>'development','DEMO_OWNER_SHOWCASE'=>'1','BOOTSTRAP_OWNER_EMAIL'=>'']);$a=$f->app;
    $root=sys_get_temp_dir().'/ec-ipoms-v078-password-demo-'.bin2hex(random_bytes(5));
    try{
        Installer::demo($a,$root);$access=json_decode(file_get_contents($root.'/storage/private/demo-access.json'),true,32,JSON_THROW_ON_ERROR);
        ppEqual(count($access),2);
        foreach($access as $entry){ppEqual(strlen($entry['password']),15);$staff=$a->db->record('staff',(int)$entry['staff_id']);ppTrue($a->crypto->passwordMatches($entry['password'],$staff['password_hash']));}
        Installer::demoOwner($a,$root);$entry=json_decode(file_get_contents($root.'/storage/private/demo-owner-access.json'),true,32,JSON_THROW_ON_ERROR);
        ppEqual(strlen($entry['password']),15);$owner=$a->db->one("SELECT * FROM staff WHERE username='demoowner'");ppTrue($a->crypto->passwordMatches($entry['password'],$owner['password_hash']));
    }finally{ppRemove($root);}
});
$files=['app/Core/Crypto.php','app/Security/AccountPassword.php','app/Security/Onboarding.php','app/Security/OwnerAccess.php','app/Tools/Installer.php','config/password-blocklist.txt'];
$sources=[];foreach($files as $file)$sources[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$failed=count(array_filter($checks,fn($check)=>!$check['pass']));
$result=['suite'=>'v0.7.8 new-password policy and legacy credential compatibility','passed'=>count($checks)-$failed,'failed'=>$failed,
    'scope'=>'Actual PHP account services with Argon2id, intl normalization, disposable PDO SQLite records and encrypted synthetic outbox data. No live accounts, SMTP, SMS or MySQL server were used.','source_sha256'=>$sources,'checks'=>$checks];
$directory=dirname(__DIR__).'/docs/qa/v0.7.8';if(!is_dir($directory))mkdir($directory,0775,true);
file_put_contents($directory.'/password-policy-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$result['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
