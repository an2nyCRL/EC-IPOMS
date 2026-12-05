<?php
declare(strict_types=1);
namespace Eclissi\Tools;
use Eclissi\Core\{Config,Problem};

/** Prepare a separate HTTPS runtime profile. Never rotate keys or change the database. */
final class LanSetup {
    public static function prepare(Config $cfg,string $root,array $options):array {
        Problem::require(PHP_SAPI==='cli','CLI_ONLY','Prepare network access on the server console.',403);
        $host=strtolower(trim((string)($options['host']??'')));
        $demo=($options['demo']??'0')==='1';
        $port=filter_var($options['port']??8443,FILTER_VALIDATE_INT);
        $ip=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false;
        $dns=preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D',$host)===1;
        Problem::require(($ip||$dns)&&!in_array($host,['localhost','127.0.0.1','0.0.0.0'],true),'LAN_HOST','Use the server private LAN IPv4 address or a stable DNS hostname. Do not include https://, paths or ports.');
        Problem::require($port!==false&&$port>=1024&&$port<=65535,'LAN_PORT','Choose a port from 1024 to 65535.');
        if($ip){
            $n=ip2long($host);
            $private=(($n&0xff000000)===0x0a000000)||(($n&0xfff00000)===0xac100000)||(($n&0xffff0000)===0xc0a80000);
            Problem::require($private,'LAN_HOST','Use a private LAN IPv4 address or a stable DNS hostname.');
        }
        Problem::require(in_array($cfg->get('APP_ENV'),['development','production'],true),'LAN_CONFIG','Use the existing installed development or production application configuration.');
        Problem::require(!$demo||$cfg->get('APP_ENV')==='development','LAN_DEMO','Demonstration mode is forbidden in production.');
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY'] as $key)$cfg->key($key);
        Problem::require($cfg->get('DEPLOYMENT_EPOCH')!==''&&$cfg->get('DB_DSN')!=='','LAN_CONFIG','Preserve the installed deployment epoch and database settings.');
        $project=(string)($options['project']??'ec-ipoms-development');
        Problem::require(preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/D',$project)===1,'LAN_PROJECT','Use the existing Docker Compose project name.');
        $origin='https://'.$host.':'.$port;
        $values=$cfg->all();
        $values['APP_ORIGIN']=$origin;
        // Historical hardware credentials remain bound to their original RP ID.
        // The optional synthetic showcase has no real hardware credentials to move.
        if($demo&&$cfg->get('DEMO_OWNER_SHOWCASE')==='1')$values['WEBAUTHN_RP_ID']=$host;
        $values['REQUIRE_HTTPS']='1';
        $values['TRUSTED_PROXY_IPS']='172.30.85.2';
        $values['LAN_ENABLED']='1';
        // No synthetic account is created by this helper.
        $values['DEMO_OWNER_LAN_SHOWCASE']=$demo&&$cfg->get('DEMO_OWNER_SHOWCASE')==='1'?'1':'0';
        if($demo)Problem::require($cfg->get('BILLING_MODE','demo')==='demo','LAN_DEMO','A demonstration LAN profile cannot use verified/live billing.');
        $path=$root.'/storage/private/lan-app.env';
        $compose=$root.'/storage/private/lan-compose.env';
        $replace=($options['replace']??'0')==='1';
        foreach([$path,$compose] as $target)Problem::require(!file_exists($target)||$replace,'FILE_EXISTS','A LAN profile already exists. Review it or use --replace=1 to keep a private backup and replace only the LAN profiles.',409);
        $composeValues=['COMPOSE_PROJECT_NAME'=>$project,'ECIPOMS_LAN_HOST'=>$host,'ECIPOMS_HTTPS_PORT'=>(string)$port];
        foreach([[$path,$values],[$compose,$composeValues]] as [$target,$data])self::write($target,$data,$replace);
        return ['prepared'=>true,'url'=>$origin,'application_profile'=>'storage/private/lan-app.env','compose_profile'=>'storage/private/lan-compose.env','preserved'=>['original .env','database','deployment epoch','encryption and audit keys','worker SMTP configuration'],'started'=>false,'demo_lan'=>$demo,'next_steps'=>['Use the same Docker project and verified database volume; run the read-only upgrade check and migration before switching servers.','Start with docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml up -d --build.','Export the Caddy root certificate and install it as a trusted CA on each authorized phone/tablet. Never distribute its private key.','If using a hostname, configure local DNS to the server LAN address. Open the exact HTTPS URL on the same authorized Wi-Fi.','Re-enroll terminal browsers on the new origin. Existing WebAuthn keys bound to another RP ID cannot be transferred.','The helper prepares files only; it does not configure router DNS/firewalls, install mobile certificates, register tax invoices or test physical devices.']];
    }
    private static function write(string $path,array $values,bool $replace):void {
        foreach($values as $key=>$value)Problem::require(preg_match('/^[A-Z][A-Z0-9_]*$/D',(string)$key)===1&&!str_contains((string)$value,"\n")&&!str_contains((string)$value,"\r"),'LAN_CONFIG','Configuration contains an unsafe multiline value.');
        $text=implode("\n",array_map(fn($k)=>$k.'='.$values[$k],array_keys($values)))."\n";
        if(!file_exists($path)){Installer::privateWrite($path,$text);return;}
        Problem::require($replace,'FILE_EXISTS','Configuration already exists.',409);
        $backup=$path.'.before-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        Installer::privateWrite($backup,(string)file_get_contents($path));
        $temp=$path.'.new-'.bin2hex(random_bytes(4));
        Installer::privateWrite($temp,$text);
        if(!rename($temp,$path)){@unlink($temp);throw new \RuntimeException('Could not replace the LAN profile.');}
    }
}
