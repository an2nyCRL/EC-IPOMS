<?php
declare(strict_types=1);
namespace Eclissi\Deployment;

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Problem};
use Eclissi\Tools\Installer;

/** Local demonstration profiles only; no existing installation is read or changed. */
final class OwnerDemoProfile {
    public const SMTP_FIELDS=['MAIL_HOST','MAIL_PORT','MAIL_ENCRYPTION','MAIL_USERNAME','MAIL_PASSWORD','MAIL_FROM','MAIL_FROM_NAME'];
    public const COMPOSE_FIELDS=['ECIPOMS_OWNER_DEMO_PROJECT','ECIPOMS_OWNER_DEMO_PORT','ECIPOMS_OWNER_DEMO_PROFILE','ECIPOMS_OWNER_DEMO_IMAGE','ECIPOMS_OWNER_DEMO_DB_PASSWORD','ECIPOMS_OWNER_DEMO_ROOT_PASSWORD'];
    public const DSN='mysql:host=db;dbname=ec_ipoms_owner_demo;charset=utf8mb4';
    public const DB_USER='ecipoms_owner_demo';

    public static function project(string $name):string {
        Problem::require(preg_match('/^[a-z][a-z0-9-]{0,23}$/D',$name)===1&&!str_ends_with($name,'-'),'DEMO_NAME','Use a demo name of 1–24 lowercase letters, digits or hyphens, beginning with a letter and ending with a letter or digit.');
        return 'ec-ipoms-owner-demo'.($name==='default'?'':'-'.$name);
    }
    public static function port(string $value):int {
        Problem::require(preg_match('/^[1-9][0-9]{3,4}$/D',$value)===1&&(int)$value>=1024&&(int)$value<=65535,'DEMO_PORT','Use an unused localhost port between 1024 and 65535, without a leading zero.');
        return (int)$value;
    }
    private static function email(string $email):string {
        $email=strtolower(trim($email));
        $domain=strrchr($email,'@');$domain=$domain===false?'':substr($domain,1);
        Problem::require(strlen($email)<=254&&filter_var($email,FILTER_VALIDATE_EMAIL)!==false&&str_contains($domain,'.')&&!preg_match('/(?:^|\.)(?:test|invalid|example|localhost)$/D',$domain)&&!in_array($domain,['example.com','example.net','example.org'],true),'DEMO_EMAIL','Supply the real owner mailbox that will open the email link; placeholder addresses are not accepted.');
        return $email;
    }
    private static function env(array $values):string {
        foreach($values as $key=>$value)Problem::require(is_string($value)&&!preg_match('/[\r\n\x00]/',$value)&&!preg_match('/^[\'\"]|[\'\"]$/D',$value),'DEMO_CONFIG','A private configuration value has an unsupported line break or surrounding quote.');
        return implode("\n",array_map(static fn($key)=>$key.'='.$values[$key],array_keys($values)))."\n";
    }
    private static function regular(string $path):void {
        Problem::require(is_file($path)&&!is_link($path)&&is_readable($path)&&filesize($path)<=65536,'DEMO_CONFIG','Use an existing regular private configuration file.');
    }
    private static function read(string $path):Config {
        self::regular($path);
        return Config::load($path);
    }
    public static function smtp(Config $source):array {
        Problem::require($source->get('MAIL_TRANSPORT','smtp')==='smtp','DEMO_SMTP','This demonstration requires real email. Supply SMTP sender settings; a local file mail sink is not accepted.');
        $values=[];foreach(self::SMTP_FIELDS as $key)$values[$key]=$source->get($key,$key==='MAIL_FROM_NAME'?'Eclissi Cafe Owner Demo':'');
        self::env($values);
        Problem::require(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D',$values['MAIL_HOST'])===1,'DEMO_SMTP','Set one SMTP host name in the private sender file.');
        Problem::require(($values['MAIL_PORT']==='587'&&$values['MAIL_ENCRYPTION']==='starttls')||($values['MAIL_PORT']==='465'&&$values['MAIL_ENCRYPTION']==='smtps'),'DEMO_SMTP','Use SMTP port 587 with starttls or port 465 with smtps.');
        Problem::require($values['MAIL_USERNAME']!==''&&$values['MAIL_PASSWORD']!==''&&filter_var($values['MAIL_FROM'],FILTER_VALIDATE_EMAIL)!==false,'DEMO_SMTP','Set MAIL_USERNAME, MAIL_PASSWORD and a valid MAIL_FROM in the private sender file. No connection or email has been attempted.');
        if(strtolower($values['MAIL_HOST'])==='smtp.gmail.com'){
            $values['MAIL_PASSWORD']=str_replace(' ','',$values['MAIL_PASSWORD']);
            Problem::require(filter_var($values['MAIL_USERNAME'],FILTER_VALIDATE_EMAIL)!==false&&strcasecmp($values['MAIL_FROM'],$values['MAIL_USERNAME'])===0&&strlen($values['MAIL_PASSWORD'])===16,'DEMO_SMTP','For Gmail use the same complete email address for MAIL_USERNAME and MAIL_FROM, and a 16-character Google App Password.');
        }
        return ['MAIL_TRANSPORT'=>'smtp',...$values];
    }
    /** The output directory must be reserved empty by the local launcher. */
    public static function create(string $root,string $directory,string $name,string $port,string $ownerEmail,string $smtpFile):array {
        $project=self::project($name);$port=self::port($port);$email=self::email($ownerEmail);
        Problem::require(is_dir($directory)&&!is_link($directory)&&count(array_diff(scandir($directory),['.','..']))===0,'DEMO_EXISTS','Refusing to overwrite a demo profile. Use a new --name for another owner-setup demonstration.',409);
        $smtp=self::smtp(self::read($smtpFile));
        $values=Config::load($root.'/.env.example')->all();
        $outbox=sodium_crypto_box_keypair();$backup=sodium_crypto_box_keypair();
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY'] as $key)$values[$key]=base64_encode(random_bytes(32));
        $values=[...$values,'APP_ENV'=>'development','APP_ORIGIN'=>'http://localhost:'.$port,'BOOTSTRAP_OWNER_EMAIL'=>$email,'WEBAUTHN_RP_ID'=>'localhost','DB_DSN'=>self::DSN,'DB_USER'=>self::DB_USER,'DB_PASSWORD'=>bin2hex(random_bytes(32)),'DEPLOYMENT_EPOCH'=>Crypto::token(),'OUTBOX_PUBLIC_KEY'=>base64_encode(sodium_crypto_box_publickey($outbox)),'BACKUP_PUBLIC_KEY'=>base64_encode(sodium_crypto_box_publickey($backup)),'BUSINESS_NAME'=>'Eclissi Cafe — Owner Setup Demo','BUSINESS_TRADE_NAME'=>'Eclissi Cafe Owner Demo','BILLING_MODE'=>'demo','INVOICE_PREFIX'=>'DEMO','BACKUP_DIRECTORY'=>'','DEMO_OWNER_SHOWCASE'=>'0','DEMO_OWNER_LAN_SHOWCASE'=>'0','LAN_ENABLED'=>'0','REQUIRE_HTTPS'=>'0','TRUSTED_PROXY_IPS'=>'','PRODUCTION_RELEASE_ENABLED'=>'0'];
        $worker=[];foreach(['APP_ENV','APP_ORIGIN','DEPLOYMENT_EPOCH','DB_DSN','DB_USER','DB_PASSWORD','OUTBOX_PUBLIC_KEY']as $key)$worker[$key]=$values[$key];
        $worker['OUTBOX_PRIVATE_KEY']=base64_encode(sodium_crypto_box_secretkey($outbox));$worker+=$smtp;
        $compose=['ECIPOMS_OWNER_DEMO_PROJECT'=>$project,'ECIPOMS_OWNER_DEMO_PORT'=>(string)$port,'ECIPOMS_OWNER_DEMO_PROFILE'=>'./storage/owner-demo/'.$name,'ECIPOMS_OWNER_DEMO_IMAGE'=>$project.':local','ECIPOMS_OWNER_DEMO_DB_PASSWORD'=>$values['DB_PASSWORD'],'ECIPOMS_OWNER_DEMO_ROOT_PASSWORD'=>bin2hex(random_bytes(32))];
        $files=['app.env'=>self::env($values),'worker.env'=>self::env($worker),'compose.env'=>self::env($compose),'backup-owner.env'=>self::env(['BACKUP_PUBLIC_KEY'=>$values['BACKUP_PUBLIC_KEY'],'BACKUP_PRIVATE_KEY'=>base64_encode(sodium_crypto_box_secretkey($backup))])];
        $manifest=['format'=>1,'name'=>$name,'project'=>$project,'port'=>$port,'created_at'=>gmdate('c'),'app_sha256'=>hash('sha256',$files['app.env']),'compose_sha256'=>hash('sha256',$files['compose.env']),'backup_sha256'=>hash('sha256',$files['backup-owner.env']),'worker_identity_sha256'=>self::workerIdentity($worker)];
        foreach($files as $file=>$bytes)Installer::privateWrite($directory.'/'.$file,$bytes);
        Installer::privateWrite($directory.'/profile.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
        Installer::privateWrite($directory.'/project',$project."\n");
        return ['created'=>true,'project'=>$project,'url'=>$values['APP_ORIGIN'],'owner_email'=>$email,'staff_created'=>0,'transport'=>'smtp','smtp_connection_tested'=>false,'delivery_tested'=>false];
    }
    private static function workerIdentity(array $values):string {
        unset($values['MAIL_TRANSPORT']);foreach(self::SMTP_FIELDS as $key)unset($values[$key]);
        return hash('sha256',Crypto::canonical($values));
    }
    public static function verify(string $directory,string $name):array {
        $project=self::project($name);
        Problem::require(is_dir($directory)&&!is_link($directory),'DEMO_CONFIG','The private demo profile is missing.');
        foreach(['profile.json','project','app.env','worker.env','compose.env','backup-owner.env']as $file)self::regular($directory.'/'.$file);
        $m=json_decode(file_get_contents($directory.'/profile.json'),true,32,JSON_THROW_ON_ERROR);
        Problem::require(($m['format']??null)===1&&($m['name']??null)===$name&&($m['project']??null)===$project&&trim(file_get_contents($directory.'/project'))===$project,'DEMO_IDENTITY','This is not the selected owner-demo profile.');
        $port=self::port((string)($m['port']??''));
        foreach(['app.env'=>'app_sha256','compose.env'=>'compose_sha256','backup-owner.env'=>'backup_sha256']as $file=>$field)Problem::require(hash_equals((string)($m[$field]??''),(string)hash_file('sha256',$directory.'/'.$file)),'DEMO_CONFIG','Demo identity configuration changed. Preserve this profile; use a new --name instead of replacing keys or database settings.',409);
        $app=self::read($directory.'/app.env');$worker=self::read($directory.'/worker.env');$compose=self::read($directory.'/compose.env');
        Problem::require(hash_equals((string)($m['worker_identity_sha256']??''),self::workerIdentity($worker->all())),'DEMO_CONFIG','Demo worker identity changed. Only its MAIL_* sender settings may be edited.',409);
        Problem::require(array_keys($compose->all())===self::COMPOSE_FIELDS&&$compose->get('ECIPOMS_OWNER_DEMO_PROJECT')===$project&&$compose->get('ECIPOMS_OWNER_DEMO_PORT')===(string)$port&&$compose->get('ECIPOMS_OWNER_DEMO_PROFILE')==='./storage/owner-demo/'.$name&&$compose->get('ECIPOMS_OWNER_DEMO_IMAGE')===$project.':local','DEMO_IDENTITY','The selected Compose profile is not isolated to this demo.');
        foreach(['ECIPOMS_OWNER_DEMO_DB_PASSWORD','ECIPOMS_OWNER_DEMO_ROOT_PASSWORD']as $key)Problem::require(preg_match('/^[a-f0-9]{64}$/D',$compose->get($key))===1,'DEMO_CONFIG','Demo database credentials are invalid.');
        foreach([$app,$worker]as $cfg)Problem::require($cfg->get('APP_ENV')==='development'&&$cfg->get('APP_ORIGIN')==='http://localhost:'.$port&&$cfg->get('DB_DSN')===self::DSN&&$cfg->get('DB_USER')===self::DB_USER&&hash_equals($compose->get('ECIPOMS_OWNER_DEMO_DB_PASSWORD'),$cfg->get('DB_PASSWORD')),'DEMO_IDENTITY','Application and worker must use this isolated localhost demo database.');
        foreach(['DEPLOYMENT_EPOCH','OUTBOX_PUBLIC_KEY']as $key)Problem::require(hash_equals($app->get($key),$worker->get($key)),'DEMO_IDENTITY','Demo application and worker identity do not match.');
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','BACKUP_PUBLIC_KEY','OUTBOX_PUBLIC_KEY']as $key)$app->key($key);
        $worker->key('OUTBOX_PRIVATE_KEY');self::smtp($worker);self::email($app->get('BOOTSTRAP_OWNER_EMAIL'));
        return ['configuration'=>'valid','project'=>$project,'url'=>$app->get('APP_ORIGIN'),'name'=>$name,'port'=>$port,'smtp_connection_tested'=>false,'delivery_tested'=>false];
    }
    public static function assertFresh(Application $app):array {
        $state=$app->db->one('SELECT * FROM system_state WHERE id=1');
        Problem::require($state!==null&&hash_equals($app->config->get('DEPLOYMENT_EPOCH'),(string)$state['epoch'])&&!(int)$state['bootstrap_complete'],'DEMO_NOT_FRESH','The demo database is not an unclaimed installation. Preserve it and use a new --name.',409);
        $counts=[];foreach(['staff','staff_signups','account_links','email_outbox','customer_orders','inventory_transactions','purchases']as $table){$counts[$table]=(int)$app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];Problem::require($counts[$table]===0,'DEMO_NOT_FRESH','The demo already contains account or operational activity. Preserve it and use a new --name.',409);}
        Problem::require($app->onboarding->options()['owner_setup_allowed']===true,'DEMO_OWNER_SETUP','The selected owner mailbox is not ready for the normal homepage setup.');
        return ['unclaimed'=>true,'owner_setup_allowed'=>true,'counts'=>$counts,'mail_sent'=>false];
    }
}
