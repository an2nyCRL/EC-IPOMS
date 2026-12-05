<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem};
final class MailProofs {
    public const LINK_SECONDS=300;
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,private Clock $clock,private RateLimiter $rate){
    }
    /** A new browser may complete the link, but must submit the normal CSRF-protected form. */
    public function reserveLinkRequest(string $purpose,string $recipient,string $ip):void {
        Input::choice($purpose,['staff_signup','owner_setup','owner_invite','password_reset','email_change']);
        $recipient=Input::email($recipient);
        $allowed=$this->rate->take('link:global',200,3600);
        $allowed=$this->rate->take('link:ip:'.$ip,30,3600)&&$allowed;
        $allowed=$this->rate->take('link:mailbox:'.strtolower($recipient),8,3600)&&$allowed;
        $allowed=$this->rate->take('link:cooldown:'.strtolower($recipient).':'.$purpose,1,60)&&$allowed;
        Problem::require($allowed,'THROTTLED','Please wait at least one minute before requesting another link.',429);
    }
    public function issueLink(string $purpose,string $recipient,string $ip,?array $staff=null,?int $signup=null,array $payload=[],bool $reserved=false):array {
        Input::choice($purpose,['staff_signup','owner_setup','owner_invite','password_reset','email_change']);
        $recipient=Input::email($recipient);
        $origin=$this->trustedOrigin();
        if(!$reserved)$this->reserveLinkRequest($purpose,$recipient,$ip);
        return $this->db->transaction(function()use($purpose,$recipient,$staff,$signup,$payload,$origin){
            // Serialize issuance for one account/signup. Resends invalidate links across browsers.
            if($staff)$this->db->record('staff',(int)$staff['id'],true);
            if($signup)$this->db->record('staff_signups',$signup,true);
            $this->db->run('UPDATE account_links SET consumed_at=? WHERE purpose=? AND recipient=? AND consumed_at IS NULL',[$this->clock->now(),$purpose,$recipient]);
            if($staff)$this->db->run('UPDATE account_links SET consumed_at=? WHERE purpose=? AND staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$purpose,$staff['id']]);
            if($signup)$this->db->run('UPDATE account_links SET consumed_at=? WHERE signup_id=? AND consumed_at IS NULL',[$this->clock->now(),$signup]);
            $token=Crypto::token(32);
            $expires=$this->clock->after(self::LINK_SECONDS);
            $id=$this->db->insert('account_links',['token_hash'=>$this->crypto->digest($token),'purpose'=>$purpose,'recipient'=>$recipient,'staff_id'=>$staff['id']??null,'signup_id'=>$signup,'access_version'=>(int)($staff['access_version']??0),'epoch'=>$this->cfg->get('DEPLOYMENT_EPOCH'),'payload'=>Crypto::canonical($payload),'expires_at'=>$expires,'created_at'=>$this->clock->now()]);
            $this->queue($recipient,'account_link',['link_id'=>$id,'action'=>$purpose,'url'=>$origin.'/?account_link='.rawurlencode($token),'expires_minutes'=>5],$staff['id']??null,null,self::LINK_SECONDS);
            return ['expires_at'=>$expires,'resend_after_seconds'=>60];
        });
    }
    public function trustedOrigin():string {
        $origin=rtrim($this->cfg->get('APP_ORIGIN'),'/');
        $parts=parse_url($origin);
        Problem::require(is_array($parts)&&isset($parts['scheme'],$parts['host'])&&in_array($parts['scheme'],['http','https'],true)&&!isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['query'])&&!isset($parts['fragment'])&&empty($parts['path']),'MAIL_ORIGIN','The application address must be configured before sending account links.',503);
        Problem::require(!$this->cfg->production()||$parts['scheme']==='https','MAIL_ORIGIN','A secure application address is required for account links.',503);
        return $origin;
    }
    /** Read-only validation; GET page loads and email scanners never consume a token. */
    public function inspectLink(string $token,?string $purpose=null,bool $lock=false):array {
        Problem::require(preg_match('/^[A-Za-z0-9_-]{43}$/D',$token)===1,'INVALID_LINK','This link is invalid or has expired. Request a new link.',422);
        $sql='SELECT * FROM account_links WHERE token_hash=?';
        $r=$lock?$this->db->lock($sql,[$this->crypto->digest($token)]):$this->db->one($sql,[$this->crypto->digest($token)]);
        $details=($r['purpose']??null)==='owner_invite'?['purpose'=>'owner_invite']:[];
        if(!($r!==null&&($purpose===null||$r['purpose']===$purpose)&&$r['consumed_at']===null&&!$this->clock->expired($r['expires_at'])&&hash_equals($r['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH'))))
            throw new Problem('INVALID_LINK','This link is invalid, expired, or already used. Request a new link.',422,$details);
        if($r['staff_id']!==null){
            $staff=$this->db->record('staff',(int)$r['staff_id']);
            if((int)$staff['access_version']!==(int)$r['access_version'])throw new Problem('INVALID_LINK','Account access changed. Request a new link.',422,$details);
        }
        if($r['purpose']==='owner_invite')OwnerAccess::invitationForLink($this->db,$this->cfg,$this->clock,$r,$lock);
        return $r;
    }
    public function consumeLink(string $token,string $purpose):array {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Account links must be consumed with the account change.',500);
        $r=$this->inspectLink($token,$purpose,true);
        $changed=$this->db->run('UPDATE account_links SET consumed_at=? WHERE id=? AND consumed_at IS NULL',[$this->clock->now(),$r['id']]);
        Problem::require($changed===1,'INVALID_LINK','This link has already been used. Request a new link.',409);
        return $r;
    }
    public function issue(string $purpose,string $recipient,string $context,string $ip,?array $staff=null,?int $registration=null,array $payload=[]):string {
        Input::choice($purpose,['registration','password_reset','password_change','email_old','email_new','factor_change','assisted_recovery','enrollment_resume','pos_pin']);
        $recipient=Input::email($recipient);
        $ok=$this->rate->take('mail:global',200,3600);
        $ok=$this->rate->take('mail:ip:'.$ip,30,3600)&&$ok;
        $ok=$this->rate->take('mail:account:'.strtolower($recipient),5,3600)&&$ok;
        $ok=$this->rate->take('mail:cool:'.strtolower($recipient).':'.$purpose,1,60)&&$ok;
        if(!$ok)throw new Problem('THROTTLED','Please wait before requesting another code.',429);
        return $this->db->transaction(function()use($purpose,$recipient,$context,$staff,$registration,$payload){
            $id=Crypto::token();
            $code=str_pad((string)random_int(0,99999999),8,'0',STR_PAD_LEFT);
            $ctx=$this->crypto->digest($context);
            $epoch=$this->cfg->get('DEPLOYMENT_EPOCH');
            // Only supersede a previous proof for the same authenticated request context.
            $this->db->run('UPDATE email_challenges SET consumed_at=? WHERE context_hash=? AND purpose=? AND recipient=? AND consumed_at IS NULL',[$this->clock->now(),$ctx,$purpose,$recipient]);
            $this->db->insert('email_challenges',['id'=>$id,'staff_id'=>$staff['id']??null,'registration_id'=>$registration,'purpose'=>$purpose,'recipient'=>$recipient,'code_hash'=>$this->crypto->digest($id.':'.$code),'context_hash'=>$ctx,'access_version'=>(int)($staff['access_version']??0),'epoch'=>$epoch,'payload'=>Crypto::canonical($payload),'expires_at'=>$this->clock->after(600),'created_at'=>$this->clock->now()]);
            $this->queue($recipient,$purpose,['code'=>$code,'request_id'=>$id,'expires_minutes'=>10],$staff['id']??null,$id,600);
            return $id;
        });
    }
    public function queue(string $recipient,string $purpose,array $details=[],?int $staffId=null,?string $challenge=null,int $ttl=86400):string{
        $id=Crypto::token();
        $payload=['id'=>$id,'recipient'=>$recipient,'purpose'=>$purpose,'details'=>$details,'key_version'=>1];
        $this->db->insert('email_outbox',['id'=>$id,'staff_id'=>$staffId,'challenge_id'=>$challenge,'recipient'=>$recipient,'purpose'=>$purpose,'ciphertext'=>$this->crypto->seal($payload),'next_attempt'=>$this->clock->now(),'expires_at'=>$this->clock->after($ttl),'created_at'=>$this->clock->now()]);
        return $id;
    }
    public function ownersNotice(string $event,array $details=[]):void{
        foreach($this->db->rows("SELECT id,email,role_id,is_owner,status,email_key,username,email_verified_at,security_ready_at,quarantine_until FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND security_ready_at IS NOT NULL")as $r)
            if(OwnerAccess::usable($r,$this->clock,$this->cfg))$this->queue($r['email'],'security_notice',['event'=>$event,...$details],(int)$r['id']);
    }
    public function verify(string $id,string $code,string $context,string $ip):array{
        $allowed=$this->rate->take('code:ip:'.$ip,60,3600);
        $allowed=$this->rate->take('code:context:'.$context,20,3600)&&$allowed;
        if(!$allowed)throw new Problem('INVALID_CODE','The code could not be verified. Wait or request a new one.',429);
        $result=$this->db->transaction(function()use($id,$code,$context){
            $r=$this->db->lock('SELECT * FROM email_challenges WHERE id=?',[$id]);
            if(!$r)return null;
            if(!hash_equals($r['context_hash'],$this->crypto->digest($context))||$r['consumed_at']!==null||$this->clock->expired($r['expires_at'])||(int)$r['attempts']>=5||!hash_equals($r['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH')))return null;
            $this->db->update('email_challenges',$id,['attempts'=>(int)$r['attempts']+1]);
            if(!preg_match('/^[0-9]{8}$/D',$code)||!hash_equals($r['code_hash'],$this->crypto->digest($id.':'.$code)))return null;
            if($r['staff_id']!==null){
                $u=$this->db->record('staff',(int)$r['staff_id']);
                if((int)$u['access_version']!==(int)$r['access_version'])return null;
            }
            $token=Crypto::token();
            $grant=['token_hash'=>$this->crypto->digest($token),'challenge_id'=>$id,'staff_id'=>$r['staff_id'],'registration_id'=>$r['registration_id'],'purpose'=>$r['purpose'],'recipient'=>$r['recipient'],'context_hash'=>$r['context_hash'],'access_version'=>$r['access_version'],'epoch'=>$r['epoch'],'payload'=>$r['payload'],'expires_at'=>$r['expires_at']];
            $this->db->insert('verification_grants',$grant);
            $this->db->update('email_challenges',$id,['consumed_at'=>$this->clock->now()]);
            return ['proof'=>$token,'purpose'=>$r['purpose'],'expires_at'=>$r['expires_at']];
        });
        if($result===null)throw new Problem('INVALID_CODE','The code is invalid, expired, used, or belongs to a different request.',422);
        return $result;
    }
    public function grant(string $token,string $purpose,string $context,bool $consume=false):array{
        $sql='SELECT * FROM verification_grants WHERE token_hash=?';
        $hash=$this->crypto->digest($token);
        $r=$consume?$this->db->lock($sql,[$hash]):$this->db->one($sql,[$hash]);
        Problem::require($r!==null&&$r['purpose']===$purpose&&$r['consumed_at']===null&&!$this->clock->expired($r['expires_at'])&&hash_equals($r['context_hash'],$this->crypto->digest($context))&&hash_equals($r['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH')),'INVALID_PROOF','Verification proof is not valid for this action.',403);
        if($r['staff_id']!==null){
            $u=$this->db->record('staff',(int)$r['staff_id']);
            Problem::require((int)$u['access_version']===(int)$r['access_version'],'INVALID_PROOF','Credentials changed. Request a new verification.',403);
        }
        if($consume)$this->db->update('verification_grants',(int)$r['id'],['consumed_at'=>$this->clock->now()]);
        return $r;
    }
}
