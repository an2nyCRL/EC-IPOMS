#!/usr/bin/env php
<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/bootstrap.php';
require __DIR__.'/Profile.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,PdoDriver,Problem};
use Eclissi\Deployment\OwnerDemoProfile;
use Eclissi\Tools\Installer;

if(PHP_SAPI!=='cli')exit(1);
try{
    $command=$argv[1]??'';$options=[];
    foreach(array_slice($argv,2)as $arg){Problem::require(str_starts_with($arg,'--')&&str_contains($arg,'='),'DEMO_ARGUMENT','Use --name=value arguments.');[$key,$value]=explode('=',substr($arg,2),2);Problem::require(!array_key_exists($key,$options),'DEMO_ARGUMENT','An option was supplied more than once.');$options[$key]=$value;}
    $allowed=$command==='create'?['directory','name','port','owner-email','smtp-from']:['directory','name'];
    Problem::require(!array_diff(array_keys($options),$allowed)&&!array_diff($allowed,array_keys($options)),'DEMO_ARGUMENT','Supply the required owner-demo options only.');
    $directory=$options['directory'];$name=$options['name'];
    if($command==='create')$result=OwnerDemoProfile::create(dirname(__DIR__,2),$directory,$name,$options['port'],$options['owner-email'],$options['smtp-from']);
    elseif(in_array($command,['verify','initialize'],true)){
        $result=OwnerDemoProfile::verify($directory,$name);
        if($command==='initialize'){
            Problem::require(!file_exists($directory.'/initialized')&&!is_link($directory.'/initialized'),'DEMO_EXISTS','This demo has already been initialized. Use its start command or choose a new --name.',409);
            $cfg=Config::load($directory.'/app.env');$app=new Application($cfg,new Database(new PdoDriver($cfg)));$result+=OwnerDemoProfile::assertFresh($app);
            Installer::privateWrite($directory.'/initialized',OwnerDemoProfile::project($name)."\n");
        }
    }else throw new Problem('DEMO_ARGUMENT','Use create, verify or initialize.');
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,json_encode(['error'=>$e instanceof Problem?$e->type:'DEMO_SETUP','message'=>$e instanceof Problem?$e->getMessage():'Owner-demo configuration failed. Preserve existing files and use a new run name; no success is asserted.'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");exit(1);}
