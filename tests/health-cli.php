<?php
declare(strict_types=1);
/** Execute the actual readiness script in child PHP processes; no HTTP socket is opened. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use EclissiTests\Fixture;

$cases=[];$temporary=sys_get_temp_dir().'/ec-ipoms-health-cli-'.bin2hex(random_bytes(10));
if(!mkdir($temporary,0700))throw new RuntimeException('Cannot create the isolated readiness fixture.');
function hcAssert(bool $value,string $message='Readiness assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function hcTest(string $name,callable $test):void {global $cases;try{$test();$cases[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$cases[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function hcConfig(string $path,array $values):void {$bytes='';foreach($values as $key=>$value)$bytes.=$key.'='.$value."\n";file_put_contents($path,$bytes);chmod($path,0600);}
function hcSnapshot(Fixture $f):array {$result=[];foreach($f->app->db->rows("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")as $table)$result[$table['name']]=$f->app->db->rows('SELECT * FROM `'.$table['name'].'` ORDER BY rowid');return $result;}
function hcInvoke(Fixture $f,string $runner,string $config,string $method='GET'):array {
    $before=hcSnapshot($f);$php=getenv('ECIPOMS_TEST_PHP')?:PHP_BINARY;
    $process=proc_open([$php,$runner,$method,dirname(__DIR__).'/public/health.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),[...getenv(),'ECIPOMS_CONFIG'=>$config]);
    hcAssert(is_resource($process),'Could not start the native readiness child process.');
    $output=stream_get_contents($pipes[1]);$diagnostics=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    hcAssert($exit===0&&$diagnostics==='','The native readiness process produced diagnostics.');
    hcAssert(hcSnapshot($f)===$before,'A readiness call changed the isolated database.');
    $result=json_decode($output,true,16,JSON_THROW_ON_ERROR);
    hcAssert(array_keys($result)===['status','body'],'Unexpected readiness harness output.');return $result;
}
function hcExpect(array $actual,int $status,bool $ready):void {hcAssert($actual===['status'=>$status,'body'=>$ready?'{"ready":true}':'{"ready":false}'],'Expected only the exact readiness JSON body and status.');}

try{
    $runner=$temporary.'/run-health.php';
    file_put_contents($runner,<<<'PHP'
<?php
declare(strict_types=1);
$_SERVER['REQUEST_METHOD']=$argv[1]??'GET';
ob_start();
register_shutdown_function(static function():void {
    $body=ob_get_clean();
    echo json_encode(['status'=>http_response_code(),'body'=>$body],JSON_THROW_ON_ERROR);
});
require $argv[2];
PHP
    );chmod($runner,0600);
    $f=new Fixture($temporary.'/synthetic.sqlite');$db=$f->app->db;
    $original=[...$f->app->config->all(),'DB_DSN'=>'sqlite:'.$temporary.'/synthetic.sqlite','DB_USER'=>'','DB_PASSWORD'=>'','REQUIRE_HTTPS'=>'1'];
    $config=$temporary.'/health.env';hcConfig($config,$original);
    hcTest('Applied009 with matched configuration returns readiness without database writes',function()use($f,$runner,$config){hcExpect(hcInvoke($f,$runner,$config),200,true);});
    hcTest('Closed sales admissions remain ready for authenticated tablet startup',function()use($f,$db,$runner,$config){$db->insert('service_control_state',['id'=>1,'phase'=>'stopped','accepting_operations'=>0,'updated_at'=>$f->clock->now()]);hcExpect(hcInvoke($f,$runner,$config),200,true);});
    hcTest('An installation marked only through008 cannot report v0.6.2 readiness',function()use($f,$db,$runner,$config){$marker=$db->one("SELECT * FROM schema_migrations WHERE id='009_manual_inventory'");$db->run("DELETE FROM schema_migrations WHERE id='009_manual_inventory'");try{hcExpect(hcInvoke($f,$runner,$config),503,false);}finally{$db->insert('schema_migrations',$marker);}});
    hcTest('Started but unapplied009 cannot report readiness',function()use($f,$db,$runner,$config){$db->run("UPDATE schema_migrations SET state='started' WHERE id='009_manual_inventory'");try{hcExpect(hcInvoke($f,$runner,$config),503,false);}finally{$db->run("UPDATE schema_migrations SET state='applied' WHERE id='009_manual_inventory'");}});
    hcTest('A mismatched deployment epoch returns only readiness false',function()use($f,$runner,$config,$original){hcConfig($config,[...$original,'DEPLOYMENT_EPOCH'=>'wrong-readiness-test-epoch']);try{hcExpect(hcInvoke($f,$runner,$config),503,false);}finally{hcConfig($config,$original);}});
    hcTest('Invalid private key returns no configuration or credential details',function()use($f,$runner,$config,$original){hcConfig($config,[...$original,'ENCRYPTION_KEY'=>'invalid-test-key']);try{hcExpect(hcInvoke($f,$runner,$config),503,false);}finally{hcConfig($config,$original);}});
    hcTest('Missing private configuration fails closed',function()use($f,$runner,$temporary){hcExpect(hcInvoke($f,$runner,$temporary.'/missing.env'),503,false);});
    hcTest('Non-GET method returns405 without readiness or database writes',function()use($f,$runner,$config){hcExpect(hcInvoke($f,$runner,$config,'POST'),405,false);});
    hcTest('Restored matched009 configuration recovers readiness without any operational mutation',function()use($f,$runner,$config){hcExpect(hcInvoke($f,$runner,$config),200,true);});
}finally{
    unset($f,$db);
    foreach(glob($temporary.'/*')?:[]as $file)unlink($file);
    rmdir($temporary);
}
$failed=count(array_filter($cases,static fn($case)=>!$case['pass']));
$report=['suite'=>'v0.6.2 readiness endpoint through native CLI subprocesses','php'=>PHP_VERSION,'passed'=>count($cases)-$failed,'failed'=>$failed,'scope'=>'Actual public/health.php included by isolated native PHP child processes with PDO SQLite and disposable configuration. Captures status and exact JSON body and verifies no database mutations. No HTTP socket, actual HTTP headers, Docker healthcheck scheduler, Windows host, physical device or external service is tested.','cases'=>$cases];
file_put_contents($argv[1]??__DIR__.'/health-cli-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo $report['passed'].'/'.count($cases)." passed\n";exit($failed?1:0);
