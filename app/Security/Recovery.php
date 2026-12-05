<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Config,Database,Clock,Crypto,Input,Problem,Audit};
/** Recovery never gives support staff a password-setting or impersonation endpoint. */
final class Recovery {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Crypto $crypto,private Gate $gate,private RateLimiter $rate,private MailProofs $mail,private Factors $factors,private Identity $identity,private Audit $audit) {
    }
    /** Employees may prepare owner-grade hardware without gaining owner authority. */
    public function startFactorChange(array $u,array $data,string $context,string $ip):array {
        $u=$this->gate->check($u,['owner','lead']);
        $this->identity->verifyCurrentPassword($u,(string)($data['current_password']??''),$ip);
        $owner=(int)$u['is_owner']===1;
        if($owner)$this->factors->verify($u,$data['factor']??[],$context,'factor_change',true);
        $operation=$owner?'replace_factor':'prepare_owner_hardware';
        return ['challenge_id'=>$this->mail->issue('factor_change',$u['email'],$context,$ip,$u,null,['operation'=>$operation]),'hardware_only'=>true,'minimum_keys'=>2,'message'=>$owner?'Verify your current email before changing owner hardware credentials.':'Verify your current email to prepare hardware keys. Your profile remains Lead Operator until independent owner approval.'];
    }
    public function factorEnrollment(array $u,array $data,string $context):array {
        $u=$this->gate->check($u,['owner','lead']);
        return $this->db->transaction(function()use($u,$data,$context){
            $fresh=$this->db->record('staff',(int)$u['id'],true);
            $g=$this->mail->grant((string)($data['proof']??''),'factor_change',$context,true);
            Problem::require((int)$g['staff_id']===(int)$u['id'],'PROOF','This proof belongs to another account.',403);
            Problem::require((int)$fresh['access_version']===(int)$u['access_version']&&$fresh['status']==='active','STALE_ACCOUNT','Restart verification.',409);
            $owner=(int)$fresh['is_owner']===1;
            $payload=json_decode($g['payload'],true,64,JSON_THROW_ON_ERROR);
            Problem::require(($payload['operation']??'')===($owner?'replace_factor':'prepare_owner_hardware'),'PROOF','Restart verification for the current account profile.',403);
            // Preparation preserves existing employee PINs/authenticators. No ownership flag,
            // status, or legacy role ID is changed. Existing sessions and proofs expire through
            // access_version, and the replacement session permits hardware enrollment only.
            $this->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE staff_id=? AND revoked_at IS NULL',[$this->clock->now(),$u['id']]);
            $this->db->update('staff',(int)$u['id'],['access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $fresh=$this->db->record('staff',(int)$u['id']);
            $this->audit->record((int)$u['id'],$owner?'factor.replacement_started':'owner_hardware.preparation_started','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>$owner?'Owner hardware credential enrollment started. Existing sessions were revoked.':'Hardware preparation started. Your account is still a Lead Operator; only separately approved owner governance can change that.'],(int)$u['id']);
            return [...$this->identity->restrictedSession($fresh,'factor_enrollment',$context),'user'=>Gate::publicUser($fresh),'hardware_only'=>true,'minimum_keys'=>2];
        });
    }
    public function finishFactorEnrollment(array $u):array {
        Problem::require(in_array($u['scope'],['factor_enrollment','assisted_enrollment'],true),'ENROLLMENT','Not a hardware enrollment session.',403);
        $n=(int)$this->db->one("SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified' AND hardware_eligible=1",[$u['id']])['n'];
        Problem::require($n>=2,'ENROLLMENT','Enroll two eligible hardware credentials before completing this preparation.');
        return $this->db->transaction(function()use($u){
            $fresh=$this->db->record('staff',(int)$u['id'],true);
            Problem::require($fresh['status']==='active'&&(int)$fresh['access_version']===(int)$u['access_version'],'ACCESS_REVOKED','Your access changed. Sign in again.',403);
            $this->db->update('staff',(int)$u['id'],['security_ready_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE staff_id=? AND revoked_at IS NULL',[$this->clock->now(),$u['id']]);
            $owner=(int)$fresh['is_owner']===1;
            $this->audit->record((int)$u['id'],$owner?'factor.replacement_completed':'owner_hardware.preparation_completed','staff:'.$u['id']);
            return ['message'=>$owner?'Hardware enrollment completed. Sign in with your owner password and hardware key.':'Hardware preparation completed. Sign in as Lead Operator. Ownership requires a separately witnessed proposal and two owner consents.','logout'=>true];
        });
    }
    public function revokeOwnerKey(array $u,array $d,string $context):array {
        $this->gate->owner($u);
        $id=Input::id($d['authenticator_id']??0);
        $this->factors->verify($u,$d['factor']??[],$context,'owner_key_remove');
        return $this->db->transaction(function()use($u,$d,$context,$id){
            $this->gate->owner($u,true,true);
            $g=$this->mail->grant((string)($d['proof']??''),'factor_change',$context,true);
            Problem::require((int)$g['staff_id']===(int)$u['id'],'PROOF','Wrong account.',403);
            $f=$this->db->record('authenticators',$id,true);
            Problem::require((int)$f['staff_id']===(int)$u['id']&&$f['kind']==='webauthn'&&$f['status']==='verified','FACTOR','Invalid owner key.',403);
            $n=(int)$this->db->one("SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified'",[$u['id']])['n'];
            Problem::require($n>2,'SPARE_REQUIRED','Enroll a replacement first. Two owner hardware credentials must remain.');
            $this->db->update('authenticators',$id,['status'=>'revoked']);
            $this->db->run('UPDATE staff SET access_version=access_version+1,record_version=record_version+1 WHERE id=?',[$u['id']]);
            $this->identity->revoke((int)$u['id']);
            $this->audit->record((int)$u['id'],'factor.owner_key_revoked','authenticator:'.$id);
            $this->mail->ownersNotice('Owner hardware credential removed',['staff_id'=>$u['id']]);
            return ['message'=>'Key revoked. Sign in using a remaining hardware key.','logout'=>true];
        });
    }
    public function requestAssisted(array $d,string $context,string $ip):array {
        $fake=['challenge_id'=>Crypto::token(),'message'=>'If the approved case is eligible, a code will be sent to its approved mailbox.'];
        Problem::require($this->rate->take('assisted:'.$ip,10,3600),'THROTTLED','Try again later.',429);
        $case=$this->db->one('SELECT * FROM recovery_cases WHERE id=?',[(int)($d['case_id']??0)]);
        if(!$case||$case['status']!=='approved')return $fake;
        $p=$this->db->record('approval_requests',(int)$case['approval_id']);
        $u=$this->db->record('staff',(int)$case['staff_id']);
        if($this->clock->expired($p['expires_at'])||(int)$u['is_owner'])return $fake;
        try{
            $fake['challenge_id']=$this->mail->issue('assisted_recovery',$case['new_email'],$context,$ip,$u,null,['case_id'=>(int)$case['id'],'version'=>(int)$case['record_version']]);
        }
        catch(Problem $e){
            if($e->type!=='THROTTLED')throw $e;
        }
        return $fake;
    }
    public function completeAssisted(array $d,string $context):array {
        $g=$this->mail->grant((string)($d['proof']??''),'assisted_recovery',$context);
        $payload=json_decode($g['payload'],true);
        $password=(string)($d['password']??'');
        Problem::require($password===($d['confirmation']??null),'PASSWORD','Passwords do not match.');
        $hash=$this->crypto->password($password);
        return $this->db->transaction(function()use($d,$g,$payload,$hash,$context){
            $u=$this->db->record('staff',(int)$g['staff_id'],true);
            $case=$this->db->record('recovery_cases',(int)$payload['case_id'],true);
            $p=$this->db->record('approval_requests',(int)$case['approval_id'],true);
            Problem::require(!(int)$u['is_owner']&&$case['status']==='approved'&&(int)$case['staff_id']===(int)$u['id']&&(int)$case['record_version']===(int)$payload['version']&&!$this->clock->expired($p['expires_at']),'RECOVERY','The case is expired, disputed or already used.',403);
            Problem::require($u['status']==='active','RECOVERY','Recovery cannot reactivate a disabled account.',403);
            $signers=$this->db->rows("SELECT signer_id,signer_access_version FROM approval_decisions WHERE approval_id=? AND decision='approve' ORDER BY signer_id",[$p['id']]);
            $valid=0;
            foreach($signers as $signed){
                $owner=$this->db->record('staff',(int)$signed['signer_id'],true);
                if((int)$owner['is_owner']===1&&$owner['status']==='active'&&$owner['security_ready_at']!==null&&(int)$owner['access_version']===(int)$signed['signer_access_version']&&($owner['quarantine_until']===null||$this->clock->expired($owner['quarantine_until'])))$valid++;
            }
            Problem::require($valid>=2,'RECOVERY','The independent owner approvals changed. A new recovery case is required.',403);
            $this->mail->grant((string)$d['proof'],'assisted_recovery',$context,true);
            $this->db->update('staff',(int)$u['id'],['email'=>$case['new_email'],'email_key'=>strtolower($case['new_email']),'email_verified_at'=>$this->clock->now(),'password_hash'=>$hash,'security_ready_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->db->run("UPDATE authenticators SET status='revoked' WHERE staff_id=?",[$u['id']]);
            $this->db->run('UPDATE recovery_codes SET consumed_at=? WHERE staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$u['id']]);
            $this->identity->revoke((int)$u['id']);
            $this->db->update('recovery_cases',(int)$case['id'],['status'=>'consumed','record_version'=>(int)$case['record_version']+1]);
            $this->audit->record((int)$u['id'],'assisted_recovery.credentials_changed','case:'.$case['id']);
            $this->mail->ownersNotice('Assisted employee recovery completed',['case_id'=>$case['id']]);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your approved recovery changed your credentials. Report any dispute to the owners.']);
            $fresh=$this->db->record('staff',(int)$u['id']);
            return ['logout'=>true,'message'=>'Recovery completed. Sign in with your new password, then verify email to set a new personal PIN.'];
        });
    }
    public function dispute(array $actor,array $d):array {
        $this->gate->owner($actor);
        $id=Input::id($d['case_id']??0);
        return $this->db->transaction(function()use($actor,$id){
            $this->gate->owner($actor,true,true);
            $c=$this->db->record('recovery_cases',$id,true);
            Problem::require($c['status']!=='consumed','RECOVERY','The case was already consumed; quarantine the affected non-owner account immediately.',409);
            $this->db->update('recovery_cases',$id,['status'=>'disputed','record_version'=>(int)$c['record_version']+1]);
            $this->audit->record((int)$actor['id'],'recovery.disputed','case:'.$id);
            $this->mail->ownersNotice('Assisted recovery disputed',['case_id'=>$id]);
            return ['message'=>'Case frozen.'];
        });
    }
    public function clearQuarantine(array $actor,array $d):array {
        $this->gate->owner($actor);
        $id=Input::id($d['staff_id']??0);
        return $this->db->transaction(function()use($actor,$id){
            $this->gate->owner($actor,true,true);
            $u=$this->db->record('staff',$id,true);
            $this->db->update('staff',$id,['quarantine_until'=>null,'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1]);
            $this->identity->revoke($id);
            $this->audit->record((int)$actor['id'],'quarantine.cleared','staff:'.$id);
            return ['message'=>'Temporary quarantine cleared. Permanent inactive status, if any, was not changed.'];
        });
    }
}
