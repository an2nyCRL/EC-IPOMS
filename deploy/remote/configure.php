#!/usr/bin/env php
<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/bootstrap.php';
use Eclissi\Tools\RemoteSetup;

if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
try{
    $mode=$argv[1]??'';$root=dirname(__DIR__,2);
    if(in_array($mode,['prepare','check-node','check-route','mark-active','mark-paused'],true)){
        $raw=stream_get_contents(STDIN,1048577);
        if($raw===false || strlen($raw)>1048576)throw new RuntimeException('Tunnel status is missing or too large.');
        $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if($input===null && in_array($mode,['check-route','mark-paused'],true))$input=[];
        if(!is_array($input))throw new RuntimeException('Expected a JSON object from the tunnel status command.');
    }
    $result=match($mode){
        'preflight'=>RemoteSetup::preflight($root),
        'prepare'=>RemoteSetup::prepare($root,$input),
        'validate'=>RemoteSetup::validate($root),
        'check-node'=>RemoteSetup::checkNode($root,$input),
        'check-route'=>RemoteSetup::checkRoute($root,$input),
        'mark-active'=>RemoteSetup::markActive($root,$input),
        'mark-paused'=>RemoteSetup::markPaused($root,$input),
        default=>throw new RuntimeException('Choose preflight, prepare, validate, check-node, check-route, mark-active or mark-paused.')
    };
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $error){
    // Do not emit PDO exceptions: a connection error can include a private principal.
    $message=$error instanceof PDOException?'Database preflight failed. Check the existing database and private configuration; no reset was attempted.':$error->getMessage();
    fwrite(STDERR,'Remote setup stopped: '.$message."\n");exit(1);
}
