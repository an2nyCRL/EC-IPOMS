<?php
declare(strict_types=1);
/** Real PHP/PDO SQLite configuration and preservation checks; no provider or Docker. */
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Core\Config;
use Eclissi\Tools\{Installer,LanSetup,RemoteSetup};

$cases=[];$project=dirname(__DIR__);
function test(string $name, callable $fn):void {
    global $cases;
    try{$fn();$cases[]=['name'=>$name,'pass'=>true];}
    catch(Throwable $e){$cases[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];}
}
function ok(bool $value, string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function envWrite(string $path,array $values):void {
    file_put_contents($path,implode("\n",array_map(fn($key)=>$key.'='.$values[$key],array_keys($values)))."\n");chmod($path,0600);
}
function removeTree(string $path):void {
    if(is_link($path)||is_file($path)){unlink($path);return;}
    foreach(scandir($path)?:[] as $name)if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);
    rmdir($path);
}
function fixture(callable $fn,bool $controls=true):void {
    global $project;
    $root=sys_get_temp_dir().'/ecipoms-remote-test-'.bin2hex(random_bytes(8));mkdir($root,0700);mkdir($root.'/config',0700);
    try{
        copy($project.'/.env.example',$root.'/.env.example');copy($project.'/config/worker.example.env',$root.'/config/worker.example.env');
        putenv('ECIPOMS_DOCKER=1');Installer::keys($root);
        $app=Config::load($root.'/.env')->all();$worker=Config::load($root.'/storage/private/worker.env')->all();
        $app['DB_DSN']='sqlite:'.$root.'/fixture.sqlite';$app['DEMO_OWNER_SHOWCASE']='1';
        $worker['DB_DSN']=$app['DB_DSN'];envWrite($root.'/.env',$app);envWrite($root.'/storage/private/worker.env',$worker);
        LanSetup::prepare(new Config($app),$root,['host'=>'192.168.1.50','port'=>8447,'project'=>RemoteSetup::PROJECT,'demo'=>'1']);
        $lan=Config::load($root.'/storage/private/lan-app.env')->all();$lan['TRUSTED_PROXY_IPS']='172.30.91.2';envWrite($root.'/storage/private/lan-app.env',$lan);
        foreach(['fresh-install.started','fresh-install.complete'] as $name)Installer::privateWrite($root.'/storage/private/'.$name,RemoteSetup::PROJECT."\n");
        Installer::privateWrite($root.'/storage/private/demo-access.json',"[]\n");Installer::privateWrite($root.'/storage/private/demo-owner-access.json',"{}\n");
        if($controls){
            $control=$lan;$control['SERVICE_CONTROL_ENABLED']='1';$control['SERVICE_CONTROL_PROJECT']=RemoteSetup::PROJECT;
            envWrite($root.'/storage/private/control-app.env',$control);
            envWrite($root.'/storage/private/control-worker.env',['APP_ENV'=>'development','DB_DSN'=>$lan['DB_DSN'],'DB_USER'=>'ec_control_'.bin2hex(random_bytes(6)),'DB_PASSWORD'=>base64_encode(random_bytes(24)),'DEPLOYMENT_EPOCH'=>$lan['DEPLOYMENT_EPOCH'],'SERVICE_CONTROL_ENABLED'=>'1','SERVICE_CONTROL_PROJECT'=>RemoteSetup::PROJECT]);
            Installer::privateWrite($root.'/storage/private/control.enabled',json_encode(['project'=>RemoteSetup::PROJECT,'epoch_hash'=>hash('sha256',$lan['DEPLOYMENT_EPOCH']),'profile_sha256'=>hash_file('sha256',$root.'/storage/private/control-app.env')]));
        }
        $pdo=new PDO($app['DB_DSN']);$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        foreach([
            'CREATE TABLE system_state(id INTEGER PRIMARY KEY,epoch TEXT)',
            'CREATE TABLE schema_migrations(id TEXT PRIMARY KEY,state TEXT)',
            'CREATE TABLE staff(username TEXT,email_key TEXT,role_id INTEGER,is_owner INTEGER,status TEXT)',
            'CREATE TABLE business_days(status TEXT,active_slot INTEGER)',
            'CREATE TABLE customer_orders(status TEXT)',
            'CREATE TABLE dining_sessions(released_at TEXT)',
            'CREATE TABLE initial_batches(status TEXT)',
            'CREATE TABLE refill_requests(status TEXT)',
            'CREATE TABLE service_control_state(id INTEGER PRIMARY KEY,active_job_id INTEGER)',
            "INSERT INTO schema_migrations VALUES('007_service_control','applied')",
            "INSERT INTO staff VALUES('demoowner','demoowner@example.test',1,1,'active')",
            "INSERT INTO staff VALUES('employee1','employee1@example.test',3,0,'active')",
            "INSERT INTO business_days VALUES('closed',NULL)",
            "INSERT INTO customer_orders VALUES('paid')",
            "INSERT INTO dining_sessions VALUES('2026-11-18 00:00:00')",
            "INSERT INTO initial_batches VALUES('served')",
            "INSERT INTO refill_requests VALUES('completed')",
            'INSERT INTO service_control_state VALUES(1,NULL)'
        ] as $sql)$pdo->exec($sql);
        $statement=$pdo->prepare('INSERT INTO system_state VALUES(1,?)');$statement->execute([$lan['DEPLOYMENT_EPOCH']]);
        $fn($root,$pdo);
    }finally{unset($pdo,$statement);removeTree($root);}
}
function snapshot(string $root):array {
    $values=[];$iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
    foreach($iterator as $file)if($file->isFile()&&!$file->isLink())$values[substr($file->getPathname(),strlen($root)+1)]=hash_file('sha256',$file->getPathname());
    ksort($values);return $values;
}
function node():array {return ['BackendState'=>'Running','Self'=>['DNSName'=>'ecipoms-demo.tail12345.ts.net.','ID'=>'nSYNTHETIC-node-1','Online'=>true]];}
function route(bool $public=true):array {return ['TCP'=>['443'=>['HTTPS'=>true]],'Web'=>['ecipoms-demo.tail12345.ts.net:443'=>['Handlers'=>['/'=>['Proxy'=>RemoteSetup::TARGET]]]],'AllowFunnel'=>['ecipoms-demo.tail12345.ts.net:443'=>$public]];}
function rejects(callable $fn):void {try{$fn();}catch(Throwable){return;}throw new RuntimeException('Expected refusal');}
/** Construct the exact historical v0.6.1 manifest shape before testing its read-only validation. */
function legacyRemote(string $root):void {
    RemoteSetup::prepare($root,node());
    $profile=Config::load($root.'/storage/private/control-app.env')->all();
    foreach(['APP_ORIGIN'=>'https://ecipoms-demo.tail12345.ts.net','WEBAUTHN_RP_ID'=>'ecipoms-demo.tail12345.ts.net','TRUSTED_PROXY_IPS'=>RemoteSetup::PROXY,'REMOTE_ENABLED'=>'1','REMOTE_PROVIDER'=>'tailscale-funnel','REQUIRE_HTTPS'=>'1','LAN_ENABLED'=>'1'] as $key=>$value)$profile[$key]=$value;
    envWrite($root.'/storage/private/remote-control-app.env',$profile);
    $path=$root.'/storage/private/remote.prepared.json';$manifest=json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);$manifest['controls']=true;
    foreach(['control.enabled','control-app.env','control-worker.env'] as $name)$manifest['source_hashes']['storage/private/'.$name]=hash_file('sha256',$root.'/storage/private/'.$name);
    $manifest['derived_hashes']['storage/private/remote-control-app.env']=hash_file('sha256',$root.'/storage/private/remote-control-app.env');
    file_put_contents($path,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
}

