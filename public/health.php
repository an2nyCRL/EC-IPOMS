<?php
declare(strict_types=1);
// Container readiness only. No credentials, customer data or operational permissions are exposed.
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);echo '{"ready":false}';exit;}
try {
    require dirname(__DIR__).'/bootstrap.php';
    $cfg=\Eclissi\Core\Config::load(getenv('ECIPOMS_CONFIG')?:dirname(__DIR__).'/.env');
    foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY'] as $key)$cfg->key($key);
    $db=new \Eclissi\Core\Database(new \Eclissi\Core\PdoDriver($cfg));
    $state=$db->one('SELECT epoch FROM system_state WHERE id=1');
    $migration=$db->one("SELECT state FROM schema_migrations WHERE id='012_table_service'");
    $ready=$state!==null&&hash_equals((string)$state['epoch'],$cfg->get('DEPLOYMENT_EPOCH'))&&($migration['state']??'')==='applied';
    http_response_code($ready?200:503);
    echo $ready?'{"ready":true}':'{"ready":false}';
} catch(Throwable) {
    http_response_code(503);echo '{"ready":false}';
}
