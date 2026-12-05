<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem,Audit};

/** One cafe, multiple accountable owners; no bootstrap reset or identity replacement. */
final class OwnerAccess {
    private const EMPLOYEE_ROLES=['lead','cashier','kitchen','inventory','inventory_viewer'];
    private const LIST_LIMIT=100;
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,private Clock $clock,private Gate $gate,private RateLimiter $rate,private MailProofs $mail,private Identity $identity,private Audit $audit) {}

    public static function usable(array $u,Clock $clock,Config $cfg):bool {
        return $u['status']==='active'&&$u['email_verified_at']!==null&&$u['security_ready_at']!==null
            &&($u['quarantine_until']===null||$clock->expired($u['quarantine_until']))
            &&(!DemoOwner::synthetic($u)||DemoOwner::account($cfg,$u));
    }
    private static function invalid():never {
        throw new Problem('INVALID_LINK','This owner invitation is invalid, expired, or no longer authorized. Ask a Business Owner for a new invitation.',422,['purpose'=>'owner_invite']);
    }
    /** Shared by link inspection, acceptance, and the mail worker before delivery. */
    public static function invitationForLink(Database $db,Config $cfg,Clock $clock,array $link,bool $lock=false):array {
        if(($link['purpose']??'')!=='owner_invite'||$link['consumed_at']!==null||$clock->expired($link['expires_at'])||!hash_equals($link['epoch'],$cfg->get('DEPLOYMENT_EPOCH')))self::invalid();
        $payload=json_decode($link['payload'],true);
        $sql='SELECT id,email_key,invited_by,inviter_access_version,existing_staff_id,recipient_access_version,link_id,status,expires_at FROM owner_invitations WHERE id=?';$id=(int)($payload['owner_invitation_id']??0);
        $inv=$lock?$db->lock($sql,[$id]):$db->one($sql,[$id]);
        if(!$inv||$inv['status']!=='pending'||(int)$inv['link_id']!==(int)$link['id']||$clock->expired($inv['expires_at'])||!hash_equals($inv['email_key'],strtolower($link['recipient'])))self::invalid();
        // The separate mail principal can validate authority without reading passwords.
        $sql='SELECT id,role_id,is_owner,status,email_key,username,email_verified_at,security_ready_at,quarantine_until,access_version FROM staff WHERE id=?';
        $by=$lock?$db->lock($sql,[$inv['invited_by']]):$db->one($sql,[$inv['invited_by']]);
        if(!$by||(int)$by['is_owner']!==1||!self::usable($by,$clock,$cfg)||(int)$by['access_version']!==(int)$inv['inviter_access_version'])self::invalid();
        $recipient=null;
        if($inv['existing_staff_id']!==null){
            $recipient=$lock?$db->lock($sql,[$inv['existing_staff_id']]):$db->one($sql,[$inv['existing_staff_id']]);
            if(!$recipient||(int)$recipient['is_owner']!==0||!self::usable($recipient,$clock,$cfg)
                ||(int)$recipient['id']!==(int)$link['staff_id']||(int)$recipient['access_version']!==(int)$inv['recipient_access_version']
                ||(int)$recipient['access_version']!==(int)$link['access_version']||!hash_equals($recipient['email_key'],$inv['email_key']))self::invalid();
            $role=$db->one('SELECT code FROM roles WHERE id=?',[(int)$recipient['role_id']]);
            if(!$role||!in_array($role['code'],self::EMPLOYEE_ROLES,true))self::invalid();
        }elseif($link['staff_id']!==null||$db->one('SELECT id FROM staff WHERE email_key=?',[$inv['email_key']])||$db->one('SELECT id FROM staff_signups WHERE email_key=? AND staff_id IS NULL',[$inv['email_key']]))self::invalid();
        return ['invitation'=>$inv,'inviter'=>$by,'recipient'=>$recipient];
    }
    private function state():void {
        $state=$this->db->lock('SELECT * FROM system_state WHERE id=1');
        Problem::require($state!==null&&(int)$state['bootstrap_complete']===1,'OWNER_SETUP_REQUIRED','Complete the first Business Owner setup before managing additional owners.',409);
    }
    private function activeCount(?int $except=null):int {
        $n=0;
        foreach($this->db->rows('SELECT * FROM staff WHERE is_owner=1 ORDER BY id')as $u)
            if(($except===null||(int)$u['id']!==$except)&&self::usable($u,$this->clock,$this->cfg)
                &&ClassroomAccess::permitted($this->cfg,$this->db,$u))$n++;
        return $n;
    }
    private function fields(array $errors):void {
        if($errors)throw new Problem('VALIDATION','Complete the highlighted fields.',422,['fields'=>$errors]);
    }
    private function reason(array $data):string {
        try{return AccountText::value($data['reason']??'',255);}
        catch(Problem){throw new Problem('VALIDATION','Explain this owner access change.',422,['fields'=>['reason'=>'Enter a reason of 255 characters or fewer.']]);}
    }
    private function item(array $u,int $actor,int $count):array {
        $usable=self::usable($u,$this->clock,$this->cfg)&&ClassroomAccess::permitted($this->cfg,$this->db,$u);$removable=!$usable||$count>1;
        return [...Gate::publicUser($u),'usable'=>$usable,'is_current_staff'=>(int)$u['id']===$actor,
            'can_demote'=>(int)$u['is_owner']===1&&$removable,
            'can_deactivate'=>(int)$u['is_owner']===1&&$u['status']==='active'&&$removable];
    }
    private function invitation(array $inv):array {
        $status=$inv['status'];
        if($status==='pending'){
            if($this->clock->expired($inv['expires_at']))$status='expired';
            else{
                $link=$inv['link_id']?$this->db->one('SELECT * FROM account_links WHERE id=?',[$inv['link_id']]):null;
                try{if(!$link)self::invalid();$this->classroomInvitationAllowed(self::invitationForLink($this->db,$this->cfg,$this->clock,$link));}
                catch(Problem){$status='invalidated';}
            }
        }
        $by=$this->db->record('staff',(int)$inv['invited_by']);
        return ['id'=>(int)$inv['id'],'email'=>$inv['email'],'status'=>$status,'expires_at'=>$inv['expires_at'],'created_at'=>$inv['created_at'],
            'record_version'=>(int)$inv['record_version'],'invited_by'=>(int)$inv['invited_by'],'invited_by_name'=>$by['full_name'],
            'staff_id'=>$inv['staff_id']!==null?(int)$inv['staff_id']:null,'reason'=>$inv['reason'],'accepted_at'=>$inv['accepted_at'],
            'closed_at'=>$inv['closed_at'],'closed_reason'=>$inv['closed_reason'],'can_revoke'=>$status==='pending'];
    }
    public function list(array $actor):array {
        $u=$this->gate->owner($actor,false);
        return $this->db->snapshot(function()use($u){
            $this->gate->owner($u,false);$count=$this->activeCount();$items=[];$invitations=[];
            $where='s.is_owner=1 OR EXISTS (SELECT h.id FROM owner_access_history h WHERE h.staff_id=s.id)';
            $total=(int)$this->db->one('SELECT COUNT(*) AS n FROM staff s WHERE '.$where)['n'];
            foreach($this->db->rows('SELECT s.id FROM staff s WHERE '.$where.' ORDER BY s.is_owner DESC,s.id DESC LIMIT '.self::LIST_LIMIT)as $r)
                $items[]=$this->item($this->gate->user((int)$r['id']),(int)$u['id'],$count);
            $invTotal=(int)$this->db->one('SELECT COUNT(*) AS n FROM owner_invitations')['n'];
            foreach($this->db->rows("SELECT * FROM owner_invitations ORDER BY CASE WHEN status='pending' AND expires_at>? THEN 0 ELSE 1 END,id DESC LIMIT ".self::LIST_LIMIT,[$this->clock->now()])as $r)$invitations[]=$this->invitation($r);
            return ['items'=>$items,'invitations'=>$invitations,'active_owner_count'=>$count,'current_staff_id'=>(int)$u['id'],
                'roles'=>array_map(static fn($r)=>['value'=>$r,'label'=>Gate::LABELS[$r]],self::EMPLOYEE_ROLES),
                'limits'=>['items'=>self::LIST_LIMIT,'invitations'=>self::LIST_LIMIT,'items_total'=>$total,'invitations_total'=>$invTotal,'items_truncated'=>$total>self::LIST_LIMIT,'invitations_truncated'=>$invTotal>self::LIST_LIMIT]];
        });
    }
    public function invite(array $actor,array $data,string $ip):array {
        $this->gate->owner($actor);Input::exactKeys($data,['email','reason']);$errors=[];$email='';
        try{$email=Input::email($data['email']??'');}catch(Problem){$errors['email']='Enter a valid email address.';}
        try{$reason=$this->reason($data);}catch(Problem $e){$errors+=$e->details['fields'];}
        $this->fields($errors);$this->mail->trustedOrigin();$this->mail->reserveLinkRequest('owner_invite',$email,$ip);
        return $this->db->transaction(function()use($actor,$email,$reason,$ip){
            $this->state();$by=$this->gate->owner($actor,true,true);$key=strtolower($email);
            $recipient=$this->db->lock('SELECT * FROM staff WHERE email_key=?',[$key]);
            if($recipient){
                $role=$this->gate->user((int)$recipient['id'])['role'];
                if((int)$recipient['is_owner']===1||!self::usable($recipient,$this->clock,$this->cfg)
                    ||!ClassroomAccess::permitted($this->cfg,$this->db,$recipient)||!in_array($role,self::EMPLOYEE_ROLES,true))
                    throw new Problem('OWNER_RECIPIENT','Invite a new email address or an active, verified employee. Existing owners and unavailable accounts cannot accept another owner invitation.',409,['fields'=>['email'=>'Use a new email address or an active, verified employee account.']]);
            }elseif($this->db->one('SELECT id FROM staff_signups WHERE email_key=? AND staff_id IS NULL',[$key]))
                throw new Problem('OWNER_RECIPIENT','This email has an unfinished registration. Review employee registration before inviting that account as an owner.',409,['fields'=>['email'=>'This email has an unfinished employee registration.']]);
            $old=$this->db->one('SELECT id FROM owner_invitations WHERE email_key=? LIMIT 1',[$key]);
            foreach($this->db->rows("SELECT * FROM owner_invitations WHERE email_key=? AND status='pending' ORDER BY id",[$key])as $inv){
                $this->db->update('owner_invitations',(int)$inv['id'],['status'=>'superseded','closed_at'=>$this->clock->now(),'closed_by'=>$by['id'],'closed_reason'=>$reason,'updated_at'=>$this->clock->now(),'record_version'=>(int)$inv['record_version']+1]);
                if($inv['link_id'])$this->db->run('UPDATE account_links SET consumed_at=? WHERE id=? AND consumed_at IS NULL',[$this->clock->now(),$inv['link_id']]);
            }
            $id=$this->db->insert('owner_invitations',['email'=>$email,'email_key'=>$key,'invited_by'=>$by['id'],'inviter_access_version'=>$by['access_version'],
                'existing_staff_id'=>$recipient['id']??null,'recipient_access_version'=>(int)($recipient['access_version']??0),'reason'=>$reason,
                'expires_at'=>$this->clock->after(MailProofs::LINK_SECONDS),'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $sent=$this->mail->issueLink('owner_invite',$email,$ip,$recipient,null,['owner_invitation_id'=>$id],true);
            $link=$this->db->one("SELECT id FROM account_links WHERE purpose='owner_invite' AND recipient=? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1",[$email]);
            Problem::require($link!==null,'INVITATION','The owner invitation could not be issued.',500);
            $this->db->update('owner_invitations',$id,['link_id'=>$link['id']]);
            $payload=['invitation_id'=>$id,'invited_by'=>(int)$by['id'],'reason'=>$reason];if($recipient)$payload['staff_id']=(int)$recipient['id'];
            $this->audit->record((int)$by['id'],$old?'owner.invitation_resent':'owner.invited','owner_invitation:'.$id,$payload);
            $this->mail->ownersNotice('An owner invitation was requested. Review Staff access → Owners if this was unexpected.',['invitation_id'=>$id]);
            return ['message'=>'Owner invitation queued. The recipient must open the email link within 5 minutes and complete their own account verification.','invitation'=>$this->invitation($this->db->record('owner_invitations',$id)),...$sent];
        });
    }
    public function revokeInvitation(array $actor,array $data):array {
        $this->gate->owner($actor);Input::exactKeys($data,['id','version','reason']);$id=Input::id($data['id']??0);$reason=$this->reason($data);
        return $this->db->transaction(function()use($actor,$data,$id,$reason){
            $this->state();$by=$this->gate->owner($actor,true,true);$inv=$this->db->record('owner_invitations',$id,true);Input::version($inv,$data['version']??0);
            Problem::require($this->invitation($inv)['status']==='pending','INVITATION_STATE','This invitation is no longer pending. Refresh the owner list.',409);
            $this->db->update('owner_invitations',$id,['status'=>'revoked','closed_at'=>$this->clock->now(),'closed_by'=>$by['id'],'closed_reason'=>$reason,'updated_at'=>$this->clock->now(),'record_version'=>(int)$inv['record_version']+1]);
            $this->db->run('UPDATE account_links SET consumed_at=? WHERE id=? AND consumed_at IS NULL',[$this->clock->now(),$inv['link_id']]);
            $this->audit->record((int)$by['id'],'owner.invitation_revoked','owner_invitation:'.$id,['invitation_id'=>$id,'invited_by'=>(int)$inv['invited_by'],'reason'=>$reason]);
            $this->mail->ownersNotice('An owner invitation was revoked.',['invitation_id'=>$id]);
            return ['message'=>'Owner invitation revoked. Its email link can no longer be used.','invitation'=>$this->invitation($this->db->record('owner_invitations',$id))];
        });
    }
    public function linkInfo(array $link):array {
        $r=self::invitationForLink($this->db,$this->cfg,$this->clock,$link);
        $this->classroomInvitationAllowed($r);
        $recipient=$r['recipient']?$this->gate->user((int)$r['recipient']['id']):null;$by=$this->gate->user((int)$r['inviter']['id']);
        return ['purpose'=>'owner_invite','existing_account'=>$r['recipient']!==null,'email'=>$link['recipient'],
            'full_name'=>$recipient['full_name']??'','username'=>$recipient['username']??'','invited_by'=>$by['full_name'],
            'expires_at'=>$link['expires_at'],'password_min'=>Crypto::PASSWORD_MIN_LENGTH,'password_max'=>Crypto::PASSWORD_MAX_LENGTH];
    }
    public function accept(array $data,string $ip):array {
        $token=is_string($data['token']??null)?$data['token']:'';$link=$this->mail->inspectLink($token,'owner_invite');
        $r=self::invitationForLink($this->db,$this->cfg,$this->clock,$link);$recipient=$r['recipient']?$this->gate->user((int)$r['recipient']['id']):null;$name='';$username='';$hash=null;
        $this->classroomInvitationAllowed($r);
        if($recipient){
            Input::exactKeys($data,['token','current_password']);
            if(!is_string($data['current_password']??null)||$data['current_password']==='')$this->fields(['current_password'=>'Enter your current password.']);
            // Credential attempts commit outside the acceptance transaction, including failed proofs.
            $this->identity->verifyCurrentPassword($recipient,$data['current_password'],$ip);
        }else{
            Input::exactKeys($data,['token','full_name','username','password','confirmation']);$errors=[];
            try{$name=AccountText::value($data['full_name']??'',100);}catch(Problem){$errors['full_name']='Enter your full name (maximum 100 characters).';}
            try{$username=Input::username($data['username']??'');}catch(Problem $e){$errors['username']=$e->getMessage();}
            try{$hash=AccountPassword::hash($this->crypto,$data);}catch(Problem $e){if($e->type!=='VALIDATION')throw $e;$errors+=$e->details['fields'];}
            $this->fields($errors);
        }
        return $this->db->transaction(function()use($token,$recipient,$name,$username,$hash){
            $this->state();$link=$this->mail->inspectLink($token,'owner_invite',true);
            $fresh=self::invitationForLink($this->db,$this->cfg,$this->clock,$link,true);$inv=$this->db->record('owner_invitations',(int)$fresh['invitation']['id'],true);$u=$fresh['recipient']?$this->gate->user((int)$fresh['recipient']['id'],true):null;
            $this->classroomInvitationAllowed($fresh);
            if(($recipient!==null)!==($u!==null))self::invalid();
            if($u){
                if(!hash_equals($recipient['password_hash'],$u['password_hash']))self::invalid();
                $from=$this->gate->user((int)$u['id'])['role'];$id=(int)$u['id'];$before=(int)$u['access_version'];$status=$u['status'];
            }else{
                if($this->db->one('SELECT id FROM staff WHERE username=?',[$username])||$this->db->one('SELECT id FROM staff_signups WHERE username=?',[$username]))$this->fields(['username'=>'This username is unavailable. Choose another.']);
                $from='none';$before=0;$status='none';
            }
            $this->mail->consumeLink($token,'owner_invite');
            if($u)$this->db->update('staff',$id,['is_owner'=>1,'role_id'=>1,'access_version'=>$before+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            else $id=$this->db->insert('staff',['full_name'=>$name,'username'=>$username,'email'=>$inv['email'],'email_key'=>$inv['email_key'],'password_hash'=>$hash,'role_id'=>1,'is_owner'=>1,'status'=>'active','email_verified_at'=>$this->clock->now(),'security_ready_at'=>$this->clock->now(),'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->db->update('owner_invitations',(int)$inv['id'],['status'=>'accepted','staff_id'=>$id,'accepted_at'=>$this->clock->now(),'updated_at'=>$this->clock->now(),'record_version'=>(int)$inv['record_version']+1]);
            $this->identity->revoke($id);
            $this->history($id,$id,'accepted',$inv['reason'],$from,'owner',$status,'active',$before,$before+1,(int)$inv['id']);
            $this->audit->record($id,'owner.accepted','staff:'.$id,['staff_id'=>$id,'invitation_id'=>(int)$inv['id'],'invited_by'=>(int)$inv['invited_by'],'reason'=>$inv['reason'],'from_role'=>$from,'to_role'=>'owner']);
            $this->mail->ownersNotice('An invited Business Owner completed their own account verification.',['staff_id'=>$id]);
            return ['logout'=>true,'awaiting_approval'=>false,'message'=>$u?'Owner access is ready. Your username and password are unchanged. Sign in again with your existing account.':'Your Business Owner account is ready. Sign in with your username and password.'];
        });
    }
    private function history(int $staff,int $actor,string $operation,string $reason,string $from,string $to,string $fromStatus,string $toStatus,int $before,int $after,?int $invitation=null):void {
        $this->db->insert('owner_access_history',['staff_id'=>$staff,'actor_id'=>$actor,'invitation_id'=>$invitation,'operation'=>$operation,'reason'=>$reason,
            'from_role'=>$from,'to_role'=>$to,'from_status'=>$fromStatus,'to_status'=>$toStatus,'previous_access_version'=>$before,'new_access_version'=>$after,'created_at'=>$this->clock->now()]);
    }
    /** App-side acceptance has the complete billing config; the mail worker has narrower grants. */
    private function classroomInvitationAllowed(array $result):void {
        if(!ClassroomAccess::permitted($this->cfg,$this->db,$result['inviter'])
            ||($result['recipient']!==null&&!ClassroomAccess::permitted($this->cfg,$this->db,$result['recipient'])))self::invalid();
    }
    public function access(array $actor,array $data):array {
        $this->gate->owner($actor);Input::exactKeys($data,['id','version','operation','role','reason']);
        $id=Input::id($data['id']??0);$operation=Input::choice($data['operation']??'',['demote','deactivate']);$reason=$this->reason($data);$role=null;
        if($operation==='demote'){
            if(!is_string($data['role']??null)||!in_array($data['role'],self::EMPLOYEE_ROLES,true))$this->fields(['role'=>'Choose an employee role.']);
            $role=$data['role'];
        }elseif(isset($data['role']))$this->fields(['role'=>'Choose a role only when removing owner access.']);
        return $this->db->transaction(function()use($actor,$data,$id,$operation,$reason,$role){
            // Every ownership mutation takes this shared lock before locking a staff row.
            $this->state();$by=$this->gate->owner($actor,true,true);$u=$this->db->record('staff',$id,true);Input::version($u,$data['version']??0);
            Problem::require((int)$u['is_owner']===1&&($operation==='demote'||$u['status']==='active'),'OWNER_STATE','Owner access changed. Refresh the owner list.',409);
            Problem::require($this->activeCount($id)>=1,'LAST_OWNER','Keep at least one other active, verified Business Owner before removing this owner access.',409);
            $to=$operation==='demote'?$role:'owner';$status=$operation==='deactivate'?'inactive':$u['status'];$roleId=(int)$u['role_id'];
            if($operation==='demote'){
                $r=$this->db->one('SELECT id FROM roles WHERE code=?',[$role]);Problem::require($r!==null,'ROLE_SETUP','Apply the current database update before assigning this role.',503);$roleId=(int)$r['id'];
            }
            $this->db->update('staff',$id,['is_owner'=>$operation==='demote'?0:1,'role_id'=>$roleId,'status'=>$status,'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->identity->revoke($id);$event=$operation==='demote'?'demoted':'deactivated';
            $this->history($id,(int)$by['id'],$event,$reason,'owner',$to,$u['status'],$status,(int)$u['access_version'],(int)$u['access_version']+1);
            $this->audit->record((int)$by['id'],'owner.'.$event,'staff:'.$id,['staff_id'=>$id,'reason'=>$reason,'from_role'=>'owner','to_role'=>$to]);
            $this->mail->ownersNotice('Business Owner access changed. Review Staff access → Owners for the recorded reason.',['staff_id'=>$id]);
            $this->mail->queue($u['email'],'security_notice',['event'=>$operation==='demote'?'Your owner access was removed. Your account and history were retained; sign in again if your employee account is active.':'Your owner account was deactivated. Your account and history were retained.'],(int)$u['id']);
            $count=$this->activeCount();
            return ['message'=>$operation==='demote'?'Owner access removed. The employee account and all history were retained.':'Owner account deactivated. The account and all history were retained.',
                'user'=>$this->item($this->gate->user($id),(int)$by['id'],$count),'logout'=>(int)$by['id']===$id,'active_owner_count'=>$count];
        });
    }
}
