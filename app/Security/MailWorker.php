<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Config,Database,Clock,Problem,Crypto};
/** Run with a separate OS/database principal. Never instantiate in the HTTP process. */
final class MailWorker {
    private const LEASE_SECONDS=180;
    private const MAX_ATTEMPTS=5;
    public function __construct(private Database $db,private Config $app,private Config $worker,private Clock $clock) {}

    /** Local validation only: no SMTP connection, authentication or message delivery. */
    public function check():array {
        $transport=$this->worker->get('MAIL_TRANSPORT','smtp');
        Problem::require(in_array($transport,['smtp','file'],true),'MAIL_CONFIG','Choose smtp or the development-only file transport.',503);
        Problem::require($transport!=='file'||!$this->app->production(),'MAIL_TRANSPORT','A local mail sink is prohibited in production.',503);
        $origin=$this->app->get('APP_ORIGIN');$parts=parse_url($origin);
        Problem::require(is_array($parts)&&filter_var($origin,FILTER_VALIDATE_URL)!==false&&in_array($parts['scheme']??'',['http','https'],true)&&!isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['query'])&&!isset($parts['fragment'])&&in_array($parts['path']??'',['','/'],true)&&(!$this->app->production()||$parts['scheme']==='https'),'MAIL_ORIGIN','Set the trusted application APP_ORIGIN in the private worker configuration or use the explicit local --origin option. Production requires HTTPS.',503);
        $public=$this->app->key('OUTBOX_PUBLIC_KEY');
        $private=$this->worker->key('OUTBOX_PRIVATE_KEY');
        $probe=sodium_crypto_box_seal('EC-IPOMS mail key check',$public);
        $opened=sodium_crypto_box_seal_open($probe,sodium_crypto_box_keypair_from_secretkey_and_publickey($private,$public));
        Problem::require($opened==='EC-IPOMS mail key check','MAIL_KEYS','The worker key does not match the existing application outbox key. Preserve the original keys.',503);
        $state=$this->db->one('SELECT epoch FROM system_state WHERE id=1');
        Problem::require($state&&hash_equals($state['epoch'],$this->app->get('DEPLOYMENT_EPOCH')),'MAIL_EPOCH','The worker deployment epoch does not match this database.',503);
        $result=['configuration'=>'valid','transport'=>$transport,'trusted_origin'=>rtrim($origin,'/'),'outbox_keys'=>'matched','deployment_epoch'=>'matched','smtp_connection_tested'=>false,'delivery_tested'=>false];
        if($transport==='smtp'){
            Problem::require(class_exists(\PHPMailer\PHPMailer\PHPMailer::class),'MAIL_DEPENDENCY','Install the locked Composer dependencies; PHPMailer is required.',503);
            $s=$this->smtpSettings();
            $result+=$s;
        }
        return $result;
    }
    /** Only non-secret transport settings may be returned or logged. */
    private function smtpSettings():array {
        $host=trim($this->worker->get('MAIL_HOST'));
        $port=$this->worker->int('MAIL_PORT',465);
        $encryption=strtolower($this->worker->get('MAIL_ENCRYPTION',$port===465?'smtps':'starttls'));
        Problem::require(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D',$host)===1,'MAIL_CONFIG','Set one SMTP host name.',503);
        Problem::require(($port===587&&$encryption==='starttls')||($port===465&&$encryption==='smtps'),'MAIL_CONFIG','Use port 587 with starttls or port 465 with smtps. Unencrypted SMTP is disabled.',503);
        $username=$this->worker->get('MAIL_USERNAME');
        $password=$this->password();
        $from=$this->worker->get('MAIL_FROM');
        Problem::require($username!==''&&$password!==''&&!preg_match('/[\r\n]/',$username.$password),'MAIL_CONFIG','Set the private SMTP username and password in the worker configuration.',503);
        Problem::require(filter_var($from,FILTER_VALIDATE_EMAIL)!==false&&!preg_match('/[\r\n]/',$this->worker->get('MAIL_FROM_NAME')),'MAIL_CONFIG','Set a valid sender address and name.',503);
        if(strtolower($host)==='smtp.gmail.com'){
            Problem::require(filter_var($username,FILTER_VALIDATE_EMAIL)!==false&&strcasecmp($from,$username)===0,'MAIL_CONFIG','For Gmail, use the complete sender email address for MAIL_USERNAME and MAIL_FROM.',503);
            Problem::require(strlen($password)===16,'MAIL_CONFIG','For Gmail, set a 16-character Google App Password; do not use the account password.',503);
        }
        return ['host'=>$host,'port'=>$port,'encryption'=>$encryption];
    }
    private function password():string {
        $password=$this->worker->get('MAIL_PASSWORD',$this->worker->get('SMTP_KEY'));
        // Google displays App Passwords in groups. No credentials enter logs or argv.
        return strtolower($this->worker->get('MAIL_HOST'))==='smtp.gmail.com'?str_replace(' ','',$password):$password;
    }
    public function status():array {
        $counts=[];
        foreach($this->db->rows('SELECT status,COUNT(*) AS total FROM email_outbox GROUP BY status')as $row)$counts[$row['status']]=(int)$row['total'];
        $due=$this->db->one("SELECT COUNT(*) AS total,MIN(created_at) AS oldest_created_at FROM email_outbox WHERE status='queued' AND next_attempt<=?",[$this->clock->now()]);
        $last=$this->db->one("SELECT MAX(accepted_at) AS accepted_at FROM email_outbox WHERE status='accepted'");
        return ['counts'=>$counts,'due'=>(int)$due['total'],'oldest_due_created_at'=>$due['oldest_created_at'],'last_transport_acceptance'=>$last['accepted_at'],'acceptance_is_not_inbox_delivery'=>true];
    }
    public function run(int $limit=20):array {
        Problem::require($limit>=1&&$limit<=200,'MAIL_LIMIT','Worker batch size must be between 1 and 200.');
        Problem::require(!$this->db->inTransaction(),'MAIL_TRANSACTION','The mail worker must run outside a business transaction.',500);
        // Missing keys, credentials or a mismatched deployment must not consume queue attempts.
        $this->check();
        $result=['accepted'=>0,'expired'=>0,'retry'=>0,'failed'=>0];
        for($i=0;$i<$limit;$i++) {
            $job=$this->db->transaction(function(){
                $j=$this->db->lock("SELECT * FROM email_outbox WHERE ((status='queued' AND next_attempt<=?) OR (status='sending' AND lease_until<=?)) ORDER BY created_at,id LIMIT 1",[$this->clock->now(),$this->clock->now()]);
                if(!$j)return null;
                $claim=Crypto::token();
                $this->db->update('email_outbox',$j['id'],['status'=>'sending','lease_until'=>$this->clock->after(self::LEASE_SECONDS),'lease_token'=>$claim,'attempts'=>(int)$j['attempts']+1]);
                return [...$j,'lease_token'=>$claim,'attempts'=>(int)$j['attempts']+1];
            });
            if(!$job)break;
            try {
                $valid=!$this->clock->expired($job['expires_at']);
                if($job['challenge_id']!==null){
                    $c=$this->db->one('SELECT * FROM email_challenges WHERE id=?',[$job['challenge_id']]);
                    $valid=$valid&&$c!==null&&$c['consumed_at']===null&&!$this->clock->expired($c['expires_at'])&&$c['epoch']===$this->app->get('DEPLOYMENT_EPOCH');
                    if($valid&&$c['staff_id']!==null){
                        $u=$this->db->one('SELECT id,access_version FROM staff WHERE id=?',[(int)$c['staff_id']]);
                        $valid=$u!==null&&(int)$u['access_version']===(int)$c['access_version'];
                    }
                }
                if(!$valid){
                    $this->finish($job,['status'=>'expired','ciphertext'=>null,'last_error'=>null]);
                    $result['expired']++;
                    continue;
                }
                Problem::require((int)$job['attempts']<=self::MAX_ATTEMPTS,'MAIL_ATTEMPTS','The worker retry budget was exhausted.',503);
                $private=$this->worker->key('OUTBOX_PRIVATE_KEY');
                $public=$this->app->key('OUTBOX_PUBLIC_KEY');
                $cipher=base64_decode($job['ciphertext']??'',true);
                $raw=$cipher===false?false:sodium_crypto_box_seal_open($cipher,sodium_crypto_box_keypair_from_secretkey_and_publickey($private,$public));
                Problem::require($raw!==false,'MAIL_CRYPTO','Outbox payload cannot be decrypted.',503);
                $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                sodium_memzero($raw);
                Problem::require($p['id']===$job['id']&&$p['recipient']===$job['recipient']&&$p['purpose']===$job['purpose']&&$p['key_version']===1,'MAIL_BINDING','Encrypted payload does not match its authorized queue record.',503);
                if($job['purpose']==='account_link'){
                    $link=$this->db->one('SELECT * FROM account_links WHERE id=?',[(int)($p['details']['link_id']??0)]);
                    $live=$link&&$link['consumed_at']===null&&!$this->clock->expired($link['expires_at'])&&$link['epoch']===$this->app->get('DEPLOYMENT_EPOCH')&&$link['recipient']===$job['recipient'];
                    if($live&&$link['staff_id']!==null){
                        $staff=$this->db->one('SELECT access_version FROM staff WHERE id=?',[$link['staff_id']]);
                        $live=$staff&&(int)$staff['access_version']===(int)$link['access_version'];
                    }
                    if($live&&$link['purpose']==='owner_invite'){
                        try{OwnerAccess::invitationForLink($this->db,$this->app,$this->clock,$link);}
                        catch(Problem){$live=false;}
                    }
                    if(!$live){$this->finish($job,['status'=>'expired','ciphertext'=>null,'last_error'=>null]);$result['expired']++;continue;}
                }
                [$subject,$body]=$this->message($p);
                $this->send($p['recipient'],$subject,$body,$job['id']);
                $this->finish($job,['status'=>'accepted','ciphertext'=>null,'accepted_at'=>$this->clock->now(),'last_error'=>null]);
                $result['accepted']++;
            }
            catch(\Throwable $e){
                // Never persist passwords, codes, SMTP credentials or provider exception text.
                $terminal=(int)$job['attempts']>=self::MAX_ATTEMPTS;
                $this->finish($job,['status'=>$terminal?'failed':'queued','next_attempt'=>$this->clock->after(min(300,15*(2**min(4,(int)$job['attempts'])))),'last_error'=>'Mail transport/payload failed. Check private worker configuration and queue status.','ciphertext'=>$terminal?null:$job['ciphertext']]);
                $result[$terminal?'failed':'retry']++;
            }
        }
        return $result;
    }
    private function finish(array $job,array $fields):void {
        $this->db->transaction(function()use($job,$fields){
            $now=$this->db->lock('SELECT * FROM email_outbox WHERE id=?',[$job['id']]);
            if(!$now||$now['lease_token']!==$job['lease_token'])return;
            $this->db->update('email_outbox',$job['id'],[...$fields,'lease_until'=>null,'lease_token'=>null]);
        });
    }
    private function message(array $p):array {
        $purposes=['pos_pin'=>'Set or replace your personal POS PIN','registration'=>'Verify your staff registration','password_reset'=>'Verify your password recovery','password_change'=>'Confirm your password change','email_old'=>'Confirm a change from your existing email','email_new'=>'Verify your proposed email address','factor_change'=>'Confirm your authenticator change','assisted_recovery'=>'Verify your approved recovery case','enrollment_resume'=>'Resume your security enrollment'];
        $d=$p['details'];
        $base="EC-IPOMS\n\n";
        if($p['purpose']==='account_link'){
            $titles=['staff_signup'=>'Complete your employee registration','owner_setup'=>'Set up your Business Owner account','owner_invite'=>'Accept your Business Owner invitation','password_reset'=>'Reset your password','email_change'=>'Confirm your new email address'];
            $title=$titles[$d['action']??'']??null;
            $url=$d['url']??'';
            $origin=rtrim($this->app->get('APP_ORIGIN'),'/');
            Problem::require($title!==null&&is_string($url)&&str_starts_with($url,$origin.'/?account_link=')&&preg_match('/^[A-Za-z0-9_-]{43}$/D',substr($url,strlen($origin.'/?account_link=')))===1,'MAIL_TEMPLATE','Invalid account link payload.',503);
            return ['EC-IPOMS: '.$title,$base.$title."\n\nOpen this link and confirm on the EC-IPOMS page:\n".$url."\n\nThis link expires 5 minutes after it was requested and can be used once. Requesting another link replaces the previous one.\n\nNo verification code is needed. Do not forward this email. If you did not request this action, ignore this email. Your account is unchanged until the form is completed."];
        }
        if(isset($purposes[$p['purpose']])){
            Problem::require(is_string($d['code']??null)&&preg_match('/^[0-9]{8}$/D',$d['code'])===1,'MAIL_TEMPLATE','Invalid code payload.',503);
            return ['EC-IPOMS: '.$purposes[$p['purpose']],$base.$purposes[$p['purpose']]."\nCode: ".$d['code']."\nRequest: ".$d['request_id']."\nExpires after 10 minutes.\n\nEnter this code only on the known EC-IPOMS screen that you opened. Never give it to an administrator or developer. If you did not request this, ignore it and contact a Business Owner."];
        }
        if($p['purpose']==='invitation'){
            $known=array_key_exists('is_owner',$d);
            $owner=(bool)($d['is_owner']??false);
            $steps=$known?($owner?'Choose your own password and complete the protected Business Owner hardware-key enrollment and independent approval.':'This invitation approves your Lead Operator account. Verify your email, then choose your own password and six-digit personal POS PIN.'):'Complete the account-specific verification steps shown by the application. Business Owner accounts retain hardware-key enrollment and independent approval.';
            return ['EC-IPOMS '.($known?($owner?'Business Owner':'staff'):'account').' invitation',$base."The business has invited this email address.\nInvitation: ".$d['invitation']."\nOpen the known local EC-IPOMS application, choose Accept invitation, and enter the invitation. It expires after 48 hours.\n\n".$steps."\nNo password or PIN is sent in email. Your personal PIN works only on an owner-enrolled cafe terminal."];
        }
        Problem::require($p['purpose']==='security_notice','MAIL_TEMPLATE','Unknown email purpose.',503);
        return ['EC-IPOMS security notification',$base."Security event: ".(string)($d['event']??'Account security change')."\n".(isset($d['case_id'])?"Recovery case: ".$d['case_id']."\n":'')."\nReview this event in the known application. Contact a Business Owner immediately if unexpected. We will never ask you to disclose your password, email code, PIN or recovery-code list."];
    }
    private function send(string $recipient,string $subject,string $body,string $id):void {
        Problem::require(filter_var($recipient,FILTER_VALIDATE_EMAIL)!==false,'MAIL_RECIPIENT','Invalid queue recipient.',503);
        $transport=$this->worker->get('MAIL_TRANSPORT','smtp');
        if($transport==='file'){
            Problem::require(!$this->app->production(),'MAIL_TRANSPORT','A local mail sink is prohibited in production.',503);
            $dir=$this->worker->get('MAIL_SINK_DIR',dirname(__DIR__,2).'/storage/mail');
            if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new \RuntimeException('Cannot create private mail sink.');
            $real=realpath($dir);$public=realpath(dirname(__DIR__,2).'/public');
            Problem::require($real!==false&&$public!==false&&$real!==$public&&!str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$public).'/'),'MAIL_SINK','The development mail sink must be outside the public web root.',503);
            $path=$dir.'/'.$id.'.eml';
            $content="To: $recipient\nSubject: $subject\n\n$body";
            Problem::require(file_put_contents($path,$content,LOCK_EX)===strlen($content),'MAIL_SINK','Unable to write private development mail.',503);
            Problem::require(chmod($path,0600),'MAIL_SINK','Unable to protect private development mail.',503);
            return;
        }
        $this->smtpMessage($recipient,$subject,$body,$id)->send();
    }
    /** Builds a real PHPMailer message without network I/O; send() is the sole dispatch point. */
    private function smtpMessage(string $recipient,string $subject,string $body,string $id):\PHPMailer\PHPMailer\PHPMailer {
        $s=$this->smtpSettings();
        $mailer=new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->SMTPAuth=true;
        $mailer->SMTPDebug=0;
        $mailer->Host=$s['host'];
        $mailer->Port=$s['port'];
        $mailer->SMTPSecure=$s['encryption']==='smtps'?\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS:\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->Username=$this->worker->get('MAIL_USERNAME');
        $mailer->Password=$this->password();
        $mailer->Timeout=10;
        $mailer->getSMTPInstance()->Timelimit=20;
        $mailer->CharSet='UTF-8';
        $mailer->SMTPOptions=['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
        $mailer->setFrom($this->worker->get('MAIL_FROM'),$this->worker->get('MAIL_FROM_NAME','Eclissi Cafe / EC-IPOMS'));
        $mailer->addAddress($recipient);
        $domain=substr(strrchr($this->worker->get('MAIL_FROM'),'@'),1);
        $mailer->MessageID='<ecipoms.'.hash('sha256',$id).'@'.$domain.'>';
        $mailer->Subject=$subject;
        $mailer->Body=$body;
        $mailer->isHTML(false);
        return $mailer;
    }
}
