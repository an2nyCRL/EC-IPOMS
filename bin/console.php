#!/usr/bin/env php
<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,PdoDriver,Migrator,Problem,Input};
use Eclissi\Security\MailWorker;
use Eclissi\Tools\{Installer,Maintenance,LanSetup,CafeCatalogUpgrade,ClassroomInventory,ClassroomAccounts};
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
$root=dirname(__DIR__);$command=$argv[1]??'help';$opts=[];
foreach(array_slice($argv,2)as $arg){if(!str_starts_with($arg,'--'))throw new RuntimeException('Options must use --name=value.');[$k,$v]=array_pad(explode('=',substr($arg,2),2),2,'1');$opts[$k]=$v;}
$print=fn($r)=>print(json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
try {
    // Old scheduled jobs may still invoke these names after an overlay update. Do not
    // load their former provider configuration, connect to the database, or touch its queue.
    if(in_array($command,['sms-check','sms-worker','sms-status'],true)){
        $print(['feature'=>'sms','status'=>'retired','enabled'=>false,'attempted'=>0,'sent'=>0,
            'message'=>'SMS verification has been removed. Account verification and recovery use email links. No text messages were sent.']);exit;
    }
    if($command==='help'){$print(['commands'=>['keys','doctor','sql','upgrade-check [--db-config=private-migration.env] (read-only; existing installation required)','migrate [--db-config=private-migration.env]','prepare-cafe [--fresh=1 --tables=8] (supplied menu and automatic classroom inventory; --fresh adds initial tables/discounts only to an empty cafe)','configure-lan --host=cafe.example --project=existing-project [--port=8443] [--demo=1] (prepares private profiles only)','prepare-teacher-accounts --confirm-demo=1 (six public classroom logins; existing owner and demo billing required)', 'disable-teacher-accounts --confirm-demo=1 (deactivate only those classroom identities; preserve history)', 'seed-demo','seed-demo-owner (local teaching simulation only)','seed-classroom-inventory --owner-username=existing-owner --confirm-demo=1 (fictional inventory; development/demo only; repeat preserves teacher changes)','lint','mail-worker --worker=private-worker.env [--origin=https://cafe.example] [--limit=20]','mail-check --worker=private-worker.env (no SMTP connection or send)','mail-status --worker=private-worker.env (queue counts only)','expire','configure-owner --email=owner@example.com (selects first-owner mailbox only; no account or email is created)','bootstrap-manifest','bootstrap-seal --witness=private-witness.json','audit-check','audit-export --ops=private-archive.env','backup --ops=private-backup.env --output=/private/new-backup.ecb','backup-extract --owner=offline-owner.env --input=backup.ecb --directory=/private/new-directory'],'config'=>'--config=/private/app.env or ECIPOMS_CONFIG; defaults to the project .env','safety'=>'No destructive schema reset, account password override or owner recovery bypass is provided.'] );exit;}
    if($command==='keys'){$print(Installer::keys($root));exit;}
    if($command==='lint'){$bad=0;$count=0;foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS))as $f){$path=$f->getPathname();if($f->getExtension()!=='php'||str_contains($path,DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)||str_contains($path,DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR))continue;$count++;$p=proc_open([PHP_BINARY,'-l',$path],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$text=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0){$bad++;fwrite(STDERR,$text);}}$print(['php_files'=>$count,'syntax_failures'=>$bad]);exit($bad?1:0);}
    if($command==='sql'){$all=array_merge(Migrator::sql('mysql'),Migrator::tableSql(require $root.'/database/002_pos_access.php','mysql'),Migrator::tableSql(require $root.'/database/003_small_cafe.php','mysql'));foreach(Migrator::forwardMigrations() as $file)$all=array_merge($all,Migrator::tableSql(require $file,'mysql'));foreach($all as $sql)echo $sql."\n\n";foreach(Migrator::indexes()as $n=>[$t,$cols])echo "CREATE INDEX `$n` ON `$t` ($cols);\n";exit;}
    if($command==='backup-extract'){$print(Maintenance::extract($opts['input']??'',Config::load($opts['owner']??''),$opts['directory']??''));exit;}
    if(in_array($command,['mail-worker','mail-check','mail-status'],true)){
        Problem::require(isset($opts['worker'])&&is_file($opts['worker']),'WORKER_CONFIG','Provide an existing private --worker configuration file.');
        $worker=Config::load($opts['worker']);
        // This is an explicit host/Compose setting, never an HTTP Host header.
        $mailOrigin=$opts['origin']??(getenv('ECIPOMS_MAIL_ORIGIN')?:'');
        if($mailOrigin!=='')$worker=new Config([...$worker->all(),'APP_ORIGIN'=>$mailOrigin]);
        Problem::require(in_array($worker->get('APP_ENV'),['development','production'],true),'WORKER_CONFIG','Set APP_ENV explicitly in the worker configuration.');
        Problem::require($worker->get('DEPLOYMENT_EPOCH')!=='','WORKER_CONFIG','Copy the current public deployment epoch into the worker configuration.');
        $db=new Database(new PdoDriver($worker));
        $mail=new MailWorker($db,$worker,$worker,new \Eclissi\Core\Clock());
        $result=match($command){'mail-check'=>$mail->check(),'mail-status'=>$mail->status(),default=>$mail->run(Input::integer($opts['limit']??20,1,200))};
        $print($result);exit(($result['retry']??0)+($result['failed']??0)>0?2:0);
    }
    $path=$opts['config']??getenv('ECIPOMS_CONFIG')?:$root.'/.env';
    if(in_array($command,['migrate','upgrade-check'],true)){
        Problem::require(is_file($path),'UPGRADE_CONFIG','Provide the existing private application configuration. Do not generate replacement keys for an installed database.',409);
        if(isset($opts['db-config']))Problem::require(is_file($opts['db-config']),'UPGRADE_CONFIG','The separate migration database configuration does not exist.',409);
    }
    $cfg=Config::load($path);if($command==='configure-lan'){$print(LanSetup::prepare($cfg,$root,$opts));exit;}$dbc=$cfg;if(isset($opts['db-config']))$dbc=Config::load($opts['db-config']);
    $app=null;$connectionError=null;
    try{
        $db=new Database(new PdoDriver($dbc));
        if($command==='upgrade-check'){$result=Migrator::preflight($db,$cfg);Problem::require($result['installation']==='existing','UPGRADE_TARGET','upgrade-check requires an existing installed EC-IPOMS database. Verify the selected target before any migration.',409);$print($result);exit;}
        if($command==='migrate'){Migrator::migrate($db,$cfg);$print(['migration'=>'001_initial through 014_sms_verification (historical v0.7.5 schema retained for safe upgrades)','status'=>'applied; no destructive reset performed']);exit;}
        $app=new Application($cfg,$db);
    }catch(Throwable $e){$connectionError=$e;if(in_array($command,['migrate','upgrade-check'],true))throw $e;}
    if($command==='doctor'){$r=Installer::doctor($cfg,$app);$print($r);exit($r['passed']===$r['total']?0:1);}
    if(!$app)throw new Problem('DATABASE_SETUP','Database unavailable. Check driver, schema and private DB configuration. Run doctor.',503);
    $result=match($command){
        'prepare-cafe'=>['operational_defaults'=>($opts['fresh']??'0')==='1'?Installer::cafeDefaults($app,Input::integer($opts['tables']??8,1,100)):['status'=>'preserved'],'catalog'=>CafeCatalogUpgrade::run($app),'customer_summary'=>$app->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND security_ready_at IS NOT NULL")?$app->billingSettings->initializeCustomerSummary():['applied'=>false,'owner_setup_pending'=>true,'profile'=>$app->billing->profile()],'classroom_inventory'=>ClassroomInventory::prepare($app)],
        'configure-owner'=>Installer::configureOwner($app,$path,$opts['email']??''),
        'seed-demo'=>Installer::demo($app,$root),
        'seed-demo-owner'=>Installer::demoOwner($app,$root),
        'seed-classroom-inventory'=>ClassroomInventory::run($app,['owner-username'=>$opts['owner-username']??'','confirm-demo'=>$opts['confirm-demo']??'']),
        'prepare-teacher-accounts'=>ClassroomAccounts::prepare($app,array_diff_key($opts,['config'=>true])),
        'disable-teacher-accounts'=>ClassroomAccounts::disable($app,array_diff_key($opts,['config'=>true])),
        'expire'=>Maintenance::expire($app),
        'audit-check'=>$app->db->snapshot(fn()=>$app->audit->verify()),
        'audit-export'=>Maintenance::checkpoint($app,Config::load($opts['ops']??'')),
        'backup'=>Maintenance::backup($app,Config::load($opts['ops']??''),$opts['output']??''),
        'bootstrap-manifest'=>$app->owners->manifest(),
        'bootstrap-seal'=>$app->owners->seal(json_decode(file_get_contents($opts['witness']??''),true,32,JSON_THROW_ON_ERROR)),
        'bootstrap-invite'=>throw new Problem('FLOW_REPLACED','Use configure-owner --email=the-business-owner-mailbox on an unclaimed installation, then complete Set up Business Owner on the sign-in page. Existing owners use Forgot password.',410),
        default=>throw new Problem('COMMAND','Unknown command. Run help.')
    };$print($result);
}catch(Throwable $e){$print(['error'=>$e instanceof Problem?$e->type:'SETUP_ERROR','message'=>$e instanceof Problem?$e->getMessage():'Local operation failed. Check the command arguments, filesystem permissions and configuration. No success is asserted.']);exit(1);}