test('native PDO preflight is read-only for saved records and private files',fn()=>fixture(function($root){$before=snapshot($root);ok(RemoteSetup::preflight($root)['ready']);ok(snapshot($root)===$before);}));
test('prepared remote profiles preserve every existing file and database byte',fn()=>fixture(function($root){$before=snapshot($root);RemoteSetup::prepare($root,node());$after=snapshot($root);foreach($before as $name=>$hash)ok(($after[$name]??'')===$hash,$name);}));
test('only reviewed origin/proxy/help settings change in derived application profile',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$source=Config::load($root.'/storage/private/lan-app.env')->all();$remote=Config::load($root.'/storage/private/remote-app.env')->all();$changed=[];foreach($remote as $k=>$v)if(($source[$k]??null)!==$v)$changed[]=$k;sort($changed);$expected=['APP_ORIGIN','WEBAUTHN_RP_ID','TRUSTED_PROXY_IPS','REMOTE_ENABLED','REMOTE_PROVIDER'];sort($expected);ok($changed===$expected);ok($remote['APP_ORIGIN']==='https://ecipoms-demo.tail12345.ts.net');ok($remote['TRUSTED_PROXY_IPS']==='172.30.91.3');}));
test('retired marker is preserved without creating or enabling a remote controller',fn()=>fixture(function($root){$before=snapshot($root);$r=RemoteSetup::prepare($root,node());ok(!$r['controls']);ok(!file_exists($root.'/storage/private/remote-control-app.env'));$after=snapshot($root);foreach($before as $name=>$hash)ok(($after[$name]??'')===$hash,$name);}));
test('historical remote manifest and control profiles remain byte-identical and valid with controls disabled',fn()=>fixture(function($root){legacyRemote($root);$before=snapshot($root);$r=RemoteSetup::validate($root);ok($r['valid']&&!$r['controls']&&$r['legacy_control_metadata']);ok($r['url']==='https://ecipoms-demo.tail12345.ts.net');ok(snapshot($root)===$before);}));
test('repeat setup of a historical remote installation does not rewrite its old profiles or manifest',fn()=>fixture(function($root){legacyRemote($root);$before=snapshot($root);$r=RemoteSetup::prepare($root,node());ok($r['already_prepared']&&!$r['writes']&&!$r['controls']);ok(snapshot($root)===$before);}));
test('historical manifest still refuses linked or altered control metadata',fn()=>fixture(function($root){legacyRemote($root);$path=$root.'/storage/private/control.enabled';rename($path,$path.'.saved');symlink($path.'.saved',$path);$before=snapshot($root);rejects(fn()=>RemoteSetup::validate($root));ok(snapshot($root)===$before);}));
test('no-controls installation does not fabricate controls',fn()=>fixture(function($root){$r=RemoteSetup::prepare($root,node());ok(!$r['controls']);ok(!file_exists($root.'/storage/private/remote-control-app.env'));},false));
test('new remote files are private0600',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());foreach(glob($root.'/storage/private/remote*') as $path)ok((fileperms($path)&0777)===0600);}));
test('repeat preparation retains credentials, profiles and recorded preparation time',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$before=snapshot($root);$r=RemoteSetup::prepare($root,node());ok($r['already_prepared'] && !$r['writes']);ok(snapshot($root)===$before);}));
test('validation is read-only and does not assert live connectivity',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$before=snapshot($root);$r=RemoteSetup::validate($root);ok($r['valid'] && !$r['public_connection_tested']);ok(snapshot($root)===$before);}));
test('later SMTP edits remain possible without copying or rotating outbox keys',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$path=$root.'/storage/private/worker.env';$worker=Config::load($path)->all();$worker['MAIL_TRANSPORT']='smtp';$worker['MAIL_USERNAME']='sender@example.test';$worker['MAIL_PASSWORD']=base64_encode(random_bytes(18));envWrite($path,$worker);$before=snapshot($root);ok(RemoteSetup::validate($root)['valid']);ok(snapshot($root)===$before);}));

