<?php
declare(strict_types=1);
/** Disposable synthetic private files for upgrade orchestration tests; no real mailbox or MySQL. */
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Core\{Config,Database,PdoDriver};
use Eclissi\Tools\{Installer,LanSetup,RemoteSetup};
$fixtureRoot=$argv[1];$fixtureRemote=($argv[2]??'')==='remote';$fixtureControls=($argv[3]??'')==='1';
$fixtureLegacyRemote=($argv[4]??'legacy')==='legacy';
$fixtureModernOwner=($argv[5]??'legacy')==='modern';
function ufEnv(string $path,array $v):void {file_put_contents($path,implode("\n",array_map(fn($k)=>$k.'='.$v[$k],array_keys($v)))."\n");chmod($path,0600);}
mkdir($fixtureRoot.'/config',0700,true);copy(dirname(__DIR__).'/.env.example',$fixtureRoot.'/.env.example');copy(dirname(__DIR__).'/config/worker.example.env',$fixtureRoot.'/config/worker.example.env');
putenv('ECIPOMS_DOCKER=1');Installer::keys($fixtureRoot);
$app=Config::load($fixtureRoot.'/.env')->all();$app['DEMO_OWNER_SHOWCASE']=$fixtureModernOwner?'0':'1';
if($fixtureModernOwner)$app['BOOTSTRAP_OWNER_EMAIL']='selected-owner@example.test';
ufEnv($fixtureRoot.'/.env',$app);
$worker=Config::load($fixtureRoot.'/storage/private/worker.env')->all();$worker['MAIL_TRANSPORT']='smtp';$worker['MAIL_FROM']='synthetic@example.test';$worker['MAIL_USERNAME']='synthetic@example.test';$worker['MAIL_PASSWORD']='SYNTHETIC-NOT-A-GOOGLE-APP-PASSWORD';ufEnv($fixtureRoot.'/storage/private/worker.env',$worker);
LanSetup::prepare(new Config($app),$fixtureRoot,['host'=>'192.168.1.50','port'=>8447,'project'=>RemoteSetup::PROJECT,'demo'=>'1']);
$lan=Config::load($fixtureRoot.'/storage/private/lan-app.env')->all();$lan['TRUSTED_PROXY_IPS']='172.30.91.2';ufEnv($fixtureRoot.'/storage/private/lan-app.env',$lan);
foreach(['fresh-install.started','fresh-install.complete']as $name)Installer::privateWrite($fixtureRoot.'/storage/private/'.$name,RemoteSetup::PROJECT."\n");
if(!$fixtureModernOwner){Installer::privateWrite($fixtureRoot.'/storage/private/demo-access.json',"[]\n");Installer::privateWrite($fixtureRoot.'/storage/private/demo-owner-access.json',"{}\n");}
if($fixtureControls){
    $control=$lan;$control['SERVICE_CONTROL_ENABLED']='1';$control['SERVICE_CONTROL_PROJECT']=RemoteSetup::PROJECT;ufEnv($fixtureRoot.'/storage/private/control-app.env',$control);
    ufEnv($fixtureRoot.'/storage/private/control-worker.env',['APP_ENV'=>'development','DB_DSN'=>$lan['DB_DSN'],'DB_USER'=>'ec_control_'.bin2hex(random_bytes(6)),'DB_PASSWORD'=>'SYNTHETIC-CONTROL-ONLY','DEPLOYMENT_EPOCH'=>$lan['DEPLOYMENT_EPOCH'],'SERVICE_CONTROL_ENABLED'=>'1','SERVICE_CONTROL_PROJECT'=>RemoteSetup::PROJECT]);
    Installer::privateWrite($fixtureRoot.'/storage/private/control.enabled',json_encode(['project'=>RemoteSetup::PROJECT,'epoch_hash'=>hash('sha256',$lan['DEPLOYMENT_EPOCH']),'profile_sha256'=>hash_file('sha256',$fixtureRoot.'/storage/private/control-app.env')]));
}
if($fixtureRemote){
    $db=new Database(new PdoDriver(new Config(['DB_DSN'=>'sqlite::memory:'])));
    foreach(['CREATE TABLE system_state(id INTEGER PRIMARY KEY,epoch TEXT,bootstrap_complete INTEGER)','CREATE TABLE schema_migrations(id TEXT PRIMARY KEY,state TEXT)','CREATE TABLE staff(username TEXT,email_key TEXT,role_id INTEGER,is_owner INTEGER,status TEXT,email_verified_at TEXT)','CREATE TABLE business_days(status TEXT,active_slot INTEGER)','CREATE TABLE customer_orders(status TEXT)','CREATE TABLE dining_sessions(released_at TEXT)','CREATE TABLE initial_batches(status TEXT)','CREATE TABLE refill_requests(status TEXT)','CREATE TABLE service_control_state(id INTEGER PRIMARY KEY,active_job_id INTEGER)',"INSERT INTO schema_migrations VALUES('007_service_control','applied')",'INSERT INTO service_control_state VALUES(1,NULL)']as $sql)$db->run($sql);
    $db->run('INSERT INTO staff VALUES(?,?,1,1,?,?)',[$fixtureModernOwner?'selectedowner':'demoowner',$fixtureModernOwner?'selected-owner@example.test':'demoowner@example.test','active','2026-11-24 10:00:00']);
    $db->run('INSERT INTO system_state VALUES(1,?,1)',[$lan['DEPLOYMENT_EPOCH']]);
    RemoteSetup::prepare($fixtureRoot,['BackendState'=>'Running','Self'=>['DNSName'=>'ecipoms-fixture.tail12345.ts.net.','ID'=>'nSYNTHETIC-upgrade-fixture','Online'=>true]],$db);
    if($fixtureControls&&$fixtureLegacyRemote){
        // Reconstruct the exact earlier controls=true private layout; new prepare intentionally omits it.
        $control=Config::load($fixtureRoot.'/storage/private/control-app.env')->all();
        foreach(['APP_ORIGIN'=>'https://ecipoms-fixture.tail12345.ts.net','WEBAUTHN_RP_ID'=>'ecipoms-fixture.tail12345.ts.net','TRUSTED_PROXY_IPS'=>RemoteSetup::PROXY,'REMOTE_ENABLED'=>'1','REMOTE_PROVIDER'=>'tailscale-funnel','REQUIRE_HTTPS'=>'1','LAN_ENABLED'=>'1']as $key=>$value)$control[$key]=$value;
        ufEnv($fixtureRoot.'/storage/private/remote-control-app.env',$control);
        $file=$fixtureRoot.'/storage/private/remote.prepared.json';$manifest=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);$manifest['controls']=true;
        foreach(['control.enabled','control-app.env','control-worker.env']as $name)$manifest['source_hashes']['storage/private/'.$name]=hash_file('sha256',$fixtureRoot.'/storage/private/'.$name);
        $manifest['derived_hashes']['storage/private/remote-control-app.env']=hash_file('sha256',$fixtureRoot.'/storage/private/remote-control-app.env');
        file_put_contents($file,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    }

}
