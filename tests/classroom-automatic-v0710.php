<?php
declare(strict_types=1);
/** Real services, actual CLI/HTTP dispatch and disposable SQLite; no live installation or mail. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Migrator,PdoDriver,Problem};
use Eclissi\Http\Kernel;
use Eclissi\Tools\ClassroomInventory;
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

const CA_PASSWORD='A reliable test passphrase 456!';
$checks=[];
function caTest(string $name,callable $run):void {
    global $checks;
    try{$run();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $error){$checks[]=['name'=>$name,'pass'=>false,'error'=>$error->getMessage(),'at'=>basename($error->getFile()).':'.$error->getLine()];echo "FAIL $name: {$error->getMessage()}\n";}
}
function caSame(mixed $actual,mixed $expected,string $message='Values differ'):void {
    if($actual!==$expected)throw new RuntimeException($message.'; expected '.json_encode($expected).' got '.json_encode($actual));
}
function caAssert(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);}
function caDeny(callable $run,string $type):void {
    try{$run();}catch(Problem $error){caSame($error->type,$type,'Unexpected rejection');return;}
    throw new RuntimeException('Expected rejection '.$type);
}
function caFixture(bool $fresh=false,string $path=':memory:',array $overrides=[]):Fixture {
    $f=new Fixture($fresh?':memory:':$path);
    $f->clock->time=(new DateTimeImmutable('2026-12-05 10:00:00',new DateTimeZone('Asia/Manila')))->getTimestamp();
    $cfg=new Config([...$f->app->config->all(),'APP_ENV'=>'development','BILLING_MODE'=>'demo','BOOTSTRAP_OWNER_EMAIL'=>'firstowner@example.test',...$overrides]);
    if($fresh){$db=new Database(new SqlitePdoDriver($path));Migrator::migrate($db,$cfg);$f->users=[];}
    else {$db=$f->app->db;$db->update('system_state',1,['bootstrap_complete'=>1]);}
    $f->app=new Application($cfg,$db,$f->clock,new TestFactors());
    return $f;
}
function caCount(Fixture $f,string $table):int {
    $f->app->db->identifier($table);return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];
}
function caSnapshot(Fixture $f):array {
    $all=[];
    foreach($f->app->db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $row){
        $table=$row['name'];$f->app->db->identifier($table);$all[$table]=$f->app->db->rows('SELECT * FROM `'.$table.'` ORDER BY rowid');
    }
    return $all;
}
function caInventory(Fixture $f):array {
    $snapshot=caSnapshot($f);
    return array_filter($snapshot,static fn($key)=>str_starts_with($key,'inventory_')||in_array($key,['suppliers','supplier_details','purchases','catalog_setup_runs'],true),ARRAY_FILTER_USE_KEY);
}
function caManifest(Fixture $f):?array {
    $row=$f->app->db->one('SELECT summary_json FROM catalog_setup_runs WHERE source_key=?',[ClassroomInventory::SOURCE_KEY]);
    return $row?json_decode($row['summary_json'],true,128,JSON_THROW_ON_ERROR):null;
}
function caLogin(Fixture $f,string $username='owner1',string $password=CA_PASSWORD):array {
    return $f->app->login(['username'=>$username,'password'=>$password],'automatic-test-browser','automatic-test-ip');
}
function caDispatch(Fixture $f,string $method,string $path,array $data=[],?string $token=null):array {
    $_SESSION=['csrf'=>'synthetic-csrf'];if($token!==null)$_SESSION['login_token']=$token;$_COOKIE=[];
    $kernel=new Kernel($f->app);
    foreach(['input'=>$data,'context'=>'automatic-test-browser','ip'=>'automatic-test-ip']as $property=>$value)(new ReflectionProperty($kernel,$property))->setValue($kernel,$value);
    return (new ReflectionMethod($kernel,'dispatch'))->invoke($kernel,$method,$path);
}
function caToken(Fixture $f):string {
    $keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    $row=$f->app->db->one("SELECT ciphertext FROM email_outbox WHERE purpose='account_link' ORDER BY created_at DESC,id DESC");
    $payload=json_decode(sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys),true,64,JSON_THROW_ON_ERROR);
    parse_str((string)parse_url($payload['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}
function caCreateFirstOwner(Fixture $f):string {
    $f->app->onboarding->register(['kind'=>'owner','full_name'=>'Teacher First Owner','username'=>'firstowner','email'=>'firstowner@example.test'],'registration-browser','registration-ip');
    $token=caToken($f);$password='Teacher!739';
    $completed=$f->app->onboarding->complete(['token'=>$token,'password'=>$password,'confirmation'=>$password],'registration-browser','registration-ip');
    caSame($completed['awaiting_approval'],false);caSame(caCount($f,'staff'),1);
    $f->users['firstowner']=(int)$f->app->db->one('SELECT id FROM staff')['id'];
    return $password;
}
function caCommand(array $command):array {
    $process=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Cannot run isolated PHP command');
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($process),$out,$err];
}
function caEnv(Fixture $f,string $path,string $dbPath):void {
    $text='';foreach([...$f->app->config->all(),'DB_DSN'=>'sqlite:'.$dbPath,'DB_USER'=>'','DB_PASSWORD'=>'']as $key=>$value)$text.=$key.'='.$value."\n";
    file_put_contents($path,$text);chmod($path,0600);
}
function caRemove(string $path):void {
    if(is_dir($path)&&!is_link($path)){foreach(scandir($path)as $entry)if($entry!=='.'&&$entry!=='..')caRemove($path.'/'.$entry);rmdir($path);}
    elseif(file_exists($path)||is_link($path))unlink($path);
}

if(($argv[1]??'')==='--concurrent-prepare'){
    $cfg=Config::load($argv[2]);$app=new Application($cfg,new Database(new PdoDriver($cfg)));
    echo json_encode(ClassroomInventory::prepare($app),JSON_THROW_ON_ERROR);exit;
}

caTest('Automatic installation preparation needs no username and records explicit automatic provenance',function(){
    $f=caFixture();$before=$f->app->db->rows('SELECT * FROM staff ORDER BY id');$result=ClassroomInventory::prepare($f->app);
    caSame($result['status'],'loaded');caSame($result['manifest']['recorded_by']['id'],$f->users['owner1']);caSame($result['manifest']['automatic'],true);caSame($result['manifest']['executed_via'],'automatic-classroom-setup');
    caAssert(str_contains($result['manifest']['attribution_note'],'not a manual stock entry'),'Automatic provenance is missing');
    caSame(caCount($f,'inventory_items'),7);caSame(caCount($f,'inventory_lots'),9);caSame(caCount($f,'inventory_purchase_orders'),2);
    caSame($f->app->db->rows('SELECT * FROM staff ORDER BY id'),$before);caSame(caCount($f,'authentication_sessions'),0);caSame(caCount($f,'email_outbox'),0);
    $event=$f->app->db->one('SELECT * FROM audit_events WHERE action=?',['inventory.classroom_samples_loaded']);$data=json_decode($event['payload'],true);caSame($data['automatic'],true);caSame($data['executed_via'],'automatic-classroom-setup');$f->app->audit->verify();
});

caTest('An unusable first owner is skipped; no usable owner defers without creating accounts or stock',function(){
    $f=caFixture();$f->app->db->update('staff',$f->users['owner1'],['status'=>'inactive']);$result=ClassroomInventory::prepare($f->app);caSame($result['manifest']['recorded_by']['id'],$f->users['owner2']);
    foreach(['status','email_verified_at','security_ready_at','quarantine_until']as $field){
        $f=caFixture();$value=match($field){'status'=>'inactive','quarantine_until'=>'2099-01-01 00:00:00',default=>null};
        foreach(['owner1','owner2']as $name)$f->app->db->update('staff',$f->users[$name],[$field=>$value]);
        $before=caSnapshot($f);$result=ClassroomInventory::prepare($f->app);caSame($result['status'],'owner_setup_pending');caSame(caSnapshot($f),$before,'A deferred setup changed rows');
    }
});

caTest('Production, non-demo configuration and a saved real-billing profile never receive automatic samples',function(){
    foreach([['APP_ENV'=>'production'],['APP_ENV'=>'test'],['BILLING_MODE'=>'live'],['BILLING_MODE'=>'']]as $values){
        $f=caFixture(false,':memory:',$values);$before=caSnapshot($f);caSame(ClassroomInventory::prepare($f->app)['status'],'not_applicable');caSame(caSnapshot($f),$before);
        $login=caLogin($f);caSame($login['scope'],'normal');caSame(caCount($f,'inventory_items'),0);caAssert(!isset($login['classroom_inventory']),'Non-demo login displays a sample warning');
    }
    $f=caFixture();$profile=$f->app->billing->profile();$profile['mode']='verified';$f->app->db->insert('billing_settings',['id'=>1,'payload'=>Crypto::canonical($profile),'record_version'=>1,'updated_by'=>$f->users['owner1'],'updated_at'=>$f->clock->now()]);
    $before=caSnapshot($f);caSame(ClassroomInventory::prepare($f->app)['status'],'not_applicable');caSame(caSnapshot($f),$before);caLogin($f);caSame(caCount($f,'inventory_items'),0);
});

caTest('A fresh genuine owner registration stays independent; first successful sign-in prepares stock automatically',function(){
    $f=caFixture(true);$before=caSnapshot($f);caSame(ClassroomInventory::prepare($f->app)['status'],'owner_setup_pending');caSame(caSnapshot($f),$before);caSame($f->app->onboarding->options()['owner_setup_allowed'],true);
    $password=caCreateFirstOwner($f);caSame(caCount($f,'inventory_items'),0);caSame(caManifest($f),null);caSame($f->app->onboarding->options()['owner_setup_allowed'],false);
    $result=caLogin($f,'firstowner',$password);caSame($result['scope'],'normal');caAssert(!isset($result['classroom_inventory']),'Successful setup should be quiet');caSame(caCount($f,'inventory_items'),7);caSame(caCount($f,'staff'),1);
    $manifest=caManifest($f);caSame($manifest['executed_via'],'automatic-owner-sign-in');caSame($manifest['recorded_by']['id'],$f->users['firstowner']);caSame($f->app->identity->current($result['session_token'],'automatic-test-browser')['id'],$f->users['firstowner']);$f->app->audit->verify();
});

caTest('Actual POST login dispatch uses the authenticated owner, while employee login and reads never seed',function(){
    $f=caFixture();$before=caInventory($f);caDispatch($f,'GET','/api/auth/options');caSame(caInventory($f),$before);
    $employee=caDispatch($f,'POST','/api/auth/login',['username'=>'lead','password'=>CA_PASSWORD]);caSame($employee['user']['role'],'lead');caSame(caInventory($f),$before);caAssert(!isset($employee['classroom_inventory']),'Employee login received setup state');
    caDispatch($f,'GET','/api/state',[],$employee['session_token']);caSame(caInventory($f),$before);
    $owner=caDispatch($f,'POST','/api/auth/login',['username'=>'owner2','password'=>CA_PASSWORD]);caSame($owner['user']['id'],$f->users['owner2']);caSame(caManifest($f)['recorded_by']['id'],$f->users['owner2']);caSame(caCount($f,'inventory_items'),7);
});

caTest('Failed sign-in, non-owner, stale scope and revoked authority cannot trigger automatic inventory',function(){
    $f=caFixture();caDeny(fn()=>caLogin($f,'owner1','Wrong-pass-97'),'INVALID_LOGIN');caSame(caCount($f,'inventory_items'),0);caSame(caCount($f,'authentication_sessions'),0);
    foreach([
        [$f->actor('lead'),'FORBIDDEN'],
        [[...$f->actor('owner1'),'access_version'=>999],'ACCESS_REVOKED'],
        [[...$f->actor('owner1'),'scope'=>'preauth'],'LOGIN_REQUIRED']
    ]as [$actor,$type]){ $before=caSnapshot($f);caDeny(fn()=>ClassroomInventory::afterOwnerLogin($f->app,$actor),$type);caSame(caSnapshot($f),$before); }
    $actor=$f->actor('owner1');$f->app->db->update('staff',$f->users['owner1'],['is_owner'=>0]);$before=caSnapshot($f);caDeny(fn()=>ClassroomInventory::afterOwnerLogin($f->app,$actor),'FORBIDDEN');caSame(caSnapshot($f),$before);
});

caTest('Sample failure after first-owner registration preserves the account and usable login; next sign-in retries',function(){
    $f=caFixture(true);$db=$f->app->db;$db->run("CREATE TRIGGER classroom_auto_failure BEFORE INSERT ON inventory_purchase_orders BEGIN SELECT RAISE(ABORT,'synthetic stock setup fault'); END");
    $password=caCreateFirstOwner($f);$account=$db->one('SELECT * FROM staff');$inventory=caInventory($f);
    $login=caLogin($f,'firstowner',$password);caSame($login['classroom_inventory']['status'],'pending');caAssert(!str_contains($login['classroom_inventory']['message'],'synthetic stock setup fault'),'Internal fault escaped');caSame($login['scope'],'normal');
    caSame($db->one('SELECT * FROM staff'),$account);caSame(caInventory($f),$inventory);caSame(caManifest($f),null);caSame($f->app->identity->current($login['session_token'],'automatic-test-browser')['id'],(int)$account['id']);
    caSame((int)$db->one('SELECT bootstrap_complete FROM system_state WHERE id=1')['bootstrap_complete'],1);caAssert($db->one('SELECT consumed_at FROM account_links')['consumed_at']!==null,'Owner link completion was rolled back');
    $db->run('DROP TRIGGER classroom_auto_failure');$retry=caLogin($f,'firstowner',$password);caAssert(!isset($retry['classroom_inventory']),'Retry did not recover');caSame(caCount($f,'inventory_items'),7);caSame(caCount($f,'staff'),1);$f->app->audit->verify();
});

caTest('A reserved-name collision preserves inventory and returns a nonblocking owner notice',function(){
    $f=caFixture();$f->app->inventory->supplier($f->actor('lead'),['name'=>'Sample Cafe Supply','notes'=>'Keep this pre-existing supplier']);$before=caInventory($f);
    $result=caLogin($f);caSame($result['classroom_inventory']['status'],'pending');caSame(caInventory($f),$before);caSame(caManifest($f),null);caSame($f->app->identity->current($result['session_token'],'automatic-test-browser')['role'],'owner');
});

caTest('Already-loaded v0.7.9 samples and teacher edits survive automatic upgrade and later owner logins',function(){
    $f=caFixture();$db=$f->app->db;$loaded=ClassroomInventory::run($f->app,['owner-username'=>'owner2','confirm-demo'=>'1']);
    // Match the older persisted v0.7.9 manifest, which has no automatic-attribution fields.
    $old=$loaded['manifest'];unset($old['automatic'],$old['attribution_note']);$row=$db->one('SELECT id FROM catalog_setup_runs WHERE source_key=?',[ClassroomInventory::SOURCE_KEY]);$db->update('catalog_setup_runs',(int)$row['id'],['summary_json'=>Crypto::canonical($old)]);
    $wings=$db->record('inventory_items',$old['items']['wings']['id']);$f->app->inventory->useStock($f->actor('lead'),['inventory_id'=>$wings['id'],'version'=>$wings['record_version'],'quantity'=>'500','kind'=>'usage','reason'=>'Teacher changed the existing sample','submission_key'=>Crypto::token()]);
    $before=caSnapshot($f);$result=ClassroomInventory::prepare($f->app);caSame($result['replayed'],true);caSame($result['manifest'],$old);caSame(caSnapshot($f),$before,'Automatic upgrade replay changed data');
    $inventory=caInventory($f);$f->clock->advance(9*86400);caLogin($f);caSame(caInventory($f),$inventory);caSame(caManifest($f),$old);caSame((int)$db->record('inventory_items',$wings['id'])['current_stock'],5500*10000);
    caSame((int)$db->one('SELECT COUNT(*) AS n FROM audit_events WHERE action=?',['inventory.classroom_samples_loaded'])['n'],1);$f->app->audit->verify();
});

caTest('Inventory-authorized accounts see the same cafe-wide sample rows, independent of who signed in first',function(){
    $f=caFixture();caLogin($f,'owner2');$f->app->db->update('staff',$f->users['cashier'],['role_id'=>6]);$f->app->db->update('staff',$f->users['kitchen'],['role_id'=>5]);$expected=null;
    foreach(['owner1','owner2','lead','cashier','kitchen']as $name){$rows=$f->app->inventory->list($f->actor($name))['items'];$ids=array_column($rows,'id');sort($ids);caSame(count($ids),7);if($expected===null)$expected=$ids;else caSame($ids,$expected);}
    caSame(caCount($f,'inventory_items'),7);caSame(caCount($f,'suppliers'),2);
});

caTest('The normal prepare-cafe CLI loads existing classrooms and leaves a fresh ownerless installation empty',function(){
    $root=dirname(__DIR__);$temporary=sys_get_temp_dir().'/ecipoms-auto-cli-'.bin2hex(random_bytes(7));mkdir($temporary,0700);
    try{
        foreach([false,true]as $fresh){
            $name=$fresh?'fresh':'existing';$path=$temporary.'/'.$name.'.sqlite';$f=caFixture($fresh,$path);$config=$temporary.'/'.$name.'.env';caEnv($f,$config,$path);
            $command=[PHP_BINARY,$root.'/bin/console.php','prepare-cafe','--config='.$config];if($fresh)$command[]='--fresh=1';
            [$code,$stdout,$stderr]=caCommand($command);caSame($code,0,'CLI failed: '.$stdout.$stderr);$result=json_decode($stdout,true,128,JSON_THROW_ON_ERROR);
            caSame($result['classroom_inventory']['status'],$fresh?'owner_setup_pending':'loaded');caSame(caCount($f,'staff'),$fresh?0:6);
            caSame((int)$f->app->db->one("SELECT COUNT(*) AS n FROM inventory_items WHERE name LIKE 'Sample %'")['n'],$fresh?0:7);
            if($fresh){caSame(caCount($f,'purchases'),0);caSame(caCount($f,'inventory_transactions'),0);caSame((int)$f->app->db->one('SELECT COALESCE(SUM(current_stock),0) AS n FROM inventory_items')['n'],0);}
            else{[$again,$out,$err]=caCommand($command);caSame($again,0,$out.$err);caSame(json_decode($out,true,128)['classroom_inventory']['replayed'],true);caSame(caCount($f,'inventory_lots'),9);}
        }
    }finally{caRemove($temporary);}
});

caTest('Two concurrent automatic preparations commit one fixture and return the same manifest',function(){
    $temporary=sys_get_temp_dir().'/ecipoms-auto-race-'.bin2hex(random_bytes(7));mkdir($temporary,0700);
    try{
        $path=$temporary.'/cafe.sqlite';$f=caFixture(false,$path);$config=$temporary.'/app.env';caEnv($f,$config,$path);$processes=[];
        for($i=0;$i<2;$i++){$process=proc_open([PHP_BINARY,__FILE__,'--concurrent-prepare',$config],[1=>['pipe','w'],2=>['pipe','w']],$pipes);caAssert(is_resource($process),'Cannot run concurrent fixture');$processes[]=[$process,$pipes];}
        $results=[];
        foreach($processes as [$process,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);caSame(proc_close($process),0,'Concurrent setup failed: '.$out.$err);$results[]=json_decode($out,true,128,JSON_THROW_ON_ERROR);}
        caSame(count(array_filter($results,static fn($r)=>$r['applied'])),1);caSame(Crypto::canonical($results[0]['manifest']),Crypto::canonical($results[1]['manifest']));
        caSame(caCount($f,'inventory_items'),7);caSame(caCount($f,'suppliers'),2);caSame(caCount($f,'inventory_lots'),9);caSame(caCount($f,'inventory_purchase_orders'),2);$f->app->audit->verify();
    }finally{caRemove($temporary);}
});

$root=dirname(__DIR__);$failed=count(array_filter($checks,static fn($row)=>!$row['pass']));$hashes=[];
foreach(['app/Tools/ClassroomInventory.php','app/Application.php','app/Http/Kernel.php','bin/console.php','database/classroom_inventory.json','tests/classroom-automatic-v0710.php','composer.json']as $file)$hashes[$file]=hash_file('sha256',$root.'/'.$file);
$report=['release'=>'0.7.10','generated_at'=>gmdate('c'),'passed'=>count($checks)-$failed,'failed'=>$failed,'checks'=>$checks,'source_sha256'=>$hashes,
    'scope'=>'Real application login, route dispatch, prepare-cafe CLI, inventory/purchasing and audit services with disposable SQLite, including concurrent PHP processes. No live host, browser rendering, Docker, MySQL concurrency, real email or GitHub operation.'];
$output=getenv('ECIPOMS_AUTOMATIC_QA_OUTPUT')?:$root.'/docs/qa/v0.7.10/classroom-automatic-results.json';if(!is_dir(dirname($output)))mkdir(dirname($output),0775,true);file_put_contents($output,json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode(['passed'=>$report['passed'],'failed'=>$failed,'output'=>$output],JSON_THROW_ON_ERROR)."\n";
exit($failed?1:0);
