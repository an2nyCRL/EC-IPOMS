<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem,Audit};
final class Governance {
    public const ACTIONS=['order.edit','order.cancel','payment.edit','payment.refund','payment.tender','discount.identity','inventory.adjust','catalog.menu','catalog.discount','catalog.mapping','catalog.portion','day.close','penalty.void','account.change','administrator.invite','owner.invite','owner.promote','owner.retire','assisted.recovery'];
    private const RETIRED_ACCOUNT_ACTIONS=['account.change','administrator.invite','owner.invite','owner.promote','owner.retire','assisted.recovery'];
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Factors $factors,private MailProofs $mail,private Identity $identity,private Audit $audit){
    }
    private function singleOwnerCorrection(array $proposal,array $signer):bool {
        return (int)$signer['is_owner']===1&&(int)$proposal['quorum']===1
            &&in_array($proposal['action'],['order.edit','order.cancel','day.close'],true)
            &&(int)$this->db->one("SELECT COUNT(*) AS n FROM staff WHERE is_owner=1 AND status='active' AND security_ready_at IS NOT NULL")['n']===1;
    }
    public function propose(array $actor,array $data):array{
        $action=Input::choice($data['action']??'',self::ACTIONS);
        Problem::require(!in_array($action,self::RETIRED_ACCOUNT_ACTIONS,true),'WORKFLOW_UPDATED','Manage ownership in Staff access → Owners. Use Staff access for employees or email links for account recovery.',410);
        Problem::require($action!=='payment.refund','REFUNDS_DEFERRED','New refunds are deferred in this release. Historical payment records are retained.',409);
        $routine=in_array($action,['order.edit','order.cancel','day.close','discount.identity'],true);
        $actor=$this->gate->check($actor,['administrator','cashier','lead','owner'],true,false,$routine);
        Problem::require(($actor['scope']??'normal')!=='pos'||in_array($action,['order.edit','order.cancel','day.close','discount.identity'],true),'BACKOFFICE_REQUIRED','Use Back Office for this approval request.',403);
        $target=Input::integer($data['target_id']??0,0);
        $version=Input::integer($data['target_version']??0,0);
        $payload=$data['payload']??[];
        Problem::require(is_array($payload)&&!array_is_list($payload),'APPROVAL','Use a structured proposal.');
        $reason=Input::text($data['reason']??'',255);
        $roles=match($action){
            'order.edit','order.cancel','discount.identity'=>['owner','lead','cashier'],
            'day.close'=>['owner','lead'],default=>['owner']
        }
        ;
        $this->gate->check($actor,$roles,true,false,$routine);
        $security=in_array($action,['account.change','administrator.invite','owner.invite','owner.promote','owner.retire','assisted.recovery'],true);
        if(in_array($action,['account.change','owner.promote','owner.retire','assisted.recovery'],true)){
            $u=$this->db->record('staff',$target);
            Input::version($u,$version);
            Problem::require($target!==(int)$actor['id'],'SELF_APPROVAL','You cannot submit a privileged change to yourself.',403);
            if($action==='account.change'){
                Input::exactKeys($payload,['role_id','status']);
                Problem::require((int)($payload['role_id']??3)===3,'PROFILE','Ordinary accounts use Lead Operator. Use protected owner promotion for ownership.',403);
                $payload['role_id']=3;
                Input::choice($payload['status']??'',['active','inactive']);
                Problem::require((int)$u['is_owner']===0,'OWNER_PROTECTED','Use the protected ownership ceremony.',403);
            }
            if($action==='assisted.recovery'){
                Input::exactKeys($payload,['new_email','evidence']);
                $payload['new_email']=Input::email($payload['new_email']??'');
                Input::text($payload['evidence']??'',255);
                Problem::require((int)$u['is_owner']===0,'OWNER_PROTECTED','Owner recovery requires the offline ownership procedure.',403);
            }
        }
        if(in_array($action,['administrator.invite','owner.invite'],true)){
            Input::exactKeys($payload,['email']);
            $payload['email']=Input::email($payload['email']??'');
        }
        $canonical=Crypto::canonical($payload);
        return $this->db->transaction(function()use($actor,$action,$target,$version,$canonical,$security,$reason,$routine){
            $this->gate->check($actor,['administrator','cashier','lead','owner'],true,true,$routine);
            $id=$this->db->insert('approval_requests',['requested_by'=>$actor['id'],'action'=>$action,'target_id'=>$target,'target_version'=>$version,'payload'=>$canonical,'payload_hash'=>hash('sha256',$canonical),'reason'=>$reason,'quorum'=>$security?2:1,'owner_only'=>1,'not_before'=>$this->clock->after($action==='assisted.recovery'?86400:0),'expires_at'=>$this->clock->after($action==='assisted.recovery'?172800:600),'created_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'approval.proposed','approval:'.$id,['action'=>$action,'target_id'=>$target,'payload_hash'=>hash('sha256',$canonical)]);
            $this->mail->ownersNotice('Approval requested',['approval_id'=>$id,'action'=>$action]);
            if($action==='assisted.recovery'){
                $targetUser=$this->db->record('staff',$target);
                $notification=$this->mail->queue($targetUser['email'],'security_notice',['event'=>'Assisted account recovery was requested. Changes remain blocked until at least 24 hours after this notice is accepted by the mail service. Contact either business owner to dispute this before any credential change.','approval_id'=>$id],$target);
                $this->db->update('approval_requests',$id,['notification_id'=>$notification]);
            }
            return $this->db->record('approval_requests',$id);
        });
    }
    public function decide(array $actor,int $id,string $decision,array $proof,string $context):array{
        $this->gate->owner($actor,true);
        Input::choice($decision,['approve','reject']);
        $p=$this->db->record('approval_requests',$id);
        Problem::require(!in_array($p['action'],self::RETIRED_ACCOUNT_ACTIONS,true),'WORKFLOW_UPDATED','This older account proposal is retained for history. Manage ownership in Staff access → Owners. Use Staff access for employees or email links for account recovery.',410);
        Problem::require($p['action']!=='payment.refund','REFUNDS_DEFERRED','Refund requests are read-only in this release.',409);
        if($p['action']==='discount.identity'&&$decision==='approve')Problem::require(($proof['identity_review_confirmed']??false)===true,
            'DISCOUNT_REVIEW_CONFIRMATION','Independently inspect the holder and accepted evidence, resolve the recorded concern, and explicitly confirm that review before approval.');
        // Routine approvals use the freshly confirmed password. Ownership changes
        // retain the independent hardware ceremony used by existing installations.
        if((int)$p['quorum']===2)$this->factors->verify($actor,$proof,$context,'approval:'.$id.':'.$p['payload_hash']);
        return $this->db->transaction(function()use($actor,$id,$decision){
            $signer=$this->gate->owner($actor,false,true);
            $p=$this->db->record('approval_requests',$id,true);
            Problem::require($p['status']==='pending'&&!$this->clock->expired($p['expires_at']),'APPROVAL','Approval is no longer pending.',409);
            $security=(int)$p['quorum']===2;
            Problem::require(((int)$p['owner_only']===0)||(int)$signer['is_owner']===1,'FORBIDDEN','Owner consent is required.',403);
            if(!$security)Problem::require((int)$p['requested_by']!==(int)$signer['id']||$this->singleOwnerCorrection($p,$signer),'SELF_APPROVAL','A different supervisor must approve.',403);
            if($security&&in_array($p['action'],['account.change','owner.promote','owner.retire','assisted.recovery'],true))Problem::require((int)$p['target_id']!==(int)$signer['id'],'SELF_APPROVAL','The target cannot authorize this change.',403);
            Problem::require(!$this->db->one('SELECT id FROM approval_decisions WHERE approval_id=? AND signer_id=?',[$id,$signer['id']]),'ALREADY_SIGNED','You already decided this proposal.',409);
            $this->db->insert('approval_decisions',['approval_id'=>$id,'signer_id'=>$signer['id'],'signer_access_version'=>$signer['access_version'],'decision'=>$decision,'created_at'=>$this->clock->now()]);
            if($decision==='reject')$this->db->update('approval_requests',$id,['status'=>'rejected']);
            $this->audit->record((int)$signer['id'],'approval.'.$decision,'approval:'.$id,['payload_hash'=>$p['payload_hash'],'single_owner_correction'=>(int)$p['requested_by']===(int)$signer['id']&&$this->singleOwnerCorrection($p,$signer),
                ...($p['action']==='discount.identity'&&$decision==='approve'?['identity_review_confirmed'=>true]:[])]);
            return ['message'=>'Decision recorded. The authorized requester executes the unchanged proposal.'];
        });
    }
    public function consume(array $actor,int $id,string $action,int $target,int $version,array $payload):array{
        Problem::require(!in_array($action,self::RETIRED_ACCOUNT_ACTIONS,true),'WORKFLOW_UPDATED','This older account proposal is retained for history. Manage ownership in Staff access → Owners. Use Staff access for employees or email links for account recovery.',410);
        Problem::require($action!=='payment.refund','REFUNDS_DEFERRED','New refunds are deferred in this release.',409);
        $p=$this->db->record('approval_requests',$id,true);
        Problem::require($p['status']==='pending'&&!$this->clock->expired($p['expires_at'])&&strtotime($p['not_before'].' UTC')<=$this->clock->timestamp()&&$p['action']===$action&&(int)$p['target_id']===$target&&(int)$p['target_version']===$version&&(int)$p['requested_by']===(int)$actor['id']&&hash_equals($p['payload_hash'],hash('sha256',Crypto::canonical($payload))),'APPROVAL','Missing, expired, changed or already-used approval.',403);
        if($action==='assisted.recovery'){
            $notice=$p['notification_id']?$this->db->one('SELECT accepted_at,status FROM email_outbox WHERE id=?',[$p['notification_id']]):null;
            Problem::require($notice&&$notice['status']==='accepted'&&$notice['accepted_at']!==null&&strtotime($notice['accepted_at'].' UTC')+86400<=$this->clock->timestamp(),'RECOVERY_HOLD','The original-mailbox notification must be accepted by the mail service, then remain on hold for 24 hours.',403);
        }
        $signers=$this->db->rows("SELECT s.*,d.signer_access_version FROM approval_decisions d JOIN staff s ON s.id=d.signer_id WHERE d.approval_id=? AND d.decision='approve' ORDER BY s.id",[$id]);
        $valid=0;
        foreach($signers as $s){
            $recordedVersion=$s['signer_access_version'];
            $s=$this->db->record('staff',(int)$s['id'],true);
            $s['signer_access_version']=$recordedVersion;
            if($s['status']!=='active'||$s['security_ready_at']===null||(int)$s['access_version']!==(int)$s['signer_access_version']||($s['quarantine_until']!==null&&!$this->clock->expired($s['quarantine_until'])))continue;
            if((int)$p['owner_only']===1&&(int)$s['is_owner']!==1)continue;
            if((int)$p['quorum']===1&&(int)$s['id']===(int)$actor['id']&&!$this->singleOwnerCorrection($p,$s))continue;
            $valid++;
        }
        Problem::require($valid>=(int)$p['quorum'],'APPROVAL','Independent authorization is incomplete or was revoked.',403);
        $this->db->update('approval_requests',$id,['status'=>'consumed','consumed_at'=>$this->clock->now()]);
        return $p;
    }
    public function list(array $actor, array $filters = []): array {
        $current = $this->gate->check($actor, ['administrator','cashier','lead','owner'],false,false,true);
        $view = Input::choice($filters['view'] ?? 'active', ['active','history','all']);
        $where = []; $params = [];
        if ((int)$current['is_owner']!==1 || ($actor['scope']??'normal')==='pos') { $where[] = 'a.requested_by=?'; $params[] = $actor['id']; }
        if ((int)$current['is_owner']!==1 || ($actor['scope']??'normal')==='pos') $where[]="a.action IN ('order.edit','order.cancel','day.close','discount.identity')";
        if ($view === 'active') { $where[] = "a.status='pending' AND a.expires_at>?"; $params[] = $this->clock->now(); }
        if ($view === 'history') { $where[] = "(a.status<>'pending' OR a.expires_at<=?)"; $params[] = $this->clock->now(); }
        $result = \Eclissi\Core\Page::query($this->db, 'a.*,s.full_name AS requester',
            'FROM approval_requests a JOIN staff s ON s.id=a.requested_by', implode(' AND ', $where), $params, $view === 'active' ? 'a.id ASC' : 'a.id DESC', $filters);
        foreach ($result['items'] as &$r) {
            $signers = $this->db->rows('SELECT d.signer_id,d.signer_access_version,s.full_name,s.access_version,s.is_owner,s.status,s.security_ready_at,s.quarantine_until,s.role_id,d.decision,d.created_at FROM approval_decisions d JOIN staff s ON s.id=d.signer_id WHERE d.approval_id=?', [$r['id']]);
            $valid = 0; $already = false;
            foreach ($signers as $s) {
                if ((int)$s['signer_id'] === (int)$actor['id']) $already = true;
                if ($s['decision'] !== 'approve' || $s['status'] !== 'active' || !$s['security_ready_at'] || (int)$s['access_version'] !== (int)$s['signer_access_version'] || ($s['quarantine_until'] && !$this->clock->expired($s['quarantine_until']))) continue;
                if ((int)$s['is_owner']!==1) continue;
                if ((int)$r['owner_only'] && !(int)$s['is_owner']) continue;
                if ((int)$r['quorum'] === 2 && in_array($r['action'], ['account.change','owner.promote','owner.retire','assisted.recovery'], true) && (int)$s['signer_id'] === (int)$r['target_id']) continue;
                if ((int)$r['quorum'] === 1 && (int)$s['signer_id'] === (int)$r['requested_by']&&!$this->singleOwnerCorrection($r,$s)) continue;
                $valid++;
            }
            $pending = $r['status'] === 'pending' && !$this->clock->expired($r['expires_at']);
            $security = (int)$r['quorum'] === 2;
            $ownerRequired = (int)$r['owner_only'] === 1;
            $targetForbidden = $security && in_array($r['action'], ['account.change','owner.promote','owner.retire','assisted.recovery'], true) && (int)$r['target_id'] === (int)$actor['id'];
            $eligibleSigner = (int)$current['is_owner']===1 && (!$ownerRequired || (int)$current['is_owner'] === 1);
            $canDecide = ($actor['scope']??'normal')!=='pos' && $pending && !$already && !$targetForbidden && $eligibleSigner && ($security || (int)$r['requested_by'] !== (int)$actor['id']||$this->singleOwnerCorrection($r,$current));
            $holdDone = strtotime($r['not_before'].' UTC') <= $this->clock->timestamp();
            if ($r['action'] === 'assisted.recovery') {
                $notice = $r['notification_id'] ? $this->db->one('SELECT status,accepted_at FROM email_outbox WHERE id=?', [$r['notification_id']]) : null;
                $holdDone = $holdDone && $notice && $notice['status'] === 'accepted' && $notice['accepted_at'] && strtotime($notice['accepted_at'].' UTC') + 86400 <= $this->clock->timestamp();
            }
            $deferred = $r['action']==='payment.refund';
            if($deferred){$pending=false;$canDecide=false;$r['refund_deferred']=true;}
            $r['decisions'] = array_map(static fn($s) => array_intersect_key($s, array_flip(['signer_id','full_name','decision','created_at'])), $signers);
            $r['effective_status'] = $deferred ? 'deferred' : ($r['status'] === 'pending' && !$pending ? 'expired' : $r['status']);
            $r['valid_consents'] = $valid;
            $r['can_decide'] = (bool)$canDecide;
            $r['can_execute'] = (bool)($pending && $holdDone && (int)$r['requested_by'] === (int)$actor['id'] && $valid >= (int)$r['quorum']);
            $r['execution_note'] = $deferred ? 'Refund feature deferred; retained for history' : (!$pending ? 'Closed or expired' : (!$holdDone ? 'Notification hold is not complete' : ($valid < (int)$r['quorum'] ? 'Waiting for independent approval' : ((int)$r['requested_by'] !== (int)$actor['id'] ? 'Only the original requester may execute' : 'Ready; permissions and record version are rechecked on execution'))));
            if(in_array($r['action'],self::RETIRED_ACCOUNT_ACTIONS,true)){
                $r['workflow_updated']=true;$r['can_decide']=false;$r['can_execute']=false;
                $r['execution_note']='Retained for history. Manage ownership in Staff access → Owners. Use Staff access for employees or email links for account recovery.';
            }
        }
        return $result;
    }
    public function executeAccount(array $actor,int $id):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $proposal=$this->db->record('approval_requests',$id);
        $action=$proposal['action'];
        Problem::require(!in_array($action,self::RETIRED_ACCOUNT_ACTIONS,true),'WORKFLOW_UPDATED','Manage ownership in Staff access → Owners. Use Staff access for employees or email links for account recovery.',410);
        Problem::require(in_array($action,['account.change','administrator.invite','owner.invite','owner.promote','owner.retire','assisted.recovery'],true),'APPROVAL','Use the owning module to execute this business proposal.');
        return $this->db->transaction(function()use($actor,$id,$action){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $p=$this->db->record('approval_requests',$id,true);
            $v=json_decode($p['payload'],true);
            $this->consume($actor,$id,$action,(int)$p['target_id'],(int)$p['target_version'],$v);
            if(in_array($action,['administrator.invite','owner.invite'],true))return $this->identity->createInvitation($v['email'],1,true,(int)$actor['id']);
            $u=$this->db->record('staff',(int)$p['target_id'],true);
            Input::version($u,$p['target_version']);
            $update=['access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()];
            if($action==='account.change'){
                Problem::require((int)$u['is_owner']===0,'OWNER_PROTECTED','Owners are protected.',403);
                $update['role_id']=3;
                Problem::require((int)$v['role_id']===3,'PROFILE','Only the ordinary Lead Operator profile is permitted here.',403);
                $update['status']=Input::choice($v['status'],['active','inactive']);
                if($update['status']==='active')Problem::require($u['security_ready_at']!==null&&$u['email_verified_at']!==null,'ENROLLMENT','Enrollment is incomplete.');
            }
            if($action==='owner.promote'){
                Problem::require((int)$u['is_owner']===0&&$u['status']==='active','OWNER','Target is not eligible.');
                $n=(int)$this->db->one("SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified' AND hardware_eligible=1",[$u['id']])['n'];
                Problem::require($n>=2,'OWNER','A primary and spare hardware credential must be enrolled and independently witnessed.');
                // Witness record and exact credential digests are approved, not a user-supplied owner boolean.
                Input::text($v['hardware_evidence']??'',255);
                $hashes=array_column($this->db->rows("SELECT credential_hash FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified' ORDER BY credential_hash",[$u['id']]),'credential_hash');
                Problem::require(($v['credential_hashes']??[])===$hashes,'OWNER','Hardware credential set changed.');
                $update['is_owner']=1;
                $update['role_id']=1;
            }
            if($action==='owner.retire'){
                $state=$this->db->lock('SELECT * FROM system_state WHERE id=1');
                $count=(int)$this->db->one("SELECT COUNT(*) AS n FROM staff WHERE is_owner=1 AND status='active' AND security_ready_at IS NOT NULL")['n'];
                Problem::require((int)$u['is_owner']===1&&$count>2,'LAST_OWNERS','At least two independently enrolled owners must remain.');
                $update['is_owner']=0;
                $update['status']='inactive';
            }
            if($action==='assisted.recovery'){
                Problem::require((int)$u['is_owner']===0,'OWNER_PROTECTED','Owner recovery is offline.',403);
                $case=$this->db->insert('recovery_cases',['staff_id'=>$u['id'],'approval_id'=>$id,'new_email'=>$v['new_email'],'status'=>'approved','created_at'=>$this->clock->now()]);
                $this->mail->queue($v['new_email'],'security_notice',['event'=>'Assisted recovery approved after the notification hold. Use the known local EC-IPOMS application.','case_id'=>$case]);
                $this->mail->queue($u['email'],'security_notice',['event'=>'Assisted recovery approved. Contact the owners immediately if unexpected.','case_id'=>$case],(int)$u['id']);
                $this->audit->record((int)$actor['id'],'recovery.authorized','recovery:'.$case);
                return ['message'=>'Recovery authorized. The staff member must verify the new mailbox and choose their own credentials.','case_id'=>$case];
            }
            $this->db->update('staff',(int)$u['id'],$update);
            $this->identity->revoke((int)$u['id']);
            $this->audit->record((int)$actor['id'],$action,'staff:'.$u['id'],['approval_id'=>$id]);
            $this->mail->ownersNotice('Governance change completed',['action'=>$action,'staff_id'=>$u['id']]);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your access was changed through independent owner approval.'],(int)$u['id']);
            return ['message'=>'Approved account change completed.'];
        });
    }
    public function quarantine(array $actor,array $data):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $id=Input::id($data['staff_id']??0);
        $reason=Input::text($data['reason']??'',255);
        return $this->db->transaction(function()use($actor,$id,$reason){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $u=$this->db->record('staff',$id,true);
            Problem::require((int)$u['is_owner']===0&&$id!==(int)$actor['id'],'OWNER_PROTECTED','Cannot quarantine an owner or yourself.',403);
            $n=$this->db->one('SELECT COUNT(*) AS n FROM incident_holds WHERE created_by=? AND created_at>?',[$actor['id'],$this->clock->after(-1800)]);
            $repeat=$this->db->one('SELECT id FROM incident_holds WHERE created_by=? AND staff_id=? AND created_at>?',[$actor['id'],$id,$this->clock->after(-86400)]);
            Problem::require((int)$n['n']<3&&!$repeat&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'SUSPENSION_LIMIT','Owner review is required; quarantine cannot be repeatedly extended.',403);
            $this->db->insert('incident_holds',['staff_id'=>$id,'created_by'=>$actor['id'],'reason'=>$reason,'expires_at'=>$this->clock->after(1800),'created_at'=>$this->clock->now()]);
            $this->db->update('staff',$id,['quarantine_until'=>$this->clock->after(1800),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1]);
            $this->identity->revoke($id);
            $this->mail->ownersNotice('Temporary account quarantine',['staff_id'=>$id,'actor_id'=>$actor['id']]);
            $this->audit->record((int)$actor['id'],'staff.quarantined','staff:'.$id,['reason'=>$reason]);
            return ['message'=>'Account held for 30 minutes; owners have been notified.'];
        });
    }
    public function custodyCandidate(array $actor,int $id):array {
        $this->gate->owner($actor);
        $u=$this->gate->user($id);
        $keys=$this->db->rows("SELECT credential_hash,aaguid,label,hardware_eligible FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified' ORDER BY credential_hash",[$id]);
        return ['user'=>Gate::publicUser($u),'keys'=>$keys];
    }
    public function securityOverview(array $actor,array $filters=[]):array{
        $this->gate->owner($actor,false);
        $audit=\Eclissi\Core\Page::query($this->db,'id,actor_id,action,target,payload,event_hash,created_at','FROM audit_events','',[],'id DESC',$filters);
        return ['audit_page'=>$audit,'audit'=>$audit['items'],'mail'=>$this->db->rows('SELECT purpose,status,COUNT(*) AS count FROM email_outbox GROUP BY purpose,status'),'state'=>$this->db->one('SELECT audit_sequence,last_export_at,bootstrap_complete FROM system_state WHERE id=1'),'holds'=>$this->db->rows('SELECT * FROM incident_holds ORDER BY id DESC LIMIT 30')];
    }
}