foreach([
    'production source'=>['.env','APP_ENV','production'],
    'live billing source'=>['.env','BILLING_MODE','verified'],
    'another project'=>['storage/private/lan-compose.env','COMPOSE_PROJECT_NAME','other-project'],
    'previous installation project'=>['storage/private/lan-compose.env','COMPOSE_PROJECT_NAME','ec-ipoms-clean-demo'],
    'previous installation proxy'=>['storage/private/lan-app.env','TRUSTED_PROXY_IPS','172.30.87.2'],
    'changed source proxy'=>['storage/private/lan-app.env','TRUSTED_PROXY_IPS','127.0.0.1'],
    'mismatched worker epoch'=>['storage/private/worker.env','DEPLOYMENT_EPOCH','wrong-epoch'],
    'mismatched worker keypair'=>['storage/private/worker.env','OUTBOX_PRIVATE_KEY',base64_encode(random_bytes(32))],
    'mismatched LAN encryption key'=>['storage/private/lan-app.env','ENCRYPTION_KEY',base64_encode(random_bytes(32))]
] as $name=>$edit)test('refuses '.$name.' without further writes',fn()=>fixture(function($root)use($edit){[$file,$key,$value]=$edit;$cfg=Config::load($root.'/'.$file)->all();$cfg[$key]=$value;envWrite($root.'/'.$file,$cfg);$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,node()));ok(snapshot($root)===$before);}));

