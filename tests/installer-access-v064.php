<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Migrator,Problem,Clock};
use Eclissi\Tools\{Installer,LanSetup,RemoteSetup};
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

$passed=0;$failed=0;$root=dirname(__DIR__);
function check(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function equal(mixed $a,mixed $b,string $message='Values differ'):void {check($a===$b,$message);}
function denied(callable $fn,string $code):void {try{$fn();}catch(Problem $e){equal($e->type,$code,'Unexpected rejection: '.$e->type);return;}throw new RuntimeException('Expected rejection: '.$code);}
function test(string $name,callable $fn):void {global $passed,$failed;try{$fn();$passed++;echo "PASS $name\n";}catch(Throwable $e){$failed++;echo "FAIL $name: ".$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n";}}
function removeTree(string $path):void {if(is_dir($path)&&!is_link($path)){foreach(scandir($path)as $item)if($item!=='.'&&$item!=='..')removeTree($path.'/'.$item);rmdir($path);}elseif(file_exists($path)||is_link($path))unlink($path);}
function envBytes(array $values):string {return implode("\n",array_map(static fn($key)=>$key.'='.$values[$key],array_keys($values)))."\n";}
function command(array $argv):array {$p=proc_open($argv,[1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('Cannot run command');$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);return [$code,$out,$err];}

$temporary=sys_get_temp_dir().'/ecipoms-installer-v064-'.bin2hex(random_bytes(7));mkdir($temporary,0700);mkdir($temporary.'/config',0700);
copy($root.'/.env.example',$temporary.'/.env.example');copy($root.'/config/worker.example.env',$temporary.'/config/worker.example.env');
$docker=getenv('ECIPOMS_DOCKER');putenv('ECIPOMS_DOCKER=1');
try{
    Installer::keys($temporary);$cfg=Config::load($temporary.'/.env');$worker=Config::load($temporary.'/storage/private/worker.env');
    $db=new Database(new SqlitePdoDriver($temporary.'/fresh.sqlite'));Migrator::migrate($db,$cfg);$a=new Application($cfg,$db,new Clock(),new TestFactors());
    test('Fresh key setup binds the worker to the same trusted origin without creating staff',function()use($a,$cfg,$worker){
        equal($worker->get('APP_ORIGIN'),$cfg->get('APP_ORIGIN'));equal($worker->get('DEPLOYMENT_EPOCH'),$cfg->get('DEPLOYMENT_EPOCH'));equal($cfg->get('BOOTSTRAP_OWNER_EMAIL'),'');equal((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);
    });
    $before=file_get_contents($temporary.'/.env');$workerHash=hash_file('sha256',$temporary.'/storage/private/worker.env');
    test('Local owner selection changes only the allowlist setting and creates no account',function()use($a,$temporary,$before,$workerHash){
        $r=Installer::configureOwner($a,$temporary.'/.env','Selected.Owner@example.test');equal($r['account_created'],false);
        equal(file_get_contents($temporary.'/.env'),str_replace('BOOTSTRAP_OWNER_EMAIL=', 'BOOTSTRAP_OWNER_EMAIL=selected.owner@example.test',$before));
        equal(hash_file('sha256',$temporary.'/storage/private/worker.env'),$workerHash);equal((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n'],0);equal((int)$a->db->one('SELECT COUNT(*) AS n FROM email_outbox')['n'],0);
        if(PHP_OS_FAMILY!=='Windows')equal(fileperms($temporary.'/.env')&0777,0600);
    });
    test('Owner allowlist is repeat-safe and cannot silently change an existing selection',function()use($a,$temporary){
        $hash=hash_file('sha256',$temporary.'/.env');Installer::configureOwner($a,$temporary.'/.env','selected.owner@example.test');equal(hash_file('sha256',$temporary.'/.env'),$hash);
        denied(fn()=>Installer::configureOwner($a,$temporary.'/.env','different@example.test'),'OWNER_CONFIG');equal(hash_file('sha256',$temporary.'/.env'),$hash);
        symlink($temporary.'/.env',$temporary.'/linked.env');denied(fn()=>Installer::configureOwner($a,$temporary.'/linked.env','selected.owner@example.test'),'OWNER_CONFIG');unlink($temporary.'/linked.env');
    });
    $configured=Config::load($temporary.'/.env');
    test('The fresh prepare-cafe CLI loads the supplied cafe before any owner is created',function()use($a,$temporary,$root,$configured){
        $cli=$temporary.'/fresh-cli.env';Installer::privateWrite($cli,envBytes([...$configured->all(),'DB_DSN'=>'sqlite:'.$temporary.'/fresh.sqlite']));
        [$code,$out,$err]=command([PHP_BINARY,$root.'/bin/console.php','prepare-cafe','--fresh=1','--config='.$cli]);equal($code,0,'Fresh cafe command failed: '.$out.$err);
        $result=json_decode($out,true,32,JSON_THROW_ON_ERROR);equal($result['customer_summary']['owner_setup_pending'],true);equal($result['customer_summary']['profile']['document_kind'],'customer_summary');
        foreach(['staff'=>0,'menu_items'=>91,'inventory_items'=>101,'dining_tables'=>8,'discounts'=>2,'inventory_transactions'=>0,'purchases'=>0,'customer_orders'=>0]as $table=>$count)equal((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'],$count,'Unexpected fresh '.$table);
        equal((int)$a->db->one('SELECT SUM(current_stock) AS n FROM inventory_items')['n'],0);
        $tables=$a->db->rows('SELECT * FROM dining_tables ORDER BY id');equal(Installer::cafeDefaults($a,12)['status'],'already_applied');equal($a->db->rows('SELECT * FROM dining_tables ORDER BY id'),$tables);
    });
    test('A fresh LAN profile retains keys, selected mailbox and historical RP configuration',function()use($temporary,$configured){
        LanSetup::prepare($configured,$temporary,['host'=>'192.168.1.50','port'=>'8447','project'=>RemoteSetup::PROJECT,'demo'=>'1']);
        $lan=Config::load($temporary.'/storage/private/lan-app.env');
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY','BACKUP_PUBLIC_KEY','DEPLOYMENT_EPOCH','BOOTSTRAP_OWNER_EMAIL','WEBAUTHN_RP_ID']as $key)equal($lan->get($key),$configured->get($key),'LAN changed '.$key);
        equal($lan->get('DEMO_OWNER_SHOWCASE'),'0');equal($lan->get('DEMO_OWNER_LAN_SHOWCASE'),'0');equal($lan->get('APP_ORIGIN'),'https://192.168.1.50:8447');
    });
    test('New shared-address preparation supports a configured first owner without demo passwords',function()use($temporary,$db){
        foreach(['started','complete']as $state)Installer::privateWrite($temporary.'/storage/private/fresh-install.'.$state,RemoteSetup::PROJECT."\n");
        $path=$temporary.'/storage/private/lan-app.env';file_put_contents($path,str_replace('TRUSTED_PROXY_IPS=172.30.85.2','TRUSTED_PROXY_IPS=172.30.91.2',file_get_contents($path)));
        $hash=hash_file('sha256',$temporary.'/.env');$status=['BackendState'=>'Running','Self'=>['DNSName'=>'ecipoms.synthetic-tailnet.ts.net','ID'=>'test-node-id','Online'=>true]];
        $r=RemoteSetup::prepare($temporary,$status,$db);equal($r['url'],'https://ecipoms.synthetic-tailnet.ts.net');equal($r['writes'],true);
        equal(hash_file('sha256',$temporary.'/.env'),$hash);check(!is_file($temporary.'/storage/private/demo-owner-access.json'));equal(RemoteSetup::prepare($temporary,$status,$db)['writes'],false);
        equal(Config::load($temporary.'/storage/private/remote-app.env')->get('WEBAUTHN_RP_ID'),'localhost');
    });
    test('Existing owner accounts always close the local first-owner selection command',function()use($a,$temporary){
        $now=$a->clock->now();$a->db->insert('staff',['role_id'=>1,'full_name'=>'Preserved Owner','username'=>'preservedowner','email'=>'existing@example.test','email_key'=>'existing@example.test','password_hash'=>'preserved-hash','status'=>'inactive','is_owner'=>1,'created_at'=>$now,'updated_at'=>$now]);
        $before=$a->db->rows('SELECT * FROM staff');$hash=hash_file('sha256',$temporary.'/.env');
        denied(fn()=>Installer::configureOwner($a,$temporary.'/.env','selected.owner@example.test'),'BOOTSTRAP_CLOSED');equal($a->db->rows('SELECT * FROM staff'),$before);equal(hash_file('sha256',$temporary.'/.env'),$hash);
    });
    test('CLI mail worker sends an account link with only its restricted configuration',function()use($root,$temporary){
        $path=$temporary.'/worker-test.sqlite';$f=new Fixture($path);$origin='https://cafe.example.test';
        $cfg=new Config([...$f->app->config->all(),'APP_ENV'=>'development','APP_ORIGIN'=>$origin,'DB_DSN'=>'sqlite:'.$path]);
        $app=new Application($cfg,$f->app->db,new Clock(),new TestFactors());$app->onboarding->requestReset(['identifier'=>'owner1'],'worker-cli');
        $values=['APP_ENV'=>'development','APP_ORIGIN'=>$origin,'DEPLOYMENT_EPOCH'=>$cfg->get('DEPLOYMENT_EPOCH'),'DB_DSN'=>'sqlite:'.$path,'DB_USER'=>'','DB_PASSWORD'=>'','OUTBOX_PUBLIC_KEY'=>$cfg->get('OUTBOX_PUBLIC_KEY'),'OUTBOX_PRIVATE_KEY'=>$f->worker->get('OUTBOX_PRIVATE_KEY'),'MAIL_TRANSPORT'=>'file','MAIL_SINK_DIR'=>$temporary.'/mail-sink'];
        $workerPath=$temporary.'/restricted-worker.env';Installer::privateWrite($workerPath,envBytes($values));
        [$code,$out,$err]=command([PHP_BINARY,$root.'/bin/console.php','mail-worker','--worker='.$workerPath,'--limit=20']);equal($code,0,'CLI mail worker failed: '.$out.$err);
        $result=json_decode($out,true,32,JSON_THROW_ON_ERROR);equal($result['accepted'],1);equal($result['retry'],0);
        $files=glob($temporary.'/mail-sink/*.eml');equal(count($files),1);$mail=file_get_contents($files[0]);check(str_contains($mail,$origin.'/?account_link='));check(!str_contains($mail,'Code: '));
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY']as $key)check(!str_contains(file_get_contents($workerPath),$key.'='),'Worker has an application secret');
        // Existing profiles lacking APP_ORIGIN can receive a trusted public setting explicitly.
        unset($values['APP_ORIGIN']);$oldPath=$temporary.'/old-worker.env';Installer::privateWrite($oldPath,envBytes($values));
        [$code,$out]=command([PHP_BINARY,$root.'/bin/console.php','mail-check','--worker='.$oldPath,'--origin='.$origin]);equal($code,0,'Explicit worker origin failed');equal(json_decode($out,true)['trusted_origin'],$origin);
        [$code,$out]=command([PHP_BINARY,$root.'/bin/console.php','mail-check','--worker='.$oldPath,'--origin=https://attacker@cafe.example.test']);equal($code,1);equal(json_decode($out,true)['error'],'MAIL_ORIGIN');
    });
    test('Fresh launcher definitions require owner selection and never seed demonstration accounts',function()use($root){
        foreach(['setup-fresh.sh','setup-fresh.ps1']as $name){$text=file_get_contents($root.'/'.$name);check(str_contains($text,'configure-owner'));check(!str_contains($text,'seed-demo'));check(!str_contains($text,'demo-owner-access.json'));check(str_contains($text,'prepare-cafe'));}
        foreach(['compose.fresh.yaml','compose.lan.yaml','compose.remote.yaml']as $name)check(str_contains(file_get_contents($root.'/'.$name),'ECIPOMS_MAIL_ORIGIN:'),'Runtime mail origin absent: '.$name);
    });
}finally{
    if($docker===false)putenv('ECIPOMS_DOCKER');else putenv('ECIPOMS_DOCKER='.$docker);
    removeTree($temporary);
}
echo "\n$passed passed; $failed failed. Isolated local configuration and SQLite worker checks; no SMTP message or Docker service was started.\n";
exit($failed?1:0);
