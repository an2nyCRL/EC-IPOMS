<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Core\{Config, Database, PdoDriver, Problem};
use Eclissi\Security\DemoOwner;

/** Host-console configuration for the preserved fresh installation and its existing database. */
final class RemoteSetup {
    public const PROJECT = 'ec-ipoms-fresh-063';
    public const PROXY = '172.30.91.3';
    public const TARGET = 'http://127.0.0.1:9080';
    private const PRIVATE = 'storage/private/';
    private const MARKER = 'storage/private/remote.prepared.json';

    private static function require(bool $ok, string $message):void {
        Problem::require($ok, 'REMOTE_SETUP', $message, 409);
    }
    private static function regular(string $path):void {
        self::require(is_file($path) && !is_link($path) && is_readable($path), 'A required private file is missing, unreadable or linked. Preserve this installation and review its configuration.');
    }
    private static function bytes(string $root, string $relative):string {
        self::regular($root.'/'.$relative);
        $data=file_get_contents($root.'/'.$relative);
        self::require($data!==false, 'A private file could not be read.');
        return $data;
    }
    private static function object(string $bytes):array {
        $data=json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        self::require(is_array($data), 'Expected a JSON object from the local tunnel command.');
        return $data;
    }
    private static function base(string $root,bool $legacyControls=false):array {
        self::require(PHP_SAPI==='cli', 'Run remote setup on the host console.');
        foreach(['storage','storage/private'] as $dir)self::require(is_dir($root.'/'.$dir) && !is_link($root.'/'.$dir), 'Private storage must be the existing regular directory.');
        foreach(['fresh-install.started','fresh-install.complete'] as $marker)self::require(trim(self::bytes($root,self::PRIVATE.$marker))===self::PROJECT, 'Complete the separate fresh teaching installation first. Never reseed an existing installation.');
        $files=['.env', self::PRIVATE.'lan-app.env', self::PRIVATE.'lan-compose.env'];
        foreach($files as $file)self::regular($root.'/'.$file);
        self::regular($root.'/'.self::PRIVATE.'worker.env');
        $original=Config::load($root.'/.env');
        $app=Config::load($root.'/'.self::PRIVATE.'lan-app.env');
        $compose=Config::load($root.'/'.self::PRIVATE.'lan-compose.env');
        $worker=Config::load($root.'/'.self::PRIVATE.'worker.env');
        self::require($compose->get('COMPOSE_PROJECT_NAME')===self::PROJECT && $app->get('TRUSTED_PROXY_IPS')==='172.30.91.2', 'This helper supports the preserved fresh project only.');
        foreach([$original,$app] as $cfg)self::require($cfg->get('APP_ENV')==='development' && $cfg->get('BILLING_MODE')==='demo', 'Automatic remote preparation is limited to the marked development installation.');
        $legacyDemo=$original->get('DEMO_OWNER_SHOWCASE')==='1';
        if($legacyDemo){
            foreach(['demo-access.json','demo-owner-access.json'] as $name)self::regular($root.'/'.self::PRIVATE.$name);
            self::require(DemoOwner::enabled($app), 'The existing teaching LAN profile is incomplete.');
        }else{
            self::require($app->get('DEMO_OWNER_SHOWCASE')!=='1' && filter_var($app->get('BOOTSTRAP_OWNER_EMAIL'),FILTER_VALIDATE_EMAIL)!==false && hash_equals($original->get('BOOTSTRAP_OWNER_EMAIL'),$app->get('BOOTSTRAP_OWNER_EMAIL')), 'Select the same explicit first-owner mailbox in the preserved fresh profiles before preparing a shared address.');
        }
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY','BACKUP_PUBLIC_KEY'] as $key){
            $original->key($key);$app->key($key);
            self::require(hash_equals($original->get($key),$app->get($key)), 'The original and LAN profiles do not have matching installation keys.');
        }
        foreach(['DB_DSN','DB_USER','DB_PASSWORD','DEPLOYMENT_EPOCH'] as $key){
            self::require($original->get($key)!=='' && hash_equals($original->get($key),$app->get($key)) && hash_equals($app->get($key),$worker->get($key)), 'The database, worker and deployment profiles do not match.');
        }
        self::require(hash_equals($app->get('OUTBOX_PUBLIC_KEY'),$worker->get('OUTBOX_PUBLIC_KEY')), 'The email worker belongs to another installation.');
        $private=$worker->key('OUTBOX_PRIVATE_KEY');
        self::require(hash_equals($app->key('OUTBOX_PUBLIC_KEY'),sodium_crypto_box_publickey_from_secretkey($private)), 'The email outbox keypair does not match.');
        // Read retired control profiles only when verifying an old, already-saved
        // manifest. New remote setups never prepare a controller or its profile.
        $controls=$legacyControls;
        $control=null;
        if($controls){
            foreach(['control.enabled','control-app.env','control-worker.env'] as $name){self::regular($root.'/'.self::PRIVATE.$name);$files[]=self::PRIVATE.$name;}
            $marker=self::object(self::bytes($root,self::PRIVATE.'control.enabled'));
            $control=Config::load($root.'/'.self::PRIVATE.'control-app.env');
            $runner=Config::load($root.'/'.self::PRIVATE.'control-worker.env');
            $expected=$app->all();$expected['SERVICE_CONTROL_ENABLED']='1';$expected['SERVICE_CONTROL_PROJECT']=self::PROJECT;
            self::require($control->all()===$expected, 'The enabled control profile differs from the preserved LAN profile.');
            self::require(($marker['project']??'')===self::PROJECT && ($marker['epoch_hash']??'')===hash('sha256',$app->get('DEPLOYMENT_EPOCH')) && ($marker['profile_sha256']??'')===hash_file('sha256',$root.'/'.self::PRIVATE.'control-app.env'), 'The original control enable marker does not match.');
            self::require($runner->get('DEPLOYMENT_EPOCH')===$app->get('DEPLOYMENT_EPOCH') && $runner->get('DB_DSN')===$app->get('DB_DSN') && $runner->get('SERVICE_CONTROL_PROJECT')===self::PROJECT && $runner->get('SERVICE_CONTROL_ENABLED')==='1', 'The restricted control worker belongs to another project.');
        }
        $hashes=[];foreach($files as $name)$hashes[$name]=hash_file('sha256',$root.'/'.$name);
        return ['app'=>$app,'control'=>$control,'controls'=>$controls,'legacy_demo'=>$legacyDemo,'source_hashes'=>$hashes];
    }
    public static function preflight(string $root, ?Database $db=null):array {
        $base=self::base($root);$cfg=$base['app'];
        $db??=new Database(new PdoDriver($cfg));
        $state=$db->one('SELECT epoch FROM system_state WHERE id=1');
        self::require($state!==null && hash_equals($cfg->get('DEPLOYMENT_EPOCH'),(string)$state['epoch']), 'The database epoch does not match the preserved configuration.');
        $migration=$db->one("SELECT state FROM schema_migrations WHERE id='007_service_control'");
        self::require(($migration['state']??'')==='applied', 'The required existing schema is not ready. Use the reviewed upgrade procedure first.');
        $owners=$db->rows('SELECT username,email_key,role_id,is_owner,status FROM staff WHERE is_owner=1');
        if($base['legacy_demo'])self::require(count($owners)===1 && DemoOwner::synthetic($owners[0]) && $owners[0]['status']==='active', 'The legacy showcase ownership record changed. Preserve it and review the installation locally.');
        else{
            $sealed=(int)$db->record('system_state',1)['bootstrap_complete'];
            $verified=(int)$db->one("SELECT COUNT(*) AS n FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL")['n'];
            self::require($owners===[]?$sealed===0:($sealed===1&&$verified>0), 'Complete or restore the selected Business Owner account before changing the shared address.');
        }
        $blockers=OperationalState::blockers($db);
        self::require($blockers===[], 'Close the business day and finish orders, dining groups and kitchen work before changing the shared address.');
        return ['ready'=>true,'database'=>'matched','project'=>self::PROJECT,'controls'=>$base['controls'],'writes'=>false];
    }
    private static function node(array $status):array {
        self::require(($status['BackendState']??'')==='Running' && is_array($status['Self']??null), 'Sign in to the dedicated host tunnel first, then rerun setup.');
        $host=strtolower(rtrim((string)($status['Self']['DNSName']??''),'.'));
        self::require(strlen($host)<=253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.){2,}ts\.net$/D',$host)===1, 'The tunnel did not provide a valid device and tailnet .ts.net hostname.');
        self::require(($status['Self']['Online']??true)!==false, 'The host tunnel is offline.');
        $id=(string)($status['Self']['ID']??'');
        self::require($id!=='' && strlen($id)<=256 && !preg_match('/[\x00-\x20\x7f]/',$id), 'The tunnel did not provide its persistent node identity.');
        return ['host'=>$host,'node_id'=>$id];
    }
    private static function derived(Config $source, string $host):array {
        $values=$source->all();
        foreach(['APP_ORIGIN'=>'https://'.$host,'TRUSTED_PROXY_IPS'=>self::PROXY,'REMOTE_ENABLED'=>'1','REMOTE_PROVIDER'=>'tailscale-funnel','REQUIRE_HTTPS'=>'1','LAN_ENABLED'=>'1'] as $k=>$v)$values[$k]=$v;
        if($source->get('DEMO_OWNER_SHOWCASE')==='1')$values['WEBAUTHN_RP_ID']=$host;
        return $values;
    }
    private static function env(array $values):string {
        foreach($values as $key=>$value)self::require(preg_match('/^[A-Z][A-Z0-9_]*$/D',(string)$key)===1 && !str_contains((string)$value,"\n") && !str_contains((string)$value,"\r"), 'Unsafe configuration field.');
        return implode("\n",array_map(fn($key)=>$key.'='.$values[$key],array_keys($values)))."\n";
    }
    public static function prepare(string $root, array $status, ?Database $db=null):array {
        $node=self::node($status);
        if(file_exists($root.'/'.self::MARKER) || is_link($root.'/'.self::MARKER)){
            $saved=self::validate($root);self::checkNode($root,$status);
            return $saved+['already_prepared'=>true,'writes'=>false];
        }
        self::preflight($root,$db);$base=self::base($root);
        $contents=[self::PRIVATE.'remote-app.env'=>self::env(self::derived($base['app'],$node['host'])),
            self::PRIVATE.'remote-compose.env'=>self::env(['COMPOSE_PROJECT_NAME'=>self::PROJECT,'ECIPOMS_REMOTE_HOST'=>$node['host']])];
        foreach(['remote-app.env','remote-control-app.env','remote-compose.env','remote.enabled','remote.paused','remote.prepared.json'] as $name)self::require(!file_exists($root.'/'.self::PRIVATE.$name) && !is_link($root.'/'.self::PRIVATE.$name), 'Partial remote setup files already exist. Preserve them; automatic overwrite is refused.');
        $hashes=[];foreach($contents as $name=>$bytes)$hashes[$name]=hash('sha256',$bytes);
        $manifest=['format'=>1,'project'=>self::PROJECT,'host'=>$node['host'],'node_id'=>$node['node_id'],'controls'=>$base['controls'],
            'epoch_hash'=>hash('sha256',$base['app']->get('DEPLOYMENT_EPOCH')),'source_hashes'=>$base['source_hashes'],'derived_hashes'=>$hashes,'prepared_at'=>gmdate('c')];
        $contents[self::MARKER]=json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
        $written=[];
        try{foreach($contents as $name=>$bytes){Installer::privateWrite($root.'/'.$name,$bytes);$written[]=$root.'/'.$name;}}
        catch(\Throwable $e){foreach($written as $path)if(is_file($path)&&!is_link($path))unlink($path);throw $e;}
        return self::validate($root)+['prepared'=>true,'writes'=>true,'public_connection_tested'=>false];
    }
    private static function manifest(string $root):array {
        return self::object(self::bytes($root,self::MARKER));
    }
    public static function validate(string $root):array {
        $manifest=self::manifest($root);
        self::require(is_bool($manifest['controls']??null), 'The saved remote profile format is incomplete. Preserve it for review.');
        $base=self::base($root,$manifest['controls']);
        self::require(($manifest['format']??null)===1 && ($manifest['project']??'')===self::PROJECT && ($manifest['controls']??null)===$base['controls'] && ($manifest['source_hashes']??[])===$base['source_hashes'] && ($manifest['epoch_hash']??'')===hash('sha256',$base['app']->get('DEPLOYMENT_EPOCH')), 'The remote profile no longer matches its preserved source configuration. Do not reset or reseed.');
        $node=self::node(['BackendState'=>'Running','Self'=>['DNSName'=>$manifest['host']??'','ID'=>$manifest['node_id']??'']]);
        $expected=[self::PRIVATE.'remote-app.env'=>self::env(self::derived($base['app'],$node['host'])),self::PRIVATE.'remote-compose.env'=>self::env(['COMPOSE_PROJECT_NAME'=>self::PROJECT,'ECIPOMS_REMOTE_HOST'=>$node['host']])];
        if($base['controls'])$expected[self::PRIVATE.'remote-control-app.env']=self::env(self::derived($base['control'],$node['host']));
        self::require(count($manifest['derived_hashes']??[])===count($expected), 'The prepared remote profile set is incomplete.');
        foreach($expected as $name=>$bytes)self::require(($manifest['derived_hashes'][$name]??'')===hash('sha256',$bytes) && hash_equals($bytes,self::bytes($root,$name)), 'A derived remote profile changed or does not preserve the original settings.');
        return ['valid'=>true,'url'=>'https://'.$node['host'],'host'=>$node['host'],'project'=>self::PROJECT,'controls'=>false,'legacy_control_metadata'=>$base['controls'],'public_connection_tested'=>false];
    }
    public static function checkNode(string $root, array $status):array {
        $saved=self::validate($root);$node=self::node($status);$manifest=self::manifest($root);
        self::require($node['host']===$manifest['host'] && hash_equals($manifest['node_id'],$node['node_id']), 'The tunnel hostname or node identity changed. Preserve the database and review the endpoint before continuing.');
        return ['node'=>'matched','url'=>$saved['url']];
    }
    public static function checkRoute(string $root, array $config, bool $requireActive=false, bool $requirePaused=false):array {
        $saved=self::validate($root);$name=$saved['host'].':443';
        foreach($config as $key=>$value)self::require(in_array($key,['TCP','Web','AllowFunnel'],true) || $value===[] || $value===null || ($key==='ETag' && is_string($value)), 'The tunnel contains unrelated configuration. It was not reset.');
        $tcp=$config['TCP']??[];$web=$config['Web']??[];$allow=$config['AllowFunnel']??[];
        self::require(is_array($tcp)&&is_array($web)&&is_array($allow), 'Unexpected tunnel status structure.');
        if($tcp===[] && $web===[] && $allow===[]){
            self::require(!$requireActive, 'The public route is not configured. Complete the provider permission step.');
            return ['route'=>'empty','url'=>$saved['url'],'public_route_configured'=>false];
        }
        self::require(count($tcp)===1 && isset($tcp[443]) && is_array($tcp[443]) && ($tcp[443]['HTTPS']??false)===true && count(array_filter($tcp[443],fn($v,$k)=>$k!=='HTTPS' && $v!==false && $v!==null && $v!=='',ARRAY_FILTER_USE_BOTH))===0, 'The tunnel has an unrelated TCP listener. No route was changed.');
        self::require(count($web)===1 && isset($web[$name]) && is_array($web[$name]) && array_keys($web[$name])===['Handlers'], 'The tunnel has an unrelated website. No route was changed.');
        $handlers=$web[$name]['Handlers'];
        self::require(is_array($handlers) && array_keys($handlers)===['/'] && is_array($handlers['/']) && ($handlers['/']['Proxy']??'')===self::TARGET && count(array_filter($handlers['/'],fn($v,$k)=>$k!=='Proxy' && $v!==false && $v!==null && $v!=='',ARRAY_FILTER_USE_BOTH))===0, 'The tunnel has an unrelated target or path. No route was changed.');
        self::require($allow===[] || (count($allow)===1 && array_key_exists($name,$allow) && is_bool($allow[$name])), 'The tunnel contains unrelated public access.');
        $active=($allow[$name]??false)===true;
        self::require(!$requireActive || $active, 'The public route is not enabled. Complete the provider permission step.');
        self::require(!$requirePaused || !$active, 'The public route is still enabled; stopped status was not recorded.');
        return ['route'=>'owned','url'=>$saved['url'],'public_route_configured'=>$active];
    }
    private static function stateWrite(string $root, string $name, array $values):void {
        $path=$root.'/'.self::PRIVATE.$name;
        if(file_exists($path)||is_link($path))self::regular($path);
        $temp=$path.'.new-'.bin2hex(random_bytes(8));
        Installer::privateWrite($temp,json_encode($values,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
        if(!rename($temp,$path)){unlink($temp);throw new \RuntimeException('Could not record local remote-access status.');}
    }
    public static function markActive(string $root, array $status):array {
        $result=self::checkRoute($root,$status,true);
        self::stateWrite($root,'remote.enabled',$result+['recorded_at'=>gmdate('c'),'public_connection_tested'=>false]);
        $paused=$root.'/'.self::PRIVATE.'remote.paused';
        if(file_exists($paused)||is_link($paused)){self::regular($paused);unlink($paused);}
        return $result+['public_connection_tested'=>false];
    }
    public static function markPaused(string $root, array $status):array {
        $result=self::checkRoute($root,$status,false,true);
        self::stateWrite($root,'remote.paused',$result+['recorded_at'=>gmdate('c')]);
        $enabled=$root.'/'.self::PRIVATE.'remote.enabled';
        if(file_exists($enabled)||is_link($enabled)){self::regular($enabled);unlink($enabled);}
        return $result;
    }
}
