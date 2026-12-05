<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Migrator,Problem};
use Eclissi\Security\AccountText;
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

$checks=[];
function afTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function afTrue(bool $v,string $message='Assertion failed'):void {if(!$v)throw new RuntimeException($message);}
function afEqual(mixed $a,mixed $b,string $message='Values differ'):void {afTrue($a===$b,$message);}
function afDeny(callable $fn,string $type='VALIDATION'):Problem {
    try{$fn();}catch(Problem $e){afEqual($e->type,$type,'Wrong error type: '.$e->type);return $e;}throw new RuntimeException('Expected rejection: '.$type);
}
function afFixture(bool $fresh=false):Fixture {
    $f=new Fixture();
    if($fresh){$config=new Config([...$f->app->config->all(),'BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test']);$db=new Database(new SqlitePdoDriver());Migrator::migrate($db,$config);$f->app=new Application($config,$db,$f->clock,new TestFactors());$f->users=[];}
    else $f->app->db->update('system_state',1,['bootstrap_complete'=>1]);
    return $f;
}
function afToken(Fixture $f,string $recipient):string {
    $row=$f->app->db->one("SELECT ciphertext FROM email_outbox WHERE purpose='account_link' AND recipient=? ORDER BY created_at DESC,id DESC LIMIT 1",[$recipient]);afTrue($row!==null,'Expected encrypted synthetic account link.');
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    $payload=json_decode(sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys),true,32,JSON_THROW_ON_ERROR);
    parse_str((string)parse_url($payload['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}
function afRegister(Fixture $f,string $name='Synthetic Employee',bool $owner=false):array {
    $data=['kind'=>$owner?'owner':'employee','full_name'=>$name,'username'=>$owner?'firstowner':'newemployee','email'=>$owner?'firstowner@example.test':'newemployee@example.test'];
    if(!$owner)$data['requested_role']='cashier';
    return $f->app->onboarding->register($data,'synthetic-browser','synthetic-registration-ip');
}
function afComplete(Fixture $f,string $token,array $extra=[]):array {
    return $f->app->onboarding->complete(['token'=>$token,'password'=>'k9T!x7','confirmation'=>'k9T!x7',...$extra],'different-synthetic-browser','synthetic-completion-ip');
}
function afProfile(Fixture $f,array $changes=[]):array {
    $u=$f->app->db->record('staff',$f->users['cashier']);
    return ['full_name'=>$u['full_name'],'phone'=>'','emergency_name'=>'','emergency_relationship'=>'','emergency_phone'=>'','version'=>$u['record_version'],...$changes];
}
function afCount(Fixture $f,string $table):int {return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];}

afTest('Account text uses normalized character limits and rejects invalid/control text without weakening required fields',function(){
    foreach([str_repeat('é',100),str_repeat('🍗',100),str_repeat("e\u{0301}",100)]as $value)afEqual(mb_strlen(AccountText::value($value,100),'UTF-8'),100);
    foreach([str_repeat('é',101),str_repeat('🍗',101),"invalid\0name","invalid\xFFname"]as $value)afDeny(fn()=>AccountText::value($value,100),'INPUT');
    foreach(["\u{00A0}","\u{3000}","\u{FEFF}"]as $blank){afDeny(fn()=>AccountText::value(str_repeat($blank,6),100),'INPUT');afEqual(AccountText::value($blank,100,false),'');}
});
afTest('Employee identity accepts 100 Unicode characters but rejects 101, bad usernames and owner-role injection',function(){
    $f=afFixture();$a=$f->app;
    $error=afDeny(fn()=>afRegister($f,str_repeat('é',101)));afTrue(isset($error->details['fields']['full_name']));afEqual(afCount($f,'staff_signups'),0);afEqual(afCount($f,'account_links'),0);
    foreach(['ab','9employee',str_repeat('a',51)]as $username){$e=afDeny(fn()=>$a->onboarding->register(['kind'=>'employee','full_name'=>'Synthetic Employee','username'=>$username,'email'=>'newemployee@example.test','requested_role'=>'cashier'],'synthetic-browser','invalid-identity-ip'));afTrue(isset($e->details['fields']['username']));}
    afDeny(fn()=>$a->onboarding->register(['kind'=>'employee','full_name'=>'Synthetic Employee','username'=>'newemployee','email'=>'newemployee@example.test','requested_role'=>'owner'],'synthetic-browser','invalid-role-ip'),'INPUT');
    afRegister($f,"\u{00A0}".str_repeat("e\u{0301}",100)."\u{3000}");afComplete($f,afToken($f,'newemployee@example.test'));
    $u=$a->db->one("SELECT * FROM staff WHERE username='newemployee'");afEqual($u['full_name'],str_repeat('é',100));afEqual($u['status'],'pending');afEqual((int)$u['is_owner'],0);$a->audit->verify();
});
afTest('First-owner Unicode identity still requires the configured mailbox and seals the one-time setup',function(){
    $f=afFixture(true);$a=$f->app;
    $a->onboarding->register(['kind'=>'owner','full_name'=>str_repeat('é',100),'username'=>'wrongowner','email'=>'wrong@example.test'],'wrong-browser','wrong-owner-ip');afEqual(afCount($f,'account_links'),0);
    afRegister($f,str_repeat('🍗',100),true);afComplete($f,afToken($f,'firstowner@example.test'));
    $u=$a->db->one("SELECT * FROM staff WHERE username='firstowner'");afEqual($u['full_name'],str_repeat('🍗',100));afEqual((int)$u['is_owner'],1);afEqual($u['status'],'active');afEqual($a->onboarding->options()['owner_setup_allowed'],false);$a->audit->verify();
});
afTest('Invited-owner name validation preserves its link and existing accounts; Unicode action reasons retain their limit',function(){
    $f=afFixture();$a=$f->app;
    $e=afDeny(fn()=>$a->ownerAccess->invite($f->actor('owner1'),['email'=>'newowner@example.test','reason'=>str_repeat('親',256)],'invalid-reason-ip'));afTrue(isset($e->details['fields']['reason']));afEqual(afCount($f,'owner_invitations'),0);
    $a->ownerAccess->invite($f->actor('owner1'),['email'=>'newowner@example.test','reason'=>str_repeat('親',255)],'owner-invite-ip');$token=afToken($f,'newowner@example.test');$before=$a->db->rows('SELECT id,password_hash,is_owner FROM staff ORDER BY id');
    $e=afDeny(fn()=>afComplete($f,$token,['full_name'=>str_repeat('é',101),'username'=>'newowner']));afTrue(isset($e->details['fields']['full_name']));afEqual($a->db->rows('SELECT id,password_hash,is_owner FROM staff ORDER BY id'),$before);$a->mail->inspectLink($token);
    afComplete($f,$token,['full_name'=>str_repeat('é',100),'username'=>'newowner']);$u=$a->db->one("SELECT * FROM staff WHERE username='newowner'");afEqual($u['full_name'],str_repeat('é',100));afEqual((int)$u['is_owner'],1);afEqual(afCount($f,'staff'),count($before)+1);$a->audit->verify();
});
afTest('Optional contact details preserve Unicode names, trim pasted whitespace and stay encrypted and absent from audit payloads',function(){
    $f=afFixture();$a=$f->app;$name=str_repeat('é',100);$relative=str_repeat('親',60);
    $result=$a->onboarding->updateProfile($f->actor('cashier'),afProfile($f,['full_name'=>str_repeat('🍗',100),'phone'=>"\u{00A0}09175550000\u{00A0}",'emergency_name'=>"\u{3000}".$name."\u{FEFF}",'emergency_relationship'=>$relative,'emergency_phone'=>" +63 917 555 0001\u{00A0}"]));
    afEqual($result['user']['full_name'],str_repeat('🍗',100));afEqual($result['contacts'],['phone'=>'09175550000','emergency_name'=>$name,'emergency_relationship'=>$relative,'emergency_phone'=>'+63 917 555 0001']);
    $cipher=$a->db->record('staff_profiles',$f->users['cashier'])['contact_ciphertext'];$audit=implode('',array_column($a->db->rows('SELECT payload FROM audit_events'),'payload'));
    foreach(['09175550000',$name,$relative,'+63 917 555 0001']as $private){afTrue(!str_contains($cipher,$private),'Private contact text was stored without encryption.');afTrue(!str_contains($audit,$private),'Private contact text leaked into audit payloads.');}
    afDeny(fn()=>$a->onboarding->profile($f->actor('kitchen'),$f->users['cashier']),'FORBIDDEN');$a->audit->verify();
});
afTest('Overlong optional fields reject atomically; blank optional Unicode fields save as empty',function(){
    $f=afFixture();$a=$f->app;$before=$a->db->record('staff',$f->users['cashier']);$auditCount=afCount($f,'audit_events');
    foreach(['full_name'=>str_repeat('é',101),'emergency_name'=>str_repeat('é',101),'emergency_relationship'=>str_repeat('親',61),'phone'=>'09175550000'.str_repeat('-',20),'emergency_phone'=>'09175550000'.str_repeat('-',20)]as $field=>$value){
        $e=afDeny(fn()=>$a->onboarding->updateProfile($f->actor('cashier'),afProfile($f,[$field=>$value])));afTrue(isset($e->details['fields'][$field]));afEqual($a->db->record('staff',$f->users['cashier']),$before);afEqual(afCount($f,'staff_profiles'),0);afEqual(afCount($f,'audit_events'),$auditCount);
    }
    $result=$a->onboarding->updateProfile($f->actor('cashier'),afProfile($f,['phone'=>"\u{00A0}",'emergency_name'=>"\u{3000}",'emergency_relationship'=>"\u{FEFF}",'emergency_phone'=>"\u{00A0}"]));
    afEqual($result['contacts'],['phone'=>'','emergency_name'=>'','emergency_relationship'=>'','emergency_phone'=>'']);
});
afTest('Expired and replaced registration links cannot create an account from stale identity details',function(){
    $f=afFixture();$a=$f->app;afRegister($f,'First Synthetic Name');$old=afToken($f,'newemployee@example.test');$a->onboarding->linkInfo(['token'=>$old],'preview-ip');
    $f->clock->advance(61);afRegister($f,str_repeat('é',100));$replacement=afToken($f,'newemployee@example.test');afTrue($old!==$replacement);afDeny(fn()=>afComplete($f,$old),'INVALID_LINK');afEqual(afCount($f,'staff'),6);
    $info=$a->onboarding->linkInfo(['token'=>$replacement],'preview-ip');afEqual($info['full_name'],str_repeat('é',100));$f->clock->advance(300);afDeny(fn()=>afComplete($f,$replacement),'INVALID_LINK');afEqual(afCount($f,'staff'),6);$a->audit->verify();
});
afTest('Profile conflicts and changed owner authority remain protected after account-field normalization',function(){
    $f=afFixture();$a=$f->app;$stale=afProfile($f,['full_name'=>'Stale Synthetic Name']);
    $a->onboarding->updateProfile($f->actor('cashier'),afProfile($f,['full_name'=>str_repeat('é',100)]));afDeny(fn()=>$a->onboarding->updateProfile($f->actor('cashier'),$stale),'STALE_RECORD');afEqual($a->db->record('staff',$f->users['cashier'])['full_name'],str_repeat('é',100));
    $a->ownerAccess->invite($f->actor('owner1'),['email'=>'newowner@example.test','reason'=>'Synthetic authority test'],'authority-invite-ip');$token=afToken($f,'newowner@example.test');$a->onboarding->linkInfo(['token'=>$token],'authority-preview-ip');
    $a->onboarding->changePassword($f->actor('owner1'),['current_password'=>'A reliable test passphrase 456!','password'=>'Owner-Changed!','confirmation'=>'Owner-Changed!'],'authority-password-ip');
    afDeny(fn()=>afComplete($f,$token,['full_name'=>str_repeat('é',100),'username'=>'newowner']),'INVALID_LINK');afEqual(afCount($f,'staff'),6);$a->audit->verify();
});
$files=['app/Security/AccountText.php','app/Security/Onboarding.php','app/Security/OwnerAccess.php'];$sources=[];foreach($files as $file)$sources[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$failed=count(array_filter($checks,fn($check)=>!$check['pass']));$report=['suite'=>'v0.7.8 account identity and optional contact parity','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual PHP services with disposable native PDO SQLite, encrypted synthetic outbox and contact records. No live account or external email; reports contain no tokens, credentials or contact values.','source_sha256'=>$sources,'checks'=>$checks];
$dir=dirname(__DIR__).'/docs/qa/v0.7.8';if(!is_dir($dir))mkdir($dir,0775,true);file_put_contents($dir.'/account-fields-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo json_encode(['passed'=>$report['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