foreach([
    'wrong database epoch'=>"UPDATE system_state SET epoch='other'",
    'missing required migration'=>"DELETE FROM schema_migrations",
    'real owner enrollment'=>"INSERT INTO staff VALUES('realowner','person@example.test',1,1,'active')",
    'disabled teaching owner'=>"UPDATE staff SET status='disabled' WHERE is_owner=1",
    'open business day'=>"UPDATE business_days SET status='open'",
    'active day slot'=>"UPDATE business_days SET active_slot=1",
    'pending order'=>"UPDATE customer_orders SET status='pending'",
    'unreleased dining group'=>"UPDATE dining_sessions SET released_at=NULL",
    'unfinished initial serving'=>"UPDATE initial_batches SET status='queued'",
    'unfinished refill'=>"UPDATE refill_requests SET status='queued'"
] as $name=>$sql)test('read-only database guard: '.$name,fn()=>fixture(function($root,$pdo)use($sql){$pdo->exec($sql);$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,node()));ok(snapshot($root)===$before);}));
test('retired queued control state remains historical and does not block remote preparation',fn()=>fixture(function($root,$pdo){$pdo->exec('UPDATE service_control_state SET active_job_id=4');$before=snapshot($root);ok(RemoteSetup::preflight($root)['ready']);ok(snapshot($root)===$before);$r=RemoteSetup::prepare($root,node());ok(!$r['controls']);ok((int)$pdo->query('SELECT active_job_id FROM service_control_state WHERE id=1')->fetchColumn()===4);}));

foreach([
    'not signed in'=>['BackendState'=>'NeedsLogin','Self'=>[]],
    'missing node identity'=>['BackendState'=>'Running','Self'=>['DNSName'=>'ecipoms-demo.tail12345.ts.net']],
    'non-provider hostname'=>['BackendState'=>'Running','Self'=>['DNSName'=>'example.com','ID'=>'node1']],
    'URL instead of hostname'=>['BackendState'=>'Running','Self'=>['DNSName'=>'https://ecipoms-demo.tail12345.ts.net','ID'=>'node1']],
    'multiline hostname'=>['BackendState'=>'Running','Self'=>['DNSName'=>"ecipoms-demo.tail12345.ts.net\nINJECT=1",'ID'=>'node1']],
    'offline node'=>['BackendState'=>'Running','Self'=>['DNSName'=>'ecipoms-demo.tail12345.ts.net','ID'=>'node1','Online'=>false]]
] as $name=>$status)test('refuses provider status: '.$name,fn()=>fixture(function($root)use($status){$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,$status));ok(snapshot($root)===$before);}));

