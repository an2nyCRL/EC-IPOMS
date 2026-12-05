<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Problem,Input,Audit};
final class Factors {
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,private Clock $clock,private RateLimiter $rate,private FactorProvider $provider,private Audit $audit){
    }
    public function beginTotp(array $u):array{
        Problem::require(!in_array($u['scope']??'',['factor_enrollment','assisted_enrollment'],true),'FACTOR','This optional preparation accepts eligible hardware keys only.',403);
        Problem::require((int)$u['is_owner']===0,'FACTOR','Owners must use hardware credentials.',403);
        $existing=$this->db->one("SELECT id FROM authenticators WHERE staff_id=? AND kind='totp' AND status='verified'",[$u['id']]);
        Problem::require($existing===null,'FACTOR','Use the factor-replacement procedure for an existing authenticator.',409);
        $secret=$this->provider->totpSecret();
        $id=$this->db->transaction(function()use($u,$secret){
            $this->db->run("UPDATE authenticators SET status='revoked' WHERE staff_id=? AND kind='totp' AND status='pending'",[$u['id']]);
            return $this->db->insert('authenticators',['staff_id'=>$u['id'],'kind'=>'totp','label'=>'Authenticator application','secret_ciphertext'=>$this->crypto->encrypt($secret,'totp:'.$u['id']),'created_at'=>$this->clock->now()]);
        });
        return ['authenticator_id'=>$id,'secret'=>$secret,'uri'=>$this->provider->totpUri($secret,$u['email'])];
    }
    public function confirmTotp(array $u,int $id,string $code):array{
        Problem::require(!in_array($u['scope']??'',['factor_enrollment','assisted_enrollment'],true),'FACTOR','This optional preparation accepts eligible hardware keys only.',403);
        Problem::require($this->rate->take('mfa-enroll:'.$u['id'],10,300),'THROTTLED','Wait before trying another code.',429);
        return $this->db->transaction(function()use($u,$id,$code){
            $r=$this->db->record('authenticators',$id,true);
            Problem::require((int)$r['staff_id']===(int)$u['id']&&$r['status']==='pending'&&$r['kind']==='totp'&&(int)$u['is_owner']===0,'FACTOR','Invalid enrollment.',403);
            $step=$this->provider->totpStep($this->crypto->decrypt($r['secret_ciphertext'],'totp:'.$u['id']),$code,$this->clock->timestamp(),-1);
            Problem::require($step!==null,'FACTOR','The authenticator code is incorrect.',403);
            $this->db->update('authenticators',$id,['status'=>'verified','verified_at'=>$this->clock->now(),'last_step'=>$step]);
            $codes=$this->recoveryCodes((int)$u['id']);
            $this->audit->record((int)$u['id'],'factor.enrolled','staff:'.$u['id'],['kind'=>'totp']);
            return ['verified'=>true,'recovery_codes'=>$codes];
        });
    }
    private function recoveryCodes(int $staff):array{
        $this->db->run('UPDATE recovery_codes SET consumed_at=? WHERE staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$staff]);
        $out=[];
        for($i=0;$i<10;$i++){
            $t=Crypto::token(20);
            $this->db->insert('recovery_codes',['staff_id'=>$staff,'code_hash'=>$this->crypto->digest('recovery:'.$t),'created_at'=>$this->clock->now()]);
            $out[]=$t;
        }
        return $out;
    }
    public function webOptions(array $u,string $context,string $kind,string $purpose):array{
        $sources=array_column($this->db->rows("SELECT source_json FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified'",[$u['id']]),'source_json');
        $options=$kind==='create'?$this->provider->creationOptions($u,$sources):$this->provider->requestOptions($u,$sources);
        $id=Crypto::token();
        $this->db->insert('webauthn_challenges',['id'=>$id,'staff_id'=>$u['id'],'kind'=>$kind,'purpose'=>$purpose,'context_hash'=>$this->crypto->digest($context),'options_json'=>json_encode($options,JSON_THROW_ON_ERROR),'access_version'=>$u['access_version'],'expires_at'=>$this->clock->after(300)]);
        return ['challenge_id'=>$id,'publicKey'=>$options];
    }
    public function confirmWeb(array $u,string $context,string $id,array $credential,string $label='Hardware key'):void{
        Problem::require($this->rate->take('mfa-enroll:'.$u['id'],10,300),'THROTTLED','Wait before trying again.',429);
        $this->db->transaction(function()use($u,$context,$id,$credential,$label){
            $ch=$this->challenge($u,$context,$id,'create','enroll');
            $data=$this->provider->verifyCreation($u,json_decode($ch['options_json'],true),$credential);
            $this->db->insert('authenticators',['staff_id'=>$u['id'],'kind'=>'webauthn','label'=>Input::text($label,100),...$data,'status'=>'verified','created_at'=>$this->clock->now(),'verified_at'=>$this->clock->now()]);
            $this->db->update('webauthn_challenges',$id,['used_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'factor.enrolled','staff:'.$u['id'],['kind'=>'webauthn','credential_hash'=>$data['credential_hash']]);
        });
    }
    private function challenge(array $u,string $context,string $id,string $kind,string $purpose):array{
        $r=$this->db->lock('SELECT * FROM webauthn_challenges WHERE id=?',[$id]);
        Problem::require($r!==null&&(int)$r['staff_id']===(int)$u['id']&&(int)$r['access_version']===(int)$u['access_version']&&$r['used_at']===null&&!$this->clock->expired($r['expires_at'])&&$r['kind']===$kind&&$r['purpose']===$purpose&&hash_equals($r['context_hash'],$this->crypto->digest($context)),'FACTOR','Invalid or expired authenticator challenge.',403);
        return $r;
    }
    /** Verification consumes a TOTP time step / WebAuthn ceremony even if a later business mutation fails. */
    public function verify(array $u,array $proof,string $context,string $purpose,bool $allowRecovery=false):void{
        Problem::require($this->rate->take('mfa:'.$u['id'],10,300),'THROTTLED','Too many authenticator attempts. Wait five minutes.',429);
        $ok=$this->db->transaction(function()use($u,$proof,$context,$purpose,$allowRecovery){
            if(isset($proof['recovery_code'])&&$allowRecovery&&(int)$u['is_owner']===0){
                $r=$this->db->lock('SELECT * FROM recovery_codes WHERE staff_id=? AND code_hash=? AND consumed_at IS NULL',[$u['id'],$this->crypto->digest('recovery:'.(string)$proof['recovery_code'])]);
                if(!$r)return false;
                $this->db->update('recovery_codes',(int)$r['id'],['consumed_at'=>$this->clock->now()]);
                return true;
            }
            if(isset($proof['code'])&&(int)$u['is_owner']===0){
                $r=$this->db->lock("SELECT * FROM authenticators WHERE staff_id=? AND kind='totp' AND status='verified'",[$u['id']]);
                if(!$r)return false;
                $step=$this->provider->totpStep($this->crypto->decrypt($r['secret_ciphertext'],'totp:'.$u['id']),(string)$proof['code'],$this->clock->timestamp(),(int)$r['last_step']);
                if($step===null)return false;
                $this->db->update('authenticators',(int)$r['id'],['last_step'=>$step]);
                return true;
            }
            if(isset($proof['credential'],$proof['challenge_id'])&&is_array($proof['credential'])){
                $ch=$this->challenge($u,$context,(string)$proof['challenge_id'],'get',$purpose);
                $c=$proof['credential'];
                $raw=base64_decode(strtr($c['rawId']??'','-_','+/'),true);
                $r=$this->db->lock("SELECT * FROM authenticators WHERE staff_id=? AND credential_hash=? AND status='verified'",[$u['id'],hash('sha256',$raw?:'')]);
                if(!$r||((int)$u['is_owner']===1&&(int)$r['hardware_eligible']!==1))return false;
                try{
                    $new=$this->provider->verifyAssertion($u,json_decode($ch['options_json'],true),$c,$r['source_json']);
                }
                catch(\Throwable){
                    return false;
                }
                $this->db->update('authenticators',(int)$r['id'],['source_json'=>$new]);
                $this->db->update('webauthn_challenges',(string)$proof['challenge_id'],['used_at'=>$this->clock->now()]);
                return true;
            }
            return false;
        });
        if(!$ok){
            $this->audit->record((int)$u['id'],'factor.denied','staff:'.$u['id'],['purpose'=>$purpose]);
            throw new Problem('FACTOR','Invalid, expired or already-used authenticator proof.',403);
        }
    }
    public function ready(array $u):bool{
        $n=(int)($this->db->one("SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=? AND status='verified'".((int)$u['is_owner']===1?" AND kind='webauthn' AND hardware_eligible=1":''),[$u['id']])['n']??0);
        return $n>=((int)$u['is_owner']===1?2:1);
    }
    public function list(array $u):array{
        return $this->db->rows('SELECT id,kind,label,status,aaguid,created_at,verified_at FROM authenticators WHERE staff_id=? ORDER BY id',[$u['id']]);
    }
}
