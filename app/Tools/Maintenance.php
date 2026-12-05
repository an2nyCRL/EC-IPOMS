<?php
declare(strict_types=1);
namespace Eclissi\Tools;
use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Problem};
/** Local, separately credentialed maintenance. No web route invokes these commands. */
final class Maintenance {
    public static function expire(Application $a):array {
        return $a->db->transaction(function()use($a){
            $now=$a->clock->now();
            $counts=[];
            $counts['sessions']=$a->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE revoked_at IS NULL AND expires_at<=?',[$now,$now]);
            $counts['invitations']=$a->db->run("UPDATE invitations SET status='expired' WHERE status='invited' AND expires_at<=?",[$now]);
            $counts['receipt_grants']=$a->db->run("UPDATE qr_invoice_downloads SET status='expired' WHERE status='active' AND expires_at<=?",[$now]);
            // Eligibility always checks the deadline during business writes as well.
            // Named diners expire individually; unserved paid slots keep their cohort open.
            $counts['dining_sessions']=$a->sessions->expire();
            $counts['mail']=$a->db->run("UPDATE email_outbox SET status='expired',ciphertext=NULL,lease_token=NULL,lease_until=NULL WHERE status IN ('queued','sending') AND expires_at<=?",[$now]);
            return $counts;
        });
    }
    public static function checkpoint(Application $a,Config $c):array {
        $snapshot=$a->db->snapshot(function()use($a){
            $head=$a->audit->verify();
            return ['schema'=>1,'deployment_epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'exported_at'=>$a->clock->now(),'head'=>$head,'events'=>$a->db->rows('SELECT * FROM audit_events ORDER BY id')];
        });
        $name='audit-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
        $body=Crypto::canonical($snapshot)."\n";
        // Encrypt independently stored records, which may contain staff identifiers.
        $sealed=sodium_crypto_box_seal($body,$a->config->key('BACKUP_PUBLIC_KEY'));
        $sha=hash('sha256',$sealed);
        $name.='.sealed';
        $location=self::archive($c,$name,$sealed);
        $a->db->transaction(function()use($a){
            $a->db->update('system_state',1,['last_export_at'=>$a->clock->now()]);
        });
        return ['archive'=>$location,'sha256'=>$sha,'events'=>$snapshot['head']['events'],'head'=>$snapshot['head']['head'],'warning'=>'Independent retention must be enforced by the storage owner. A writable directory on the application host alone does not protect against host compromise.'];
    }
    private static function archive(Config $cfg,string $name,string $body):string {
        if($cfg->get('ARCHIVE_TRANSPORT','directory')==='s3') {
            Problem::require(class_exists(\Aws\S3\S3Client::class),'DEPENDENCY','AWS SDK is not installed.',503);
            $bucket=$cfg->get('S3_BUCKET');
            Problem::require($bucket!==''&&$cfg->get('S3_REGION')!=='','ARCHIVE_CONFIG','An owner-managed bucket and region are required.');
            $client=new \Aws\S3\S3Client(['version'=>'latest','region'=>$cfg->get('S3_REGION')]);
            $key=trim($cfg->get('S3_PREFIX','ec-ipoms'),'/').'/'.$name;
            $r=$client->putObject(['Bucket'=>$bucket,'Key'=>$key,'Body'=>$body,'ContentType'=>'application/octet-stream','ServerSideEncryption'=>'AES256','ObjectLockMode'=>'COMPLIANCE','ObjectLockRetainUntilDate'=>new \DateTimeImmutable('+'.$cfg->int('RETENTION_DAYS',90).' days')]);
            Problem::require(!empty($r['VersionId']),'ARCHIVE_NOT_RETAINED','Archive did not return a version ID. Verify Object Lock and retention configuration.',503);
            return 's3://'.$bucket.'/'.$key.'?versionId='.$r['VersionId'];
        }
        $dir=$cfg->get('ARCHIVE_DIRECTORY');
        Problem::require($dir!==''&&is_dir($dir),'ARCHIVE_CONFIG','Create the private, independent archive directory and set ARCHIVE_DIRECTORY.');
        $path=rtrim($dir,'/\\').DIRECTORY_SEPARATOR.$name;
        Installer::privateWrite($path,$body);
        return $path;
    }
    /** Uses mysqldump credentials in a protected defaults file, never in process arguments. */
    public static function backup(Application $a,Config $ops,string $output):array {
        $defaults=$ops->get('MYSQL_DEFAULTS_FILE');
        $database=$ops->get('MYSQL_DATABASE');
        $exe=$ops->get('MYSQLDUMP_BINARY','mysqldump');
        Problem::require(is_file($defaults)&&preg_match('/^[a-zA-Z0-9_]+$/D',$database)===1,'BACKUP_CONFIG','A protected MySQL defaults file and database name are required.');
        Problem::require(!file_exists($output),'FILE_EXISTS','Refusing to replace an existing backup.',409);
        $process=proc_open([$exe,'--defaults-extra-file='.$defaults,'--single-transaction','--quick','--skip-lock-tables','--no-tablespaces','--set-gtid-purged=OFF','--hex-blob',$database],[0=>['pipe','r'],1=>['pipe','w'],2=>['file',$output.'.errors','w']],$pipes,null,null,['bypass_shell'=>true]);
        if(!is_resource($process))throw new \RuntimeException('mysqldump could not be started.');
        fclose($pipes[0]);
        $key=sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$stream,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $manifest=['schema'=>1,'created_at'=>$a->clock->now(),'source_epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'migration'=>$a->db->rows('SELECT * FROM schema_migrations'),'config'=>$a->config->all(),'warning'=>'Contains application secrets. Owner-only decrypt; never put restored credentials on a public server. Rotate epoch and review factor revocations before enabling restored login.'];
        $head=['sealed_key'=>base64_encode(sodium_crypto_box_seal($key,$a->config->key('BACKUP_PUBLIC_KEY'))),'stream_header'=>base64_encode($header)];
        sodium_memzero($key);
        $old=umask(0077);
        $out=fopen($output,'x');
        umask($old);
        if(!$out){
            proc_terminate($process);
            throw new \RuntimeException('Cannot create backup.');
        }
        chmod($output,0600);
        $write=function(string $raw,bool $final=false)use(&$stream,$out):void{
            $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($stream,$raw,'',$final?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:0);
            $frame=pack('N',strlen($cipher)).$cipher;
            $off=0;
            while($off<strlen($frame)){
                $n=fwrite($out,substr($frame,$off));
                if(!$n)throw new \RuntimeException('Backup write failed.');
                $off+=$n;
            }
        }
        ;
        try {
            fwrite($out,"ECIPOMS-BACKUP-1\n".json_encode($head,JSON_THROW_ON_ERROR)."\n");
            $write(Crypto::canonical($manifest));
            $bytes=0;
            while(!feof($pipes[1])){
                $buf=fread($pipes[1],65536);
                if($buf===false)throw new \RuntimeException('Dump read failed.');
                if($buf!==''){
                    $bytes+=strlen($buf);
                    $write($buf);
                }
            }
            fclose($pipes[1]);
            $code=proc_close($process);
            $process=null;
            Problem::require($code===0&&$bytes>0,'BACKUP_FAILED','mysqldump failed or returned an empty dump. No complete backup was created.',503);
            $write('',true);
            fflush($out);
            fclose($out);
            $out=null;
            @unlink($output.'.errors');
            return ['backup'=>$output,'sha256'=>hash_file('sha256',$output),'sql_bytes'=>$bytes,'next'=>'Copy to independent retention-protected and offline storage, then execute a restore drill on a clean machine.'];
        }
        catch(\Throwable $e){
            if(is_resource($process))proc_terminate($process);
            if(is_resource($out))fclose($out);
            @unlink($output);
            throw $e;
        }
    }
    /** Decrypts to NEW files only. It intentionally does not import or activate a database. */
    public static function extract(string $input,Config $owner,string $directory):array {
        Problem::require(is_file($input)&&!file_exists($directory),'RESTORE_TARGET','Supply an existing backup and a new, private extraction directory.');
        mkdir($directory,0700,true);
        $in=fopen($input,'rb');
        $read=function(int $n)use($in):string{
            $s='';
            while(strlen($s)<$n){
                $x=fread($in,$n-strlen($s));
                if($x===false||$x==='')throw new \RuntimeException('Truncated backup.');
                $s.=$x;
            }
            return $s;
        }
        ;
        try {
            Problem::require(fgets($in)==="ECIPOMS-BACKUP-1\n",'BACKUP_FORMAT','Invalid backup header.');
            $head=json_decode(fgets($in,4096),true,16,JSON_THROW_ON_ERROR);
            $key=sodium_crypto_box_seal_open(base64_decode($head['sealed_key'],true),sodium_crypto_box_keypair_from_secretkey_and_publickey($owner->key('BACKUP_PRIVATE_KEY'),$owner->key('BACKUP_PUBLIC_KEY')));
            Problem::require($key!==false,'BACKUP_KEY','Cannot decrypt this backup with the supplied owner key.');
            $stream=sodium_crypto_secretstream_xchacha20poly1305_init_pull(base64_decode($head['stream_header'],true),$key);
            sodium_memzero($key);
            $old=umask(0077);
            $sql=fopen($directory.'/database.sql','x');
            umask($old);
            $index=0;
            $final=false;
            while(!$final){
                $len=unpack('Nn',$read(4))['n'];
                Problem::require($len>=17&&$len<=16777216,'BACKUP_FORMAT','Invalid backup record length.');
                $dec=sodium_crypto_secretstream_xchacha20poly1305_pull($stream,$read($len));
                Problem::require($dec!==false,'BACKUP_INTEGRITY','Backup authentication failed.');
                [$plain,$tag]=$dec;
                if($index++===0){
                    json_decode($plain,true,512,JSON_THROW_ON_ERROR);
                    Installer::privateWrite($directory.'/manifest.private.json',$plain."\n");
                }
                else{
                    if($plain!=='')fwrite($sql,$plain);
                }
                $final=$tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
            Problem::require(fread($in,1)==='','BACKUP_FORMAT','Unexpected trailing backup data.');
            fclose($sql);
            fclose($in);
            return ['directory'=>$directory,'status'=>'Authenticated extraction complete. Database NOT imported and restored login NOT enabled. Follow docs/OPERATIONS.md.'];
        }
        catch(\Throwable $e){
            if(isset($sql)&&is_resource($sql))fclose($sql);
            if(is_resource($in))fclose($in);
            @unlink($directory.'/database.sql');
            @unlink($directory.'/manifest.private.json');
            @rmdir($directory);
            throw $e;
        }
    }
}
