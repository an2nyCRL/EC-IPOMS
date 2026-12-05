<?php
declare(strict_types=1);
namespace Eclissi\Tools;
use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Decimal,Problem,Input};
use Eclissi\Security\{LibraryFactors,DemoOwner};
/** Privileged installation tasks are CLI-only and have no HTTP routes. */
final class Installer {
    public static function privateWrite(string $path,string $text):void {
        Problem::require(PHP_SAPI==='cli','CLI_ONLY','Run this on the local installation console.',403);
        Problem::require(!file_exists($path)&&!is_link($path),'FILE_EXISTS','Refusing to overwrite an existing private file: '.$path,409);
        $dir=dirname($path);
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new \RuntimeException('Private directory cannot be created.');
        $old=umask(0077);
        $created=false;
        try{
            $f=@fopen($path,'x');
            if(!$f)throw new \RuntimeException('Cannot create private file.');
            $created=true;
            try{
                $offset=0;$length=strlen($text);
                while($offset<$length){
                    $written=@fwrite($f,substr($text,$offset));
                    if($written===false||$written===0)throw new \RuntimeException('Cannot finish writing private file.');
                    $offset+=$written;
                }
                if(!@fflush($f)||!@chmod($path,0600))throw new \RuntimeException('Cannot secure private file.');
            }
            finally{
                fclose($f);
            }
        }
        catch(\Throwable $e){
            if($created)@unlink($path);
            throw $e;
        }
        finally{
            umask($old);
        }
    }
    public static function keys(string $root):array {
        Problem::require(!is_file($root.'/.env'),'FILE_EXISTS','An .env already exists. Do not rotate keys over existing encrypted data.',409);
        foreach(['storage/private/worker.env','storage/private/backup-owner.env']as $file)Problem::require(!file_exists($root.'/'.$file),'FILE_EXISTS','Private setup file already exists; preserve it before a reviewed reinstall.',409);
        $box=sodium_crypto_box_keypair();
        $backup=sodium_crypto_box_keypair();
        $cfg=Config::load($root.'/.env.example')->all();
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY'] as $key)$cfg[$key]=base64_encode(random_bytes(32));
        $cfg['OUTBOX_PUBLIC_KEY']=base64_encode(sodium_crypto_box_publickey($box));
        $cfg['DEPLOYMENT_EPOCH']=Crypto::token();
        $cfg['BACKUP_PUBLIC_KEY']=base64_encode(sodium_crypto_box_publickey($backup));
        if(getenv('ECIPOMS_DOCKER')==='1'){
            $cfg['APP_ORIGIN']='http://localhost:8088';
            $cfg['DB_DSN']='mysql:host=db;dbname=ec_ipoms;charset=utf8mb4';
            $cfg['DB_USER']='ec_ipoms_dev';
            $cfg['DB_PASSWORD']='local_development_only';
        }
        $worker=Config::load($root.'/config/worker.example.env')->all();
        $worker['DB_DSN']=$cfg['DB_DSN'];
        $worker['DB_USER']=$cfg['DB_USER'];
        $worker['DB_PASSWORD']=$cfg['DB_PASSWORD'];
        $worker['APP_ENV']=$cfg['APP_ENV'];
        $worker['APP_ORIGIN']=$cfg['APP_ORIGIN'];
        $worker['DEPLOYMENT_EPOCH']=$cfg['DEPLOYMENT_EPOCH'];
        $worker['OUTBOX_PUBLIC_KEY']=$cfg['OUTBOX_PUBLIC_KEY'];
        $worker['OUTBOX_PRIVATE_KEY']=base64_encode(sodium_crypto_box_secretkey($box));
        $worker['MAIL_TRANSPORT']='file';
        $worker['MAIL_SINK_DIR']=$root.'/storage/mail';
        self::privateWrite($root.'/.env',self::env($cfg));
        self::privateWrite($root.'/storage/private/worker.env',self::env($worker));
        self::privateWrite($root.'/storage/private/backup-owner.env',self::env(['BACKUP_PUBLIC_KEY'=>$cfg['BACKUP_PUBLIC_KEY'],'BACKUP_PRIVATE_KEY'=>base64_encode(sodium_crypto_box_secretkey($backup))]));
        return ['message'=>'Unique development installation keys created. Move worker and backup private keys to separate business-controlled custody before any production deployment.','app'=>'.env','worker'=>'storage/private/worker.env','backup_owner'=>'storage/private/backup-owner.env'];
    }
    private static function env(array $v):string {
        return implode("\n",array_map(fn($k)=>$k.'='.$v[$k],array_keys($v)))."\n";
    }
    /** Select the first owner's mailbox locally; this never creates or changes an account. */
    public static function configureOwner(Application $app,string $path,string $email):array {
        Problem::require(PHP_SAPI==='cli','CLI_ONLY','Run this on the local installation console.',403);
        $email=strtolower(Input::email(trim($email)));
        Problem::require(is_file($path)&&!is_link($path)&&is_readable($path)&&is_writable($path)&&!is_link(dirname($path)),'OWNER_CONFIG','Use an existing regular private application configuration file.',409);
        return $app->db->transaction(function()use($app,$path,$email){
            $state=$app->db->lock('SELECT * FROM system_state WHERE id=1');
            Problem::require($state!==null&&hash_equals((string)$state['epoch'],$app->config->get('DEPLOYMENT_EPOCH')),'OWNER_CONFIG','The selected application configuration does not match this installed database.',409);
            Problem::require(!(int)$state['bootstrap_complete']&&!$app->db->one('SELECT id FROM staff WHERE is_owner=1'),'BOOTSTRAP_CLOSED','An owner already exists or first-owner setup is sealed. Use the account email link for password recovery.',409);
            $current=Config::load($path);
            foreach(['DEPLOYMENT_EPOCH','DB_DSN','TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY']as $key)Problem::require(hash_equals($app->config->get($key),$current->get($key)),'OWNER_CONFIG','The application configuration changed during setup. Preserve it and retry with the current file.',409);
            $old=$current->get('BOOTSTRAP_OWNER_EMAIL');
            Problem::require($old===''||strcasecmp($old,$email)===0,'OWNER_CONFIG','A different first-owner mailbox is already configured. Review the private configuration locally before changing it.',409);
            if($old==='')self::replaceSetting($path,'BOOTSTRAP_OWNER_EMAIL',$email);
            return ['configured'=>true,'account_created'=>false,'owner_email'=>$email,'message'=>'The selected mailbox may now use Set up Business Owner on the sign-in page. Its five-minute email link must be confirmed before a password and owner account are created. Restart the application if it was already running.'];
        });
    }
    /** Preserve every unrelated configuration byte and publish an atomic, private replacement. */
    private static function replaceSetting(string $path,string $key,string $value):void {
        $handle=@fopen($path,'r+b');
        if(!$handle)throw new \RuntimeException('Cannot open the private configuration.');
        $temp=$path.'.owner-'.bin2hex(random_bytes(8));
        try{
            if(!flock($handle,LOCK_EX))throw new \RuntimeException('Cannot lock the private configuration.');
            $bytes=stream_get_contents($handle);
            if($bytes===false)throw new \RuntimeException('Cannot read the private configuration.');
            $lines=preg_split('/(?<=\n)/',$bytes);$matches=0;
            foreach($lines as &$line){
                if(preg_match('/^\s*'.preg_quote($key,'/').'=/',$line)){
                    $matches++;$ending=str_ends_with($line,"\r\n")?"\r\n":(str_ends_with($line,"\n")?"\n":'');
                    $line=$key.'='.$value.$ending;
                }
            }
            unset($line);
            Problem::require($matches<=1,'OWNER_CONFIG','The first-owner setting is duplicated. Review the existing configuration locally.',409);
            $text=implode('',$lines);
            if($matches===0)$text.=($text!==''&&!str_ends_with($text,"\n")?"\n":'').$key.'='.$value."\n";
            self::privateWrite($temp,$text);
            Problem::require(!is_link($path)&&hash_equals(hash('sha256',$bytes),(string)hash_file('sha256',$path)),'OWNER_CONFIG','Configuration changed while preparing the first-owner setting. No replacement was made.',409);
            if(!rename($temp,$path))throw new \RuntimeException('Cannot publish the private configuration.');
        }finally{if(is_file($temp)&&!is_link($temp))@unlink($temp);flock($handle,LOCK_UN);fclose($handle);}
    }
    public static function doctor(Config $cfg,?Application $app=null):array {
        $root=dirname(__DIR__,2);
        $checks=[];
        $add=function(string $name,bool $ok,string $detail='')use(&$checks){
            $checks[]=['check'=>$name,'pass'=>$ok,'detail'=>$detail];
        }
        ;
        $add('PHP 8.4 or newer',PHP_VERSION_ID>=80400,PHP_VERSION);
        foreach(['pdo_mysql','openssl','sodium','intl','mbstring','iconv','simplexml','dom']as $ext)$add('PHP extension '.$ext,extension_loaded($ext));
        $add('Argon2id',defined('PASSWORD_ARGON2ID'));
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY']as $k){
            try{
                $cfg->key($k);
                $add($k,true);
            }
            catch(\Throwable){
                $add($k,false,'Run keys on a fresh installation; never overwrite existing data keys.');
            }
        }
        $add('Configured origin',(bool)filter_var($cfg->get('APP_ORIGIN'),FILTER_VALIDATE_URL));
        $add('Composer dependencies installed',is_file($root.'/vendor/autoload.php'),'Run composer install on an internet-connected development machine.');
        $add('Resolved dependency lockfile',is_file($root.'/composer.lock'),'Review and commit the lockfile created by Composer; do not fabricate it.');
        foreach(['PHPMailer\\PHPMailer\\PHPMailer','OTPHP\\TOTP','Webauthn\\Denormalizer\\WebauthnSerializerFactory','Endroid\\QrCode\\QrCode','Dompdf\\Dompdf']as $class)$add('Dependency '.$class,class_exists($class));
        $add('Database connection',$app!==null,'The configured application DB principal must not be a production root/migration user.');
        if($app){
            try{
                $st=$app->db->one('SELECT * FROM system_state WHERE id=1');
                $add('Schema and deployment epoch',$st!==null&&hash_equals($st['epoch'],$cfg->get('DEPLOYMENT_EPOCH')));
                $m=$app->db->one("SELECT state FROM schema_migrations WHERE id='002_pos_access'");
                $add('POS access migration 002',($m['state']??'')==='applied','Preserve the installed migration checksum.');
                $m=$app->db->one("SELECT state FROM schema_migrations WHERE id='003_small_cafe'");
                $add('Small cafe migration 003',($m['state']??'')==='applied','Back up the existing installation, then apply the additive migrations before starting v0.6.4.');
                foreach(['004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory','010_staff_access','011_inventory_operations','012_table_service','013_owner_access'] as $id){$m=$app->db->one('SELECT state FROM schema_migrations WHERE id=?',[$id]);$add('Migration '.$id,($m['state']??'')==='applied','Run upgrade-check and the additive migration using the matched preserved keys.');}
                $owners=(int)$app->db->one('SELECT COUNT(*) AS n FROM staff WHERE is_owner=1')['n'];
                $add('Owner account or configured first-owner mailbox',$owners>0||(!(int)$st['bootstrap_complete']&&filter_var($cfg->get('BOOTSTRAP_OWNER_EMAIL'),FILTER_VALIDATE_EMAIL)!==false),'For a new database, run configure-owner with the Business Owner email before opening registration. Existing owner accounts are preserved.');
            }
            catch(\Throwable){
                $add('Schema and deployment epoch',false,'Run the initial migration with the separate migration principal.');
            }
        }
        if($cfg->production()) {
            $add('HTTPS origin',str_starts_with($cfg->get('APP_ORIGIN'),'https://'));
            $add('Reviewed release authorized',$cfg->get('PRODUCTION_RELEASE_ENABLED')==='1','Set only after recorded independent release review and the acceptance gates.');
            $profile=$app?->billing->profile();
            $add('Owner-reviewed billing profile',($profile['mode']??'')==='verified','A saved complete profile is not BIR registration; real business/tax details and authority must be checked externally.');
            $list=$cfg->get('PASSWORD_BLOCKLIST',$root.'/config/password-blocklist.txt');
            $add('Reviewed password blocklist',is_file($list)&&count(file($list,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[])>=10000,'Deployment policy: a maintained local list, not the small included development sample.');
            $add('Private worker key separated',!is_file($root.'/storage/private/worker.env'),'Move to a worker-only protected location.');
            $add('Backup private key removed from runtime',!is_file($root.'/storage/private/backup-owner.env'),'Keep independent, offline copies with the owners.');
            if($app){
                $n=(int)$app->db->one("SELECT COUNT(*) AS n FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND password_hash<>''")['n'];
                $add('Active verified Business Owner',$n>=1,'The owner signs in with a password and uses a verified email link for recovery.');
                $st=$app->db->one('SELECT * FROM system_state WHERE id=1');
                $add('Bootstrap sealed',(bool)$st['bootstrap_complete']);
                $add('Independent audit checkpoint configured',$cfg->get('AUDIT_CHECKPOINT_DIRECTORY')!=='');
                $d=(int)$app->db->one("SELECT COUNT(*) AS n FROM staff WHERE email_key LIKE '%@example.test'")['n'];
                $add('No synthetic demo accounts',$d===0,'Never promote the demonstration database into live use.');
            }
        }
        return ['environment'=>$cfg->get('APP_ENV'),'checks'=>$checks,'passed'=>count(array_filter($checks,fn($c)=>$c['pass'])),'total'=>count($checks),'note'=>'Configuration checks are not hardware attestation, SMTP delivery, database privilege or restoration tests.'];
    }
    /** Explicit first-install operational defaults, independent of demonstration identities. */
    public static function cafeDefaults(Application $a,int $tableCount=8):array {
        Problem::require(PHP_SAPI==='cli','CLI_ONLY','Run this on the local installation console.',403);
        Problem::require($tableCount>=1&&$tableCount<=100,'TABLE_COUNT','Choose between 1 and 100 initial tables.');
        return $a->db->transaction(function()use($a,$tableCount){
            $state=$a->db->lock('SELECT * FROM system_state WHERE id=1');
            if($a->db->one("SELECT id FROM audit_events WHERE action='cafe.defaults_initialized' AND target='installation'"))return ['status'=>'already_applied','accounts_created'=>0,'stock_added'=>0];
            Problem::require(!(int)$state['bootstrap_complete'],'FRESH_ONLY','First-install defaults require an unclaimed fresh database. Existing cafe settings were preserved.',409);
            foreach(['staff','dining_tables','discounts','business_days','customer_orders','payments','dining_sessions','inventory_transactions','purchases']as $table)
                Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$table)['n']===0,'FRESH_ONLY','First-install defaults require an empty cafe. Existing records were preserved.',409);
            foreach([['Senior Citizen','senior',2000,1],['PWD','pwd',2000,1]]as [$name,$kind,$value,$proof])$a->db->insert('discounts',['name'=>$name,'kind'=>$kind,'value'=>$value,'requires_validation'=>$proof]);
            for($i=1;$i<=$tableCount;$i++)$a->db->insert('dining_tables',['table_number'=>$i]);
            $a->audit->record(null,'cafe.defaults_initialized','installation',['tables'=>$tableCount,'discounts'=>['senior','pwd'],'accounts_created'=>0,'stock_added'=>0]);
            return ['status'=>'applied','tables'=>$tableCount,'accounts_created'=>0,'stock_added'=>0];
        });
    }
    public static function demo(Application $a,string $root):array {
        Problem::require(PHP_SAPI==='cli'&&$a->config->get('APP_ENV')==='development','DEMO_FORBIDDEN','Demo seeding is allowed only in a fresh development installation.',403);
        Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n']===0,'NOT_EMPTY','Demo seed requires an empty staff database.',409);
        Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM menu_items')['n']===0&&(int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_items')['n']===0,'NOT_EMPTY','Demo seeding requires an empty business database.',409);
        $credentialPath=$root.'/storage/private/demo-access.json';
        Problem::require(!file_exists($credentialPath)&&!is_link($credentialPath),'FILE_EXISTS','Refusing to overwrite an existing private file: '.$credentialPath,409);
        $access=[];
        $credentialsWritten=false;
        try{$a->db->transaction(function()use($a,&$access,$credentialPath,&$credentialsWritten){
            $state=$a->db->lock('SELECT * FROM system_state WHERE id=1');
            Problem::require($state&&(int)$state['bootstrap_complete']===0,'NOT_EMPTY','Demo seeding requires an empty, unsealed installation.',409);
            Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n']===0
                &&(int)$a->db->one('SELECT COUNT(*) AS n FROM menu_items')['n']===0
                &&(int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_items')['n']===0,
                'NOT_EMPTY','Demo seeding requires an empty staff and business database.',409);
            foreach(['invitations','business_days','customer_orders','payments','dining_sessions','approval_requests','inventory_transactions','purchases','discounts','dining_tables']as $table)
                Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM '.$table)['n']===0,
                    'NOT_EMPTY','Existing ownership setup or business records must not be combined with a demo seed.',409);
            foreach([['employee1',3],['employee2',3]]as [$name,$role]) {
                $pw=substr(Crypto::token(16),0,Crypto::PASSWORD_MAX_LENGTH);
                $email=$name.'@example.test';
                $id=$a->db->insert('staff',['full_name'=>'Employee '.substr($name,-1),'username'=>$name,'email'=>$email,'email_key'=>$email,'password_hash'=>$a->crypto->password($pw),'role_id'=>$role,'is_owner'=>0,'status'=>'active','email_verified_at'=>$a->clock->now(),'security_ready_at'=>$a->clock->now(),'created_at'=>$a->clock->now(),'updated_at'=>$a->clock->now()]);
                $pin=$a->terminals->demoPin($id);
                $access[]=['staff_id'=>$id,'username'=>$name,'profile'=>'Lead Operator','pos_pin'=>$pin,'password'=>$pw];
            }
            // prepare-cafe loads the supplied menu and proposed purchased-stock
            // definitions. No delivered quantity or recipe is invented here.
            foreach([['Senior Citizen','senior',2000,1],['PWD','pwd',2000,1]]as [$name,$kind,$value,$proof])$a->db->insert('discounts',['name'=>$name,'kind'=>$kind,'value'=>$value,'requires_validation'=>$proof]);
            for($i=1;$i<=8;$i++)$a->db->insert('dining_tables',['table_number'=>$i]);
            $a->audit->record(null,'demo.seeded','development',['accounts'=>2,'owners'=>0,'seed_version'=>'0.6.3','inventory_policy'=>'manual','starting_stock'=>0,'notice'=>'Not business data; do not migrate to production.']);
            // Credentials must be available before committing their account/PIN hashes.
            // A failed file write rolls back the complete seed instead of stranding users.
            self::privateWrite($credentialPath,json_encode($access,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
            $credentialsWritten=true;
        });}catch(\Throwable $e){
            if($credentialsWritten)@unlink($credentialPath);
            throw $e;
        }
        return ['message'=>'Two synthetic Lead Operator accounts created with no invented stock. Run prepare-cafe to load the supplied menu and proposed zero-stock ingredient definitions. Sign in with the generated personal passwords in the private access file. Personal PINs require an enrolled cafe browser. Use a separate empty database for real owner bootstrap.','private_access_file'=>'storage/private/demo-access.json'];
    }
    /** Add a synthetic owner ONLY to an existing original seed-demo database. */
    public static function demoOwner(Application $a,string $root):array {
        Problem::require(PHP_SAPI==='cli'&&DemoOwner::enabled($a->config),'DEMO_FORBIDDEN',
            'Owner showcase requires APP_ENV=development, DEMO_OWNER_SHOWCASE=1, demo billing and a loopback HTTP origin.',403);
        Problem::require(is_file($root.'/storage/private/demo-access.json'),'DEMO_BASELINE',
            'Run seed-demo on a fresh development database first; no real installation can be converted to a demo.',409);
        Problem::require(!file_exists($root.'/storage/private/demo-owner-access.json'),'DEMO_EXISTS',
            'Owner showcase credentials already exist. Preserve the existing credentials and database.',409);
        $state=$a->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1');
        Problem::require($state&&(int)$state['bootstrap_complete']===0,'DEMO_FORBIDDEN',
            'Do not add a synthetic owner to a sealed or real ownership installation.',409);
        $people=$a->db->rows('SELECT username,email_key,is_owner,status FROM staff ORDER BY id');
        Problem::require(count($people)===2&&array_column($people,'username')===['employee1','employee2'],
            'DEMO_BASELINE','Exactly the two original seed-demo employees must exist.',409);
        foreach($people as $row){
            Problem::require(($row['email_key']??'')===$row['username'].'@example.test'
                && (int)$row['is_owner']===0 && $row['status']==='active',
                'DEMO_BASELINE','A non-demo or modified staff record exists. Owner showcase refused.',409);
        }
        $seed=$a->db->one("SELECT payload FROM audit_events WHERE action='demo.seeded' AND target='development' ORDER BY id LIMIT 1");
        Problem::require($seed!==null,
            'DEMO_BASELINE','The original demonstration seed was not found.',409);
        $a->audit->verify();
        $seedData=json_decode($seed['payload'],true,32,JSON_THROW_ON_ERROR);
        $originalSeed=$a->db->one("SELECT id FROM inventory_transactions WHERE source_key LIKE 'demo:opening:%'")!==null;
        $emptyManualSeed=in_array($seedData['seed_version']??null,['0.6.2','0.6.3'],true)
            &&($seedData['inventory_policy']??null)==='manual'&&($seedData['starting_stock']??null)===0
            &&(int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n']===0
            &&(int)$a->db->one('SELECT COUNT(*) AS n FROM purchases')['n']===0
            &&(int)$a->db->one('SELECT COUNT(*) AS n FROM customer_orders')['n']===0;
        Problem::require($originalSeed||$emptyManualSeed,
            'DEMO_BASELINE','The original demo seed or untouched zero-stock classroom seed is required.',409);
        $password=substr(Crypto::token(16),0,Crypto::PASSWORD_MAX_LENGTH);
        $now=$a->clock->now();
        $access=['username'=>'demoowner','profile'=>'Business Owner (LOCAL SIMULATION ONLY)',
            'password'=>$password,'hardware_authenticated'=>false,
            'environment'=>'development loopback only'];
        $credentialPath=$root.'/storage/private/demo-owner-access.json';
        // Write the secret first, then transactionally create the user. A failed insert
        // deletes the secret; a failed file write cannot create a stranded account.
        self::privateWrite($credentialPath,
            json_encode($access,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
        try {$a->db->transaction(function()use($a,$password,$now){
            Problem::require((int)$a->db->one('SELECT COUNT(*) AS n FROM staff WHERE is_owner=1')['n']===0,
                'DEMO_EXISTS','Owner account already exists.',409);
            $id=$a->db->insert('staff',['full_name'=>'Business Owner',
                'username'=>'demoowner','email'=>'demoowner@example.test',
                'email_key'=>'demoowner@example.test','password_hash'=>$a->crypto->password($password),
                'role_id'=>1,'is_owner'=>1,'status'=>'active','email_verified_at'=>$now,
                'security_ready_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
            $a->audit->record(null,'demo.owner_showcase_seeded','staff:'.$id,
                ['notice'=>'Synthetic local-only owner; hardware proof NOT completed; never deploy this data.']);
        });}catch(\Throwable $e){
            @unlink($credentialPath);
            throw $e;
        }
        return ['message'=>'Local-only simulated Business Owner added without altering existing staff, orders or inventory. This is a synthetic teaching identity. Real owners use the configured email-link setup and their own passwords. Never use this database for production.',
            'username'=>'demoowner','private_access_file'=>'storage/private/demo-owner-access.json',
            'notice'=>'Sign in at the configured localhost app; password is stored only in the private file.'];
    }

}
