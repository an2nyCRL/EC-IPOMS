<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\Config;
use Eclissi\Security\TerminalAccess;
use Eclissi\Tools\OperationalState;
use EclissiTests\{Fixture,TestFactors};

$results=[];$f=new Fixture();$root=dirname(__DIR__);
function retiredCheck(string $name,callable $run):void {
    global $results;
    try{$run();$results[]=['name'=>$name,'pass'=>true];}
    catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];}
}
function retiredRequire(bool $condition,string $message='Assertion failed'):void {if(!$condition)throw new RuntimeException($message);}

retiredCheck('Applied migration 007 files remain byte-identical for existing databases',function()use($root){
    foreach(['007_service_control.php'=>'3d10bf69c59fe1a71d376d2c96d7d5f89b0e39294f91ec898c3f2ab2f3be7275','007_service_control.mysql.sql'=>'5c355b68634c8c4a6d1764a97c576c288d9d9c884cd82198a4113c159e5c2c0f'] as $name=>$hash)retiredRequire(hash_file('sha256',$root.'/database/'.$name)===$hash,$name.' checksum changed');
});
retiredCheck('Retired lifecycle classes cannot load an executable controller',function(){
    foreach(['Eclissi\\Modules\\ServiceControl','Eclissi\\Tools\\ControlSetup','Eclissi\\Tools\\DockerAppControl','Eclissi\\Tools\\ServiceControlWorker','Eclissi\\Tools\\ServiceControlLock'] as $name)retiredRequire(!class_exists($name),$name.' is still executable');
    retiredRequire(!interface_exists('Eclissi\\Tools\\AppContainerControl'));
});
retiredCheck('Legacy enabled configuration cannot construct a controller or alter retained history',function()use($f){
    $db=$f->app->db;$db->insert('service_control_state',['id'=>1,'phase'=>'stopped','accepting_operations'=>0,'observed_state'=>'stopped','project_name'=>'preserved-project','updated_at'=>$f->clock->now()]);
    $db->insert('service_control_events',['kind'=>'historical','code'=>'STOPPED','message'=>'Synthetic retained historical event','source'=>'runner','created_at'=>$f->clock->now()]);
    $before=[$db->rows('SELECT * FROM service_control_state'),$db->rows('SELECT * FROM service_control_events')];
    $config=new Config([...$f->app->config->all(),'SERVICE_CONTROL_ENABLED'=>'1','SERVICE_CONTROL_PROJECT'=>'preserved-project']);
    $app=new Application($config,$db,$f->clock,new TestFactors());
    retiredRequire(!property_exists($app,'serviceControl'));
    retiredRequire([$db->rows('SELECT * FROM service_control_state'),$db->rows('SELECT * FROM service_control_events')]===$before);
});
retiredCheck('Neutral completion checks ignore retired stopped state and still detect the open business day',function()use($f){
    retiredRequire(OperationalState::blockers($f->app->db)===[]);
    $f->app->reports->open($f->actor('lead'),['opening_float'=>'0']);
    retiredRequire(array_column(OperationalState::blockers($f->app->db),'code')===['OPEN_DAY']);
    retiredRequire((int)$f->app->db->record('service_control_state',1)['accepting_operations']===0,'Retained old state was rewritten');
});
retiredCheck('PIN route allowlist no longer exposes service status or command endpoints',function(){
    retiredRequire(!in_array('GET /api/control/status',TerminalAccess::ROUTES,true));
    retiredRequire(!in_array('POST /api/control/command',TerminalAccess::ROUTES,true));
    retiredRequire(in_array('POST /api/orders',TerminalAccess::ROUTES,true),'Normal employee POS route was removed');
});
retiredCheck('Compatibility runner exits before loading credentials, database or Docker',function()use($root){
    $pipes=[];$process=proc_open([PHP_BINARY,'-n',$root.'/bin/control-runner.php','--worker=/missing/private/profile','--loop=1'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
    retiredRequire(is_resource($process));fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    retiredRequire(proc_close($process)===1&&$stdout===''&&str_contains($stderr,'POS Controls were removed.'));
});
retiredCheck('Old control assets are inert and legacy proxy files route only to the normal application',function()use($root){
    foreach(['public/assets/control.js','public/assets/control.css'] as $name){$source=(string)file_get_contents($root.'/'.$name);retiredRequire(str_starts_with($source,'/* POS Controls retired')&&!str_contains($source,'fetch('));}
    foreach(['deploy/controls/Caddyfile','deploy/remote/Caddyfile.controls'] as $name){$source=(string)file_get_contents($root.'/'.$name);retiredRequire(str_contains($source,'reverse_proxy app:8080')&&!str_contains($source,'reverse_proxy control-web')&&!str_contains($source,'/api/control/'));}
});
retiredCheck('Fresh installation cannot issue new controller setup or grant commands',function()use($root){
    foreach(['setup-fresh.sh','setup-fresh.ps1'] as $name){$source=(string)file_get_contents($root.'/'.$name);foreach(['configure-controls','enable-controls','control-install.mysql.sql'] as $retired)retiredRequire(!str_contains($source,$retired),$name.' still invokes '.$retired);}
    retiredRequire(!str_contains((string)file_get_contents($root.'/deploy/controls/privileges.template.sql'),'GRANT '));
});
$report=['suite'=>'v0.6.2 POS Controls retirement','passed'=>count(array_filter($results,static fn($x)=>$x['pass'])),'failed'=>count(array_filter($results,static fn($x)=>!$x['pass'])),
    'environment'=>['php'=>PHP_VERSION,'database'=>'native PDO SQLite','data'=>'isolated synthetic historical state'],
    'scope'=>'Actual PHP construction, migration checksums, retained state, operational blockers and retired CLI execution; source assertions for inert compatibility assets and setup. Real Docker lifecycle and devices are not exercised.',
    'cases'=>$results];
file_put_contents(__DIR__.'/control-retirement-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
exit($report['failed']?1:0);