test('partial unmarked remote file is preserved',fn()=>fixture(function($root){Installer::privateWrite($root.'/storage/private/remote-app.env','preserve');$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,node()));ok(snapshot($root)===$before);}));
test('derived profile tampering is refused',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());file_put_contents($root.'/storage/private/remote-app.env',"EXTRA_FIELD=1\n",FILE_APPEND);$before=snapshot($root);rejects(fn()=>RemoteSetup::validate($root));ok(snapshot($root)===$before);}));
test('changed preserved source is refused',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());file_put_contents($root.'/.env',"EXTRA_FIELD=1\n",FILE_APPEND);rejects(fn()=>RemoteSetup::validate($root));}));
foreach(['.env','storage/private/worker.env','storage/private/lan-app.env'] as $relative)test('linked source refused: '.$relative,fn()=>fixture(function($root)use($relative){rename($root.'/'.$relative,$root.'/'.$relative.'.saved');symlink($root.'/'.$relative.'.saved',$root.'/'.$relative);$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,node()));ok(snapshot($root)===$before);}));
test('changed node identity does not rewrite the saved public address',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$status=node();$status['Self']['ID']='another-node';$before=snapshot($root);rejects(fn()=>RemoteSetup::prepare($root,$status));ok(snapshot($root)===$before);}));
test('changed hostname does not silently invalidate enrollment and old receipt links',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$status=node();$status['Self']['DNSName']='another.tail12345.ts.net';$before=snapshot($root);rejects(fn()=>RemoteSetup::checkNode($root,$status));ok(snapshot($root)===$before);}));

test('empty route is preparable but cannot be marked public',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());ok(RemoteSetup::checkRoute($root,[])['route']==='empty');rejects(fn()=>RemoteSetup::markActive($root,[]));ok(!file_exists($root.'/storage/private/remote.enabled'));}));
test('matching private route is recognized without claiming public access',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());ok(RemoteSetup::checkRoute($root,route(false))['public_route_configured']===false);rejects(fn()=>RemoteSetup::markActive($root,route(false)));}));
test('confirmed public route records configuration but no connectivity assertion',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());$r=RemoteSetup::markActive($root,route());ok($r['public_route_configured'] && !$r['public_connection_tested']);ok(is_file($root.'/storage/private/remote.enabled'));}));
test('still-public route cannot be marked paused',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());RemoteSetup::markActive($root,route());$before=snapshot($root);rejects(fn()=>RemoteSetup::markPaused($root,route()));ok(snapshot($root)===$before);}));
test('confirmed disabled route pauses sharing without changing database or profiles',fn()=>fixture(function($root){RemoteSetup::prepare($root,node());RemoteSetup::markActive($root,route());$before=snapshot($root);RemoteSetup::markPaused($root,[]);$after=snapshot($root);foreach($before as $name=>$hash)if($name!=='storage/private/remote.enabled')ok(($after[$name]??'')===$hash,$name);ok(!file_exists($root.'/storage/private/remote.enabled'));ok(is_file($root.'/storage/private/remote.paused'));}));
foreach([
    'different port'=>function($r){$r['TCP']['8443']=['HTTPS'=>true];return $r;},
    'raw TCP proxy'=>function($r){$r['TCP']['443']['TCPForward']='127.0.0.1:3306';return $r;},
    'wrong target'=>function($r){$r['Web']['ecipoms-demo.tail12345.ts.net:443']['Handlers']['/']['Proxy']='http://127.0.0.1:3306';return $r;},
    'extra file handler'=>function($r){$r['Web']['ecipoms-demo.tail12345.ts.net:443']['Handlers']['/files']=['Path'=>'/private'];return $r;},
    'another public website'=>function($r){$r['AllowFunnel']['another.tail12345.ts.net:443']=true;return $r;},
    'unrelated service'=>function($r){$r['Services']=['svc:other'=>['TCP'=>['443'=>['HTTPS'=>true]]]];return $r;},
    'wrong HTTPS type'=>function($r){$r['TCP']['443']['HTTPS']='true';return $r;}
] as $name=>$edit)test('unrelated route refused without status mutation: '.$name,fn()=>fixture(function($root)use($edit){RemoteSetup::prepare($root,node());$before=snapshot($root);rejects(fn()=>RemoteSetup::checkRoute($root,$edit(route())));ok(snapshot($root)===$before);}));

$report=['suite'=>'Remote configuration, provider status and data preservation','runtime'=>PHP_VERSION,'scope'=>'Actual PHP helper/services and native PDO SQLite read-only queries with disposable synthetic owner records, real sodium keys and synthetic provider JSON. No Docker, MySQL server, provider authentication, public URL, SMTP or device test.','passed'=>count(array_filter($cases,fn($x)=>$x['pass'])),'failed'=>count(array_filter($cases,fn($x)=>!$x['pass'])),'cases'=>$cases];
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
exit($report['failed']?1:0);
