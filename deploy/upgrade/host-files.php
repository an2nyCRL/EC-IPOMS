#!/usr/bin/env php
<?php
declare(strict_types=1);
/** Local upgrade support. It never creates replacement application keys or alters profiles. */
require dirname(__DIR__,2).'/bootstrap.php';
use Eclissi\Core\{Config,Database,PdoDriver,Problem};
use Eclissi\Tools\OperationalState;
use Eclissi\Tools\RemoteSetup;

if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
const UPGRADE_PROJECT='ec-ipoms-fresh-063';
const UPGRADE_PRIVATE='storage/private';
$upgradeRoot=dirname(__DIR__,2);

function upgradeRequire(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function upgradeRegular(string $path):void {upgradeRequire(is_file($path)&&!is_link($path)&&is_readable($path),'A required installation file is missing, unreadable or linked. Preserve the original folder.');}
function upgradeDirectory(string $path):void {upgradeRequire(is_dir($path)&&!is_link($path),'An upgrade directory is missing or linked. Preserve the original folder.');}
function upgradeRelease(string $root):string {
    upgradeRegular($root.'/VERSION');$release=trim((string)file_get_contents($root.'/VERSION'));
    upgradeRequire(preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D',$release)===1,'The source VERSION file is invalid. Re-extract the complete release.');
    return $release;
}
function upgradeRun(string $run):void {upgradeRequire(preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-z0-9]{1,32}$/D',$run)===1,'Invalid upgrade backup identifier.');}
function upgradeWrite(string $path,string $bytes):void {
    upgradeRequire(!file_exists($path)&&!is_link($path),'An upgrade output already exists; no file was replaced.');
    $handle=fopen($path,'x');upgradeRequire(is_resource($handle),'Could not create a private upgrade output.');
    try{upgradeRequire(fwrite($handle,$bytes)===strlen($bytes),'A private upgrade output could not be fully written.');}
    finally{fclose($handle);}
    chmod($path,0600);
}
function upgradeProfiles(string $root,string $profile,bool $controls):array {
    upgradeRequire(in_array($profile,['lan','remote'],true),'Choose the saved LAN or remote installation profile.');
    foreach(['storage',UPGRADE_PRIVATE]as $dir)upgradeDirectory($root.'/'.$dir);
    foreach(['fresh-install.started','fresh-install.complete']as $name){$path=$root.'/'.UPGRADE_PRIVATE.'/'.$name;upgradeRegular($path);upgradeRequire(trim((string)file_get_contents($path))===UPGRADE_PROJECT,'This updater supports the existing completed ec-ipoms-fresh-063 installation only.');}
    $remote=file_exists($root.'/'.UPGRADE_PRIVATE.'/remote.prepared.json')||is_link($root.'/'.UPGRADE_PRIVATE.'/remote.prepared.json');
    $enabled=file_exists($root.'/'.UPGRADE_PRIVATE.'/control.enabled')||is_link($root.'/'.UPGRADE_PRIVATE.'/control.enabled');
    upgradeRequire(($profile==='remote')===$remote&&$controls===$enabled,'The selected upgrade profile does not match the saved installation.');
    foreach(['.env',UPGRADE_PRIVATE.'/lan-app.env',UPGRADE_PRIVATE.'/lan-compose.env',UPGRADE_PRIVATE.'/worker.env']as $file)upgradeRegular($root.'/'.$file);
    $original=Config::load($root.'/.env');$lan=Config::load($root.'/'.UPGRADE_PRIVATE.'/lan-app.env');
    $compose=Config::load($root.'/'.UPGRADE_PRIVATE.'/lan-compose.env');$worker=Config::load($root.'/'.UPGRADE_PRIVATE.'/worker.env');
    upgradeRequire($compose->get('COMPOSE_PROJECT_NAME')===UPGRADE_PROJECT&&$lan->get('TRUSTED_PROXY_IPS')==='172.30.91.2','The saved database project or LAN proxy differs from this updater.');
    $host=$compose->get('ECIPOMS_LAN_HOST');$port=$compose->get('ECIPOMS_HTTPS_PORT');
    upgradeRequire(preg_match('/^[a-z0-9.-]{1,253}$/D',$host)===1&&ctype_digit($port)&&(int)$port>=1024&&(int)$port<=65535,'The saved LAN address or port is invalid.');
    upgradeRequire($lan->get('APP_ORIGIN')==='https://'.$host.':'.$port,'The saved LAN address and application origin disagree.');
    $config=$root.'/'.UPGRADE_PRIVATE.'/lan-app.env';
    if($controls){
        foreach(['control.enabled','control-app.env','control-worker.env']as $file)upgradeRegular($root.'/'.UPGRADE_PRIVATE.'/'.$file);
        $enabledMarker=json_decode((string)file_get_contents($root.'/'.UPGRADE_PRIVATE.'/control.enabled'),true,32,JSON_THROW_ON_ERROR);
        $controlConfig=$root.'/'.UPGRADE_PRIVATE.'/control-app.env';$control=Config::load($controlConfig);$expected=$lan->all();$expected['SERVICE_CONTROL_ENABLED']='1';$expected['SERVICE_CONTROL_PROJECT']=UPGRADE_PROJECT;
        upgradeRequire($control->all()===$expected&&($enabledMarker['project']??'')===UPGRADE_PROJECT&&($enabledMarker['epoch_hash']??'')===hash('sha256',$lan->get('DEPLOYMENT_EPOCH'))&&($enabledMarker['profile_sha256']??'')===hash_file('sha256',$controlConfig),'The existing control profile or enable marker does not match. Do not regenerate controller credentials.');
        $runner=Config::load($root.'/'.UPGRADE_PRIVATE.'/control-worker.env');
        upgradeRequire($runner->get('DB_DSN')===$lan->get('DB_DSN')&&$runner->get('DEPLOYMENT_EPOCH')===$lan->get('DEPLOYMENT_EPOCH')&&$runner->get('SERVICE_CONTROL_PROJECT')===UPGRADE_PROJECT,'The saved controller belongs to another installation.');
    }
    if($remote){RemoteSetup::validate($root);$config=$root.'/'.UPGRADE_PRIVATE.'/remote-app.env';}
    upgradeRegular($config);$active=Config::load($config);
    // A dump from the bundled db service must be of the same database used by the app.
    upgradeRequire($active->get('DB_DSN')==='mysql:host=db;dbname=ec_ipoms;charset=utf8mb4','This automatic updater requires the bundled db service and ec_ipoms database. Use a reviewed upgrade for a customized database connection.');
    foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY','BACKUP_PUBLIC_KEY']as $key){
        $active->key($key);upgradeRequire(hash_equals($original->get($key),$active->get($key))&&hash_equals($lan->get($key),$active->get($key)),'Preserved application keys differ between the saved profiles. No key was changed.');
    }
    foreach(['DB_DSN','DB_USER','DB_PASSWORD','DEPLOYMENT_EPOCH']as $key)upgradeRequire($active->get($key)!==''&&$original->get($key)===$active->get($key)&&$lan->get($key)===$active->get($key)&&$worker->get($key)===$active->get($key),'The database, application and mail-worker profiles do not match. Preserve their existing credentials.');
    upgradeRequire(hash_equals($active->key('OUTBOX_PUBLIC_KEY'),$worker->key('OUTBOX_PUBLIC_KEY'))&&hash_equals($active->key('OUTBOX_PUBLIC_KEY'),sodium_crypto_box_publickey_from_secretkey($worker->key('OUTBOX_PRIVATE_KEY'))),'The saved mail worker keypair does not match the application.');
    return ['profile'=>$profile,'controls'=>$controls,'config'=>$config,'url'=>$active->get('APP_ORIGIN')];
}
/** Gather only regular private files. Never recursively copy earlier backup folders. */
function upgradePrivateFiles(string $root):array {
    $files=['.env'];
    $walk=function(string $relative)use($root,&$files,&$walk):void {
        foreach(scandir($root.'/'.$relative) as $name){
            if($name==='.'||$name==='..')continue;
            if($relative===UPGRADE_PRIVATE&&in_array($name,['upgrade-backups','backups','upgrade.lock'],true))continue;
            $next=$relative.'/'.$name;$full=$root.'/'.$next;
            upgradeRequire(!is_link($full),'A linked private file cannot be included in an upgrade backup.');
            if(is_dir($full))$walk($next);
            else{upgradeRegular($full);$files[]=$next;}
        }
    };
    $walk(UPGRADE_PRIVATE);sort($files);return $files;
}
function upgradeManifest(string $root,string $run):array {
    upgradeRun($run);$directory=$root.'/'.UPGRADE_PRIVATE.'/upgrade-backups/'.$run;upgradeDirectory($root.'/'.UPGRADE_PRIVATE.'/upgrade-backups');upgradeDirectory($directory);
    upgradeRegular($directory.'/manifest.json');$manifest=json_decode((string)file_get_contents($directory.'/manifest.json'),true,64,JSON_THROW_ON_ERROR);
    upgradeRequire(($manifest['format']??null)===1&&($manifest['project']??'')===UPGRADE_PROJECT&&($manifest['run']??'')===$run&&is_array($manifest['files']??null),'The private backup manifest does not match this upgrade.');
    upgradeRequire(($manifest['target_release']??'')===upgradeRelease($root),'The source release changed after the private backup was created. Preserve that backup and rerun the complete upgrade against one release.');
    return [$directory,$manifest];
}

try{
    umask(0077);$mode=$argv[1]??'';
    if($mode==='check-database'){
        $path=$argv[2]??'';upgradeRequire($path==='/run/ecipoms/app.env','Use the mounted, preserved application profile.');upgradeRegular($path);
        $db=new Database(new PdoDriver(Config::load($path)));upgradeRequire($db->driver->dialect()==='mysql','This updater requires the existing MySQL database.');
        $db->snapshot(function()use($db){
            upgradeRequire(($db->one('SELECT DATABASE() AS name')['name']??'')==='ec_ipoms','The connection does not select the bundled application database.');
            $migration=$db->one("SELECT state FROM schema_migrations WHERE id='007_service_control'");upgradeRequire(($migration['state']??'')==='applied','Use the earlier reviewed migration procedure before upgrading an installation older than v0.5.2.');
            $blockers=OperationalState::blockers($db);
            if($blockers!==[]){
                $messages=[];
                foreach($blockers as $blocker)$messages[]=$blocker['code'].'='.$blocker['count'].': '.$blocker['message'];
                if(in_array('PENDING_ORDERS',array_column($blockers,'code'),true)){
                    $pending=$db->rows("SELECT o.id,d.business_date FROM customer_orders o JOIN business_days d ON d.id=o.business_day_id WHERE o.status='pending' ORDER BY o.id LIMIT 20");
                    $messages[]='Pending orders (up to 20): '.implode(', ',array_map(static fn(array $order):string=>'#'.$order['id'].' ('.$order['business_date'].')',$pending));
                }
                throw new RuntimeException('Unfinished operations prevent the upgrade. '.implode(' | ',$messages).'. No migration has started.');
            }
            // Legacy control jobs are retained as history. The updater retires their runner before backup.
        });
        echo "Existing database selected; orders, groups, kitchen work and business day are closed. Read-only check passed.\n";
    }elseif($mode==='check-files'){
        upgradeRelease($upgradeRoot);upgradeProfiles($upgradeRoot,$argv[2]??'',($argv[3]??'')==='1');echo "Saved application, mail and historical control profiles match; no private files changed.\n";
    }elseif($mode==='snapshot'){
        $run=$argv[2]??'';upgradeRun($run);$profile=upgradeProfiles($upgradeRoot,$argv[3]??'',($argv[4]??'')==='1');
        $parent=$upgradeRoot.'/'.UPGRADE_PRIVATE.'/upgrade-backups';
        if(!file_exists($parent)&&!is_link($parent))upgradeRequire(mkdir($parent,0700),'Cannot create the private backup directory.');
        upgradeDirectory($parent);$directory=$parent.'/'.$run;
        upgradeRequire(!file_exists($directory)&&!is_link($directory)&&mkdir($directory,0700),'The new backup directory cannot be created without replacing existing files.');
        $hashes=[];foreach(upgradePrivateFiles($upgradeRoot)as $file){
            $destination=$directory.'/configuration/'.$file;$parentDirectory=dirname($destination);
            if(!is_dir($parentDirectory))upgradeRequire(mkdir($parentDirectory,0700,true),'Could not prepare a private configuration backup directory.');
            upgradeRequire(copy($upgradeRoot.'/'.$file,$destination),'Could not copy a private configuration file.');chmod($destination,0600);
            $hashes[$file]=hash_file('sha256',$destination);upgradeRequire(hash_equals($hashes[$file],hash_file('sha256',$upgradeRoot.'/'.$file)),'A private configuration changed while it was being copied. Retry after ending other configuration edits.');
        }
        upgradeWrite($directory.'/manifest.json',json_encode(['format'=>1,'project'=>UPGRADE_PROJECT,'run'=>$run,'target_release'=>upgradeRelease($upgradeRoot),'profile'=>$profile['profile'],'controls'=>$profile['controls'],'created_at'=>gmdate('c'),'files'=>$hashes,'database_dump_verified'=>false],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
        upgradeWrite($directory.'/PRIVATE_BACKUP.txt',"Contains database contents, saved passwords, encryption keys and Gmail configuration. Keep private; do not send with the source ZIP. This local snapshot is not an off-device backup or a completed restore drill.\n");
        echo "Preserved private configuration snapshot created.\n";
    }elseif($mode==='verify-backup'){
        [$directory,$manifest]=upgradeManifest($upgradeRoot,$argv[2]??'');
        upgradeRequire(upgradePrivateFiles($upgradeRoot)===array_keys($manifest['files']),'The private file set changed after the snapshot. No migration may start.');
        foreach($manifest['files']as $file=>$hash){
            upgradeRequire(is_string($file)&&!str_contains($file,'..')&&($file==='.env'||str_starts_with($file,UPGRADE_PRIVATE.'/')),'Invalid private configuration manifest path.');
            upgradeRegular($upgradeRoot.'/'.$file);upgradeRegular($directory.'/configuration/'.$file);
            upgradeRequire(hash_equals($hash,hash_file('sha256',$upgradeRoot.'/'.$file))&&hash_equals($hash,hash_file('sha256',$directory.'/configuration/'.$file)),'A private profile changed after the snapshot. The migration was not started.');
        }
        upgradeRegular($directory.'/database.sql');upgradeRegular($directory.'/database.sha256');
        $expected=trim((string)file_get_contents($directory.'/database.sha256'));$actual=hash_file('sha256',$directory.'/database.sql');
        upgradeRequire(filesize($directory.'/database.sql')>0&&preg_match('/^[a-f0-9]{64}$/D',$expected)===1&&hash_equals($expected,$actual),'The database dump is empty, truncated or did not copy intact. No migration may start.');
        $handle=fopen($directory.'/database.sql','rb');fseek($handle,max(0,filesize($directory.'/database.sql')-2048));$tail=stream_get_contents($handle);fclose($handle);
        upgradeRequire(str_contains($tail,'-- Dump completed on '),'The dump completion footer is missing. No migration may start.');
        upgradeWrite($directory.'/BACKUP_VERIFIED.json',json_encode(['verified_at'=>gmdate('c'),'sql_bytes'=>filesize($directory.'/database.sql'),'sha256'=>$actual,'configuration_files'=>count($manifest['files']),'restore_drill_performed'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
        echo "Nonempty database dump copied intact; saved configurations match. Restore drill remains a target-host check.\n";
    }elseif($mode==='complete'){
        [$directory,$manifest]=upgradeManifest($upgradeRoot,$argv[2]??'');upgradeRegular($directory.'/BACKUP_VERIFIED.json');
        upgradeWrite($directory.'/UPGRADE_COMPLETED.json',json_encode(['completed_at'=>gmdate('c'),'release'=>$manifest['target_release'],'profile'=>$manifest['profile'],'legacy_controls_retained'=>$manifest['controls'],'pos_controls_enabled'=>false,'private_profiles_replaced'=>false,'database_reset'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");echo "Upgrade completion recorded beside the private backup.\n";
    }else throw new RuntimeException('Unknown upgrade helper operation.');
}catch(Throwable $error){
    // Never print configuration values, PDO connection exceptions or secret-bearing file contents.
    $message=$error instanceof PDOException?'Database upgrade check failed. Preserve the original profiles and inspect the selected database locally.':($error instanceof RuntimeException||$error instanceof Problem?$error->getMessage():'The private upgrade helper failed. Preserve the installation and backup.');
    fwrite(STDERR,'Upgrade stopped: '.$message."\n");exit(1);
}
