<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
try { Eclissi\Http\Kernel::build()->handle(); }
catch(Throwable $e) {
    http_response_code(503);header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
    if(str_starts_with($_SERVER['REQUEST_URI']??'','/api/')){
        header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>['code'=>'SETUP_REQUIRED','message'=>'The application is not configured. Run the private setup commands and php bin/console.php doctor on the server.']]);
    }else require dirname(__DIR__).'/views/shell.php';
    error_log('EC-IPOMS setup error: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
}
