<?php
declare(strict_types=1);
if(!getenv('ECIPOMS_HTTP_FIXTURE')||PHP_SAPI!=='cli-server'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(403);exit;}
$root=dirname(__DIR__,2);$tmp=getenv('ECIPOMS_HTTP_FIXTURE');
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if(preg_match('#^/assets/((?:app|control)\.(?:css|js)|pos-icon\.svg)$#D',$path)){header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':(str_ends_with($path,'.svg')?'image/svg+xml':'application/javascript')));readfile($root.'/public'.$path);return;}
require $root.'/bootstrap.php';require $root.'/tests/SqliteFfiDriver.php';require $root.'/tests/Fixtures.php';
$c=new Eclissi\Core\Config(json_decode(file_get_contents($tmp.'/config.json'),true));$db=new Eclissi\Core\Database((extension_loaded('pdo_sqlite')?new EclissiTests\SqlitePdoDriver($tmp.'/app.sqlite'):new EclissiTests\SqliteFfiDriver($tmp.'/app.sqlite')));$clock=new EclissiTests\TestClock();$clock->time=(int)file_get_contents($tmp.'/time');$a=new Eclissi\Application($c,$db,$clock,new EclissiTests\TestFactors());
// All fixture traffic uses the same application boundary as the deployed service.
(new Eclissi\Http\Kernel($a))->handle();
