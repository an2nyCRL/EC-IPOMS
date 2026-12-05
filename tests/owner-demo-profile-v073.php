<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require dirname(__DIR__).'/deploy/owner-demo/Profile.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Migrator,Problem};
use Eclissi\Deployment\OwnerDemoProfile;
use Eclissi\Security\MailWorker;
use Eclissi\Tools\{Installer,CafeCatalogUpgrade};
use EclissiTests\{SqlitePdoDriver,TestClock,TestFactors};

$results=[];$root=dirname(__DIR__);$temp=sys_get_temp_dir().'/ecipoms-owner-demo-test-'.bin2hex(random_bytes(8));mkdir($temp,0700);
function check(bool $ok,string $message='Assertion failed'):void {if(!$ok)throw new RuntimeException($message);}
function equal(mixed $actual,mixed $expected,string $message='Values differ'):void {check($actual===$expected,$message);}
function denied(callable $fn,string $type):void {try{$fn();}catch(Problem $e){equal($e->type,$type,'Unexpected error '.$e->type);return;}throw new RuntimeException('Expected '.$type);}
function test(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: ".$e->getMessage()."\n";}}
function removeFixture(string $path):void {if(is_dir($path)&&!is_link($path)){foreach(scandir($path)as $entry)if($entry!=='.'&&$entry!=='..')removeFixture($path.'/'.$entry);rmdir($path);}elseif(file_exists($path)||is_link($path))unlink($path);}
function fileHashes(string $path):array {$hashes=[];foreach(glob($path.'/*')as $file)if(is_file($file))$hashes[basename($file)]=hash_file('sha256',$file);return $hashes;}
try{
    $smtp=$temp.'/sender.env';
    // Synthetic credentials only. There is no network-capable send in this suite.
    Installer::privateWrite($smtp,"APP_ENV=production\nAPP_ORIGIN=https://live.school.edu.ph\nDB_DSN=mysql:host=live;dbname=existing\nDB_PASSWORD=do-not-copy-existing-db\nDEPLOYMENT_EPOCH=do-not-copy-existing-epoch\nTOKEN_PEPPER=do-not-copy-existing-token\nOUTBOX_PRIVATE_KEY=do-not-copy-existing-worker-key\nMAIL_TRANSPORT=smtp\nMAIL_HOST=smtp.school.edu.ph\nMAIL_PORT=587\nMAIL_ENCRYPTION=starttls\nMAIL_USERNAME=sender@school.edu.ph\nMAIL_PASSWORD=synthetic-only-sender-password\nMAIL_FROM=sender@school.edu.ph\nMAIL_FROM_NAME=Demo test sender\nMAIL_SINK_DIR=/existing/private/mail\n");
    $sourceHash=hash_file('sha256',$smtp);$one=$temp.'/default';$two=$temp.'/class2';mkdir($one,0700);mkdir($two,0700);
    test('New profiles contain only generated demo identities and allowlisted SMTP sender fields',function()use($root,$one,$two,$smtp,$sourceHash){
        OwnerDemoProfile::create($root,$one,'default','8092','Owner@school.edu.ph',$smtp);
        OwnerDemoProfile::create($root,$two,'class2','8093','teacher@school.edu.ph',$smtp);
        equal(hash_file('sha256',$smtp),$sourceHash,'The existing sender source changed');
        foreach([$one,$two]as $directory){$app=Config::load($directory.'/app.env');$worker=Config::load($directory.'/worker.env');equal($app->get('DB_DSN'),OwnerDemoProfile::DSN);equal($worker->get('DB_DSN'),OwnerDemoProfile::DSN);equal($app->get('APP_ENV'),'development');equal($worker->get('MAIL_TRANSPORT'),'smtp');equal($worker->get('MAIL_PASSWORD'),'synthetic-only-sender-password');equal($worker->get('MAIL_SINK_DIR'),'');foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','BACKUP_PUBLIC_KEY','BOOTSTRAP_OWNER_EMAIL']as $key)equal($worker->get($key),'','Worker contains an application-only value: '.$key);check(!str_contains(implode('',array_map('file_get_contents',glob($directory.'/*.env'))),'do-not-copy-existing'));if(PHP_OS_FAMILY!=='Windows')foreach(glob($directory.'/*')as $file)equal(fileperms($file)&0777,0600,'Private file permissions');}
        equal(Config::load($one.'/app.env')->get('BOOTSTRAP_OWNER_EMAIL'),'owner@school.edu.ph');
    });
    test('Named runs have distinct cryptographic keys, credentials, project and profile names',function()use($one,$two){
        $a=Config::load($one.'/app.env');$b=Config::load($two.'/app.env');foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY','BACKUP_PUBLIC_KEY','DEPLOYMENT_EPOCH','DB_PASSWORD']as $key)check($a->get($key)!==$b->get($key),'Reused '.$key);
        equal(OwnerDemoProfile::verify($one,'default')['url'],'http://localhost:8092');equal(OwnerDemoProfile::verify($two,'class2')['project'],'ec-ipoms-owner-demo-class2');
        $compose=Config::load($two.'/compose.env');equal($compose->get('ECIPOMS_OWNER_DEMO_PROFILE'),'./storage/owner-demo/class2');equal($compose->get('ECIPOMS_OWNER_DEMO_IMAGE'),'ec-ipoms-owner-demo-class2:local');
    });
    test('Existing profiles refuse overwrite and invalid names or placeholder emails cannot create a profile',function()use($root,$one,$smtp,$temp){
        $before=fileHashes($one);denied(fn()=>OwnerDemoProfile::create($root,$one,'default','8092','another@school.edu.ph',$smtp),'DEMO_EXISTS');equal(fileHashes($one),$before);
        foreach(['../live','ec/ipoms','-fresh','Fresh','invalid-','a'.str_repeat('b',24)]as $name)denied(fn()=>OwnerDemoProfile::project($name),'DEMO_NAME');
        $empty=$temp.'/bad';mkdir($empty,0700);foreach(['owner@example.com','owner@example.test','not-email']as $email)denied(fn()=>OwnerDemoProfile::create($root,$empty,'bad','8092',$email,$smtp),'DEMO_EMAIL');equal(count(array_diff(scandir($empty),['.','..'])),0);
        denied(fn()=>OwnerDemoProfile::port('08092'),'DEMO_PORT');
    });
    test('SMTP file transport is rejected and sender edits cannot change deployment identity',function()use($one,$temp,$root){
        denied(fn()=>OwnerDemoProfile::smtp(new Config(['MAIL_TRANSPORT'=>'file'])),'DEMO_SMTP');
        $worker=$one.'/worker.env';$original=file_get_contents($worker);file_put_contents($worker,str_replace('synthetic-only-sender-password','updated-synthetic-sender-password',$original));equal(OwnerDemoProfile::verify($one,'default')['configuration'],'valid');
        file_put_contents($worker,str_replace('DB_DSN='.OwnerDemoProfile::DSN,'DB_DSN=mysql:host=live;dbname=existing',$original));denied(fn()=>OwnerDemoProfile::verify($one,'default'),'DEMO_CONFIG');file_put_contents($worker,$original);
        symlink($one.'/worker.env',$temp.'/linked.env');mkdir($temp.'/symlink-source',0700);denied(fn()=>OwnerDemoProfile::create($root,$temp.'/symlink-source','linked','8094','owner@school.edu.ph',$temp.'/linked.env'),'DEMO_CONFIG');
    });
    $cfg=Config::load($one.'/app.env');$db=new Database(new SqlitePdoDriver($temp.'/new-demo.sqlite'));$clock=new TestClock();Migrator::migrate($db,$cfg);$app=new Application($cfg,$db,$clock,new TestFactors());
    test('Current migrations and fresh cafe preparation create no owner, staff, opening stock or orders',function()use($app){
        Installer::cafeDefaults($app,8);CafeCatalogUpgrade::run($app);$fresh=OwnerDemoProfile::assertFresh($app);equal($fresh['counts']['staff'],0);equal($fresh['counts']['email_outbox'],0);equal($app->onboarding->options()['owner_setup_allowed'],true);
        equal((int)$app->db->one('SELECT COUNT(*) AS n FROM menu_items')['n'],91);equal((int)$app->db->one('SELECT COUNT(*) AS n FROM dining_tables')['n'],8);equal((float)$app->db->one('SELECT COALESCE(SUM(current_stock),0) AS n FROM inventory_items')['n'],0.0);
    });
    test('An unselected mailbox cannot claim the fresh owner demo',function()use($app){
        $app->onboarding->register(['kind'=>'owner','full_name'=>'Other person','username'=>'other_person','email'=>'another@school.edu.ph'],'other-browser','127.0.0.2');
        equal((int)$app->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);equal((int)$app->db->one('SELECT COUNT(*) AS n FROM email_outbox')['n'],0);equal($app->onboarding->options()['owner_setup_allowed'],true);
    });
    test('The normal five-minute email-link service creates the first owner only after confirmation',function()use($app,$cfg,$clock,$one,$temp){
        $app->onboarding->register(['kind'=>'owner','full_name'=>'Classroom owner','username'=>'classroom_owner','email'=>'owner@school.edu.ph'],'private-demo-browser','127.0.0.1');equal((int)$app->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);
        $link=$app->db->one('SELECT * FROM account_links');equal(strtotime($link['expires_at'])-strtotime($link['created_at']),300);
        $worker=new Config([...Config::load($one.'/worker.env')->all(),'MAIL_TRANSPORT'=>'file','MAIL_SINK_DIR'=>$temp.'/test-only-mail']);
        $mail=new MailWorker($app->db,$cfg,$worker,$clock);equal($mail->run(20)['accepted'],1);$files=glob($temp.'/test-only-mail/*.eml');equal(count($files),1);$text=file_get_contents($files[0]);
        check(preg_match('~http://localhost:8092/\?account_link=([A-Za-z0-9_-]{43})~',$text,$match)===1,'Expected a link to this demo origin');check(!str_contains($text,'Code: '));
        $password='DemoOwner-2026!';$result=$app->onboarding->complete(['token'=>$match[1],'password'=>$password,'confirmation'=>$password],'private-demo-browser','127.0.0.1');equal($result['awaiting_approval'],false);
        $owner=$app->db->one('SELECT * FROM staff');equal((int)$owner['is_owner'],1);equal($owner['status'],'active');check($owner['email_verified_at']!==null);check(password_verify($password,$owner['password_hash']));equal((int)$app->db->one('SELECT COUNT(*) AS n FROM staff')['n'],1);equal($app->onboarding->options()['owner_setup_allowed'],false);equal((int)$app->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1')['bootstrap_complete'],1);
        $login=$app->identity->login(['username'=>'classroom_owner','password'=>$password],'private-demo-browser','127.0.0.1');equal($login['scope'],'normal');equal((int)$app->identity->current($login['session_token'],'private-demo-browser')['is_owner'],1);
        denied(fn()=>OwnerDemoProfile::assertFresh($app),'DEMO_NOT_FRESH');
    });
    test('A claimed demo profile is preserved and a separate named profile remains unclaimed',function()use($root,$one,$two,$smtp){
        $before=fileHashes($one);denied(fn()=>OwnerDemoProfile::create($root,$one,'default','8092','owner@school.edu.ph',$smtp),'DEMO_EXISTS');equal(fileHashes($one),$before);
        $cfg=Config::load($two.'/app.env');$db=new Database(new SqlitePdoDriver());Migrator::migrate($db,$cfg);$app=new Application($cfg,$db,new TestClock(),new TestFactors());equal(OwnerDemoProfile::assertFresh($app)['counts']['staff'],0);equal($app->onboarding->options()['owner_setup_allowed'],true);
    });
}finally{removeFixture($temp);}
$failed=count(array_filter($results,static fn($row)=>!$row['pass']));$report=['suite'=>'Owner demo profile and normal owner-link services v0.7.3','passed'=>count($results)-$failed,'failed'=>$failed,'validation'=>'Native PHP with isolated SQLite and a test-only private mail sink. No Docker daemon, MySQL container, SMTP connection, real email or browser was used.','tests'=>$results];file_put_contents(__DIR__.'/owner-demo-profile-v073-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");echo "\n".$report['passed']." passed; $failed failed. No real email was sent.\n";exit($failed?1:0);
