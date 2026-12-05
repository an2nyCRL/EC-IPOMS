<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem,Audit};

/** Email establishes mailbox control; only the owner grants employee business access. */
final class Onboarding {
    private const EMPLOYEE_ROLES=['lead','cashier','kitchen','inventory','inventory_viewer'];
    private const RESET_MESSAGE='If an eligible account matches, a password reset link will be emailed. The link lasts 5 minutes.';
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,private Clock $clock,private Gate $gate,private RateLimiter $rate,private MailProofs $mail,private Identity $identity,private Audit $audit,private OwnerAccess $ownerAccess) {}

    public function options():array {
        return ['owner_setup_allowed'=>$this->ownerSetupAllowed(),'employee_registration_allowed'=>(bool)$this->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active'"),'roles'=>array_map(static fn($r)=>['value'=>$r,'label'=>Gate::LABELS[$r]],self::EMPLOYEE_ROLES),'password_min'=>Crypto::PASSWORD_MIN_LENGTH,'password_max'=>Crypto::PASSWORD_MAX_LENGTH,'link_expires_seconds'=>MailProofs::LINK_SECONDS];
    }
    private function ownerSetupAllowed():bool {
        $email=$this->cfg->get('BOOTSTRAP_OWNER_EMAIL');
        $state=$this->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1');
        return filter_var($email,FILTER_VALIDATE_EMAIL)!==false&&$state!==null&&!(int)$state['bootstrap_complete']&&!$this->db->one('SELECT id FROM staff WHERE is_owner=1');
    }
    private function errors(array $fields):void {
        if($fields)throw new Problem('VALIDATION','Complete the highlighted fields.',422,['fields'=>$fields]);
    }
    private function signupFields(array $data):array {
        $errors=[];$out=[];
        foreach(['full_name'=>'Enter your full name.','username'=>'Enter a username.','email'=>'Enter your email address.']as $field=>$message){
            if(!is_string($data[$field]??null)){$errors[$field]=$message;continue;}
            try{
                $value=AccountText::trim($data[$field]);
                if($value===''){$errors[$field]=$message;continue;}
                $out[$field]=match($field){'username'=>Input::username($value),'email'=>Input::email($value),default=>AccountText::value($value,100)};
            }
            catch(Problem $e){$errors[$field]=$field==='full_name'?'Use a name of 100 characters or fewer.':$e->getMessage();}
        }
        $this->errors($errors);
        return $out;
    }
    private function passwordHash(array $data):string {
        return AccountPassword::hash($this->crypto,$data);
    }
    public function register(array $data,string $context,string $ip):array {
        Input::exactKeys($data,['kind','full_name','username','email','requested_role']);
        $fields=$this->signupFields($data);
        $kind=Input::choice($data['kind']??'employee',['employee','owner']);
        $role=$kind==='owner'?'owner':Input::choice($data['requested_role']??'cashier',self::EMPLOYEE_ROLES);
        Problem::require($this->rate->take('signup:ip:'.$ip,20,3600),'THROTTLED','Too many requests. Please try again later.',429);
        $this->mail->trustedOrigin();
        if($kind==='owner')Problem::require($this->ownerSetupAllowed(),'OWNER_SETUP_CLOSED','Owner setup is unavailable. Contact the person who installed the application.',409);
        else Problem::require((bool)$this->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active'"),'OWNER_SETUP_REQUIRED','A Business Owner must complete setup before employees can register.',409);
        $purpose=$kind==='owner'?'owner_setup':'staff_signup';
        $this->mail->reserveLinkRequest($purpose,$fields['email'],$ip);
        $result=['message'=>'If this registration can continue, a link will be sent to that email address. Open it within 5 minutes to choose your password.','resend_after_seconds'=>60];
        // Only an installer-selected mailbox may ever claim first-owner access.
        if($kind==='owner'&&!hash_equals(strtolower($this->cfg->get('BOOTSTRAP_OWNER_EMAIL')),strtolower($fields['email'])))return $result;
        return $this->db->transaction(function()use($fields,$kind,$role,$purpose,$ip,$result){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            if($kind==='owner')Problem::require($this->ownerSetupAllowed(),'OWNER_SETUP_CLOSED','Owner setup has already been completed.',409);
            $emailKey=strtolower($fields['email']);
            $existing=$this->db->one('SELECT * FROM staff WHERE email_key=?',[$emailKey]);
            if($existing)return $kind==='employee'?[...$result,...$this->continuePending($existing,$ip,true)]:$result;
            // An owner-authorized invitation reserves this mailbox until it expires.
            if($kind==='employee'&&$this->db->one("SELECT id FROM owner_invitations WHERE email_key=? AND status='pending' AND expires_at>?",[$emailKey,$this->clock->now()]))return $result;
            $signup=$this->db->lock('SELECT * FROM staff_signups WHERE email_key=?',[$emailKey]);
            if($signup&&$signup['status']!=='email_pending')return $result;
            $taken=$this->db->one('SELECT id FROM staff WHERE username=?',[$fields['username']])||$this->db->one('SELECT id FROM staff_signups WHERE username=? AND email_key<>?',[$fields['username'],$emailKey]);
            if($taken)$this->errors(['username'=>'This username is unavailable. Choose another.']);
            $values=[...$fields,'email_key'=>$emailKey,'requested_role'=>$role,'owner_claim'=>$kind==='owner'?1:0,'updated_at'=>$this->clock->now()];
            if($signup){$id=(int)$signup['id'];$this->db->update('staff_signups',$id,$values);}
            else $id=$this->db->insert('staff_signups',[...$values,'created_at'=>$this->clock->now()]);
            $sent=$this->mail->issueLink($purpose,$fields['email'],$ip,null,$id,[],true);
            $this->audit->record(null,'registration.link_requested','signup:'.$id,['owner_claim'=>$kind==='owner']);
            return [...$result,...$sent];
        });
    }
    private function pendingEmployee(array $u):bool {
        return !(int)$u['is_owner']&&($u['status']==='pending'||($u['status']==='active'&&$u['email_verified_at']===null))&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until']));
    }
    /** Resume an unfinished legacy employee identity through its existing mailbox. */
    private function continuePending(array $staff,string $ip,bool $reserved=false):array {
        if(!$this->pendingEmployee($staff)||!$this->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active'"))return [];
        if(!$reserved)$this->mail->reserveLinkRequest('staff_signup',$staff['email'],$ip);
        return $this->db->transaction(function()use($staff,$ip){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $u=$this->db->record('staff',(int)$staff['id'],true);
            if(!$this->pendingEmployee($u))return [];
            $signup=$this->db->lock('SELECT * FROM staff_signups WHERE email_key=?',[$u['email_key']]);
            if($signup&&$signup['staff_id']!==null&&(int)$signup['staff_id']!==(int)$u['id'])return [];
            if($this->db->one('SELECT id FROM staff_signups WHERE username=? AND email_key<>?',[$u['username'],$u['email_key']]))return [];
            $assigned=$this->gate->user((int)$u['id'])['role'];
            $role=in_array($assigned,self::EMPLOYEE_ROLES,true)?$assigned:'cashier';
            $values=['email'=>$u['email'],'email_key'=>$u['email_key'],'full_name'=>$u['full_name'],'username'=>$u['username'],'requested_role'=>$role,'owner_claim'=>0,'status'=>'email_pending','staff_id'=>(int)$u['id'],'reviewed_by'=>null,'reviewed_at'=>null,'updated_at'=>$this->clock->now()];
            if($signup){$id=(int)$signup['id'];$this->db->update('staff_signups',$id,$values);}
            else $id=$this->db->insert('staff_signups',[...$values,'created_at'=>$this->clock->now()]);
            $sent=$this->mail->issueLink('staff_signup',$u['email'],$ip,$u,$id,[],true);
            $this->audit->record(null,'registration.continuation_requested','staff:'.$u['id']);
            return $sent;
        });
    }
    public function linkInfo(array $data,string $ip):array {
        Input::exactKeys($data,['token']);
        Problem::require($this->rate->take('link-check:'.$ip,120,300),'THROTTLED','Please wait before trying again.',429);
        $link=$this->mail->inspectLink(is_string($data['token']??null)?$data['token']:'');
        if($link['purpose']==='owner_invite')return $this->ownerAccess->linkInfo($link);
        $info=['purpose'=>$link['purpose'],'expires_at'=>$link['expires_at'],'password_min'=>Crypto::PASSWORD_MIN_LENGTH,'password_max'=>Crypto::PASSWORD_MAX_LENGTH];
        if($link['signup_id']!==null){
            $signup=$this->db->record('staff_signups',(int)$link['signup_id']);
            Problem::require($signup['status']==='email_pending','INVALID_LINK','This registration has already been completed.',422);
            $info+=['full_name'=>$signup['full_name'],'username'=>$signup['username'],'email'=>$signup['email'],'requested_role'=>Gate::LABELS[$signup['requested_role']]??'Employee'];
        }
        if($link['purpose']==='email_change')$info['new_email']=$link['recipient'];
        return $info;
    }
    public function complete(array $data,string $context,string $ip):array {
        Problem::require($this->rate->take('link-complete:'.$ip,30,300),'THROTTLED','Please wait before trying again.',429);
        $token=is_string($data['token']??null)?$data['token']:'';
        $link=$this->mail->inspectLink($token);
        if($link['purpose']==='owner_invite')return $this->ownerAccess->accept($data,$ip);
        Input::exactKeys($data,['token','password','confirmation']);
        Problem::require(in_array($link['purpose'],['staff_signup','owner_setup','password_reset','email_change'],true),'INVALID_LINK','This link cannot be used for this action.',422);
        if($link['purpose']==='email_change')return $this->completeEmailChange($link,$token);
        $hash=$this->passwordHash($data);
        if($link['purpose']==='password_reset')return $this->resetWithLink($link,$token,$hash);
        return $this->db->transaction(function()use($link,$token,$hash){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $signup=$this->db->record('staff_signups',(int)$link['signup_id'],true);
            Problem::require($signup['status']==='email_pending','INVALID_LINK','This registration has already been completed.',422);
            $owner=$link['purpose']==='owner_setup';
            Problem::require($owner===((int)$signup['owner_claim']===1),'INVALID_LINK','Request a new registration link.',422);
            if($owner)Problem::require($this->ownerSetupAllowed()&&hash_equals(strtolower($this->cfg->get('BOOTSTRAP_OWNER_EMAIL')),$signup['email_key']),'OWNER_SETUP_CLOSED','Owner setup is no longer available.',409);
            else Problem::require((bool)$this->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active'"),'OWNER_SETUP_REQUIRED','Owner access must be restored before registration can continue.',409);
            $role=$owner?1:$this->roleId($signup['requested_role']);
            if($signup['staff_id']!==null){
                $u=$this->db->record('staff',(int)$signup['staff_id'],true);
                Problem::require(!$owner&&$this->pendingEmployee($u)&&(int)$link['staff_id']===(int)$u['id']&&hash_equals($u['email_key'],$signup['email_key']),'REGISTRATION_UNAVAILABLE','This account is no longer awaiting employee verification. Contact a Business Owner.',409);
                $this->mail->consumeLink($token,'staff_signup');$id=(int)$u['id'];
                $this->db->update('staff',$id,['password_hash'=>$hash,'status'=>'pending','email_verified_at'=>$this->clock->now(),'security_ready_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
                $this->identity->revoke($id);
            }else{
                Problem::require(!$this->db->one('SELECT id FROM staff WHERE username=? OR email_key=?',[$signup['username'],$signup['email_key']]),'REGISTRATION_UNAVAILABLE','This account cannot be registered. Sign in or request password recovery.',409);
                $this->mail->consumeLink($token,$owner?'owner_setup':'staff_signup');
                $id=$this->db->insert('staff',['role_id'=>$role,'full_name'=>$signup['full_name'],'username'=>$signup['username'],'email'=>$signup['email'],'email_key'=>$signup['email_key'],'password_hash'=>$hash,'status'=>$owner?'active':'pending','is_owner'=>$owner?1:0,'email_verified_at'=>$this->clock->now(),'security_ready_at'=>$this->clock->now(),'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            }
            $this->db->update('staff_signups',(int)$signup['id'],['staff_id'=>$id,'status'=>$owner?'approved':'awaiting_approval','reviewed_at'=>$owner?$this->clock->now():null,'updated_at'=>$this->clock->now()]);
            if($owner)$this->db->update('system_state',1,['bootstrap_complete'=>1]);
            $this->audit->record($id,$owner?'owner.bootstrap_completed':'registration.email_verified','staff:'.$id,['role'=>$owner?'owner':$signup['requested_role']]);
            if(!$owner)$this->mail->ownersNotice('An employee verified their email and is waiting for account approval.',['staff_id'=>$id]);
            return ['logout'=>true,'message'=>$owner?'Your Business Owner account is ready. Sign in with your username and password.':'Your email is verified and your password is saved. A Business Owner must approve your role before you can sign in.','awaiting_approval'=>!$owner];
        });
    }
    public function requestReset(array $data,string $ip):array {
        Input::exactKeys($data,['identifier']);
        $identifier=is_string($data['identifier']??null)?trim($data['identifier']):'';
        if($identifier==='')$this->errors(['identifier'=>'Enter your username or email address.']);
        if(strlen($identifier)>254)$this->errors(['identifier'=>'Enter a valid username or email address.']);
        $result=['message'=>self::RESET_MESSAGE,'resend_after_seconds'=>60];
        if(!$this->rate->take('reset-link:ip:'.$ip,20,3600))return $result;
        $u=$this->db->one('SELECT * FROM staff WHERE username=? OR email_key=?',[strtolower($identifier),strtolower($identifier)]);
        if($u&&$u['status']==='active'&&$u['email_verified_at']!==null&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until']))){
            try{$this->mail->issueLink('password_reset',$u['email'],$ip,$u);}
            catch(Problem $e){if($e->type!=='THROTTLED')throw $e;}
        }elseif($u&&$this->pendingEmployee($u)){
            try{$this->continuePending($u,$ip);}
            catch(Problem $e){if($e->type!=='THROTTLED')throw $e;}
        }
        return $result;
    }
    private function resetWithLink(array $link,string $token,string $hash):array {
        return $this->db->transaction(function()use($link,$token,$hash){
            // Match ownership changes: audit state precedes every account-row lock.
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $u=$this->db->record('staff',(int)$link['staff_id'],true);
            Problem::require($u['status']==='active'&&$u['email_verified_at']!==null&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'RECOVERY_UNAVAILABLE','Recovery cannot activate or restore a disabled account. Contact a Business Owner.',403);
            $this->mail->consumeLink($token,'password_reset');
            $this->db->update('staff',(int)$u['id'],['password_hash'=>$hash,'security_ready_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->identity->revoke((int)$u['id']);
            $this->audit->record((int)$u['id'],'password_reset.completed','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your password was reset. Existing account and terminal sessions were signed out. Contact a Business Owner if you did not request this.'],(int)$u['id']);
            return ['logout'=>true,'message'=>'Your password has been reset. Sign in with your new password.'];
        });
    }
    public function changePassword(array $actor,array $data,string $ip):array {
        Input::exactKeys($data,['current_password','password','confirmation']);
        $u=$this->gate->check($actor,Gate::ROLES);
        if(!is_string($data['current_password']??null)||$data['current_password']==='')$this->errors(['current_password'=>'Enter your current password.']);
        $this->identity->verifyCurrentPassword($u,$data['current_password'],$ip);
        $hash=$this->passwordHash($data);
        return $this->db->transaction(function()use($u,$hash){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $fresh=$this->gate->check($u,Gate::ROLES,false,true);
            $this->db->update('staff',(int)$u['id'],['password_hash'=>$hash,'access_version'=>(int)$fresh['access_version']+1,'record_version'=>(int)$fresh['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->identity->revoke((int)$u['id']);
            $this->audit->record((int)$u['id'],'password_change.completed','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your password was changed and all sessions were signed out.'],(int)$u['id']);
            return ['logout'=>true,'message'=>'Password changed. Sign in again with your new password.'];
        });
    }
    public function requestEmailChange(array $actor,array $data,string $ip):array {
        Input::exactKeys($data,['current_password','new_email']);
        $u=$this->gate->check($actor,Gate::ROLES);$errors=[];
        if(!is_string($data['current_password']??null)||$data['current_password']==='')$errors['current_password']='Enter your current password.';
        try{$email=Input::email($data['new_email']??'');}catch(Problem){$errors['new_email']='Enter a valid new email address.';}
        $this->errors($errors);
        $this->identity->verifyCurrentPassword($u,$data['current_password'],$ip);
        if(strtolower($email)===$u['email_key'])$this->errors(['new_email'=>'Enter a different email address.']);
        if($this->db->one('SELECT id FROM staff WHERE email_key=?',[strtolower($email)])||$this->db->one('SELECT id FROM staff_signups WHERE email_key=? AND staff_id IS NULL',[strtolower($email)]))$this->errors(['new_email'=>'This email address is unavailable.']);
        Problem::require($this->rate->take('email-change:staff:'.$u['id'],1,60),'THROTTLED','Please wait one minute before requesting another email change.',429);
        $this->mail->trustedOrigin();$this->mail->reserveLinkRequest('email_change',$email,$ip);
        return $this->db->transaction(function()use($u,$email,$ip){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $fresh=$this->gate->check($u,Gate::ROLES,false,true);
            $sent=$this->mail->issueLink('email_change',$email,$ip,$fresh,null,['new_email'=>$email],true);
            $this->mail->queue($fresh['email'],'security_notice',['event'=>'A change of your account email was requested. Your existing email stays in use until the new mailbox is verified. If this was unexpected, change your password to cancel outstanding account links.'],(int)$u['id']);
            $this->audit->record((int)$u['id'],'email.change_requested','staff:'.$u['id']);
            return [...$sent,'message'=>'A confirmation link was sent to the new email address. Open it within 5 minutes. Your existing email remains in use until you confirm.'];
        });
    }
    private function completeEmailChange(array $link,string $token):array {
        return $this->db->transaction(function()use($link,$token){
            // Serialize mailbox claims with registration and owner invitation acceptance.
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $u=$this->db->record('staff',(int)$link['staff_id'],true);
            Problem::require($u['status']==='active'&&$u['email_verified_at']!==null&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'ACCESS_REVOKED','This account cannot change its email. Contact a Business Owner.',403);
            $payload=json_decode($link['payload'],true,16,JSON_THROW_ON_ERROR);$email=Input::email($payload['new_email']??'');
            Problem::require(hash_equals($email,$link['recipient'])&&!$this->db->one('SELECT id FROM staff WHERE email_key=? AND id<>?',[strtolower($email),$u['id']]),'EMAIL_UNAVAILABLE','This email is no longer available. Request another change.',409);
            $this->mail->consumeLink($token,'email_change');
            $this->db->update('staff',(int)$u['id'],['email'=>$email,'email_key'=>strtolower($email),'email_verified_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->identity->revoke((int)$u['id']);
            $this->audit->record((int)$u['id'],'email.changed','staff:'.$u['id']);
            $notice=['event'=>'Your account email was changed and existing sessions were signed out. Contact a Business Owner immediately if you did not request this.'];
            $this->mail->queue($u['email'],'security_notice',$notice,(int)$u['id']);
            $this->mail->queue($email,'security_notice',$notice,(int)$u['id']);
            return ['logout'=>true,'message'=>'Your new email address is verified. Sign in again with your username and password.'];
        });
    }
    private function contacts(int $id):array {
        $empty=['phone'=>'','emergency_name'=>'','emergency_relationship'=>'','emergency_phone'=>''];
        $profile=$this->db->one('SELECT contact_ciphertext FROM staff_profiles WHERE id=?',[$id]);
        if(!$profile)return $empty;
        $data=json_decode($this->crypto->decrypt($profile['contact_ciphertext'],'staff-contact:'.$id),true,16,JSON_THROW_ON_ERROR);
        return [...$empty,...array_intersect_key($data,$empty)];
    }
    public function profile(array $actor,?int $staffId=null):array {
        $u=$this->gate->check($actor,Gate::ROLES);
        if($staffId!==null&&$staffId!==(int)$u['id']){$this->gate->owner($u,false);$u=$this->gate->user($staffId);}
        return ['user'=>Gate::publicUser($u),'contacts'=>$this->contacts((int)$u['id']),'version'=>(int)$u['record_version']];
    }
    public function updateProfile(array $actor,array $data):array {
        Input::exactKeys($data,['full_name','phone','emergency_name','emergency_relationship','emergency_phone','version']);
        $u=$this->gate->check($actor,Gate::ROLES);$errors=[];$contacts=[];
        try{$name=AccountText::value($data['full_name']??'',100);}catch(Problem){$errors['full_name']='Enter your full name (maximum 100 characters).';}
        foreach(['phone'=>30,'emergency_name'=>100,'emergency_relationship'=>60,'emergency_phone'=>30]as $field=>$max){
            try{$contacts[$field]=AccountText::value($data[$field]??'',$max,false);}catch(Problem){$errors[$field]='Use a valid value of '.$max.' characters or fewer.';continue;}
            if(str_contains($field,'phone')&&$contacts[$field]!==''){
                $digits=preg_replace('/\D/','',$contacts[$field]);
                if(!preg_match('/^\+?[0-9 ()-]+$/D',$contacts[$field])||strlen($digits)<7||strlen($digits)>15)$errors[$field]='Use a phone number with 7–15 digits, with an optional + prefix.';
            }
        }
        $this->errors($errors);
        return $this->db->transaction(function()use($u,$data,$name,$contacts){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $fresh=$this->gate->check($u,Gate::ROLES,false,true);Input::version($fresh,$data['version']??0);
            $values=['contact_ciphertext'=>$this->crypto->encrypt(Crypto::canonical($contacts),'staff-contact:'.$u['id']),'updated_at'=>$this->clock->now()];
            if($this->db->one('SELECT id FROM staff_profiles WHERE id=?',[$u['id']]))$this->db->update('staff_profiles',(int)$u['id'],$values);
            else $this->db->insert('staff_profiles',['id'=>$u['id'],...$values]);
            $this->db->update('staff',(int)$u['id'],['full_name'=>$name,'record_version'=>(int)$fresh['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'profile.updated','staff:'.$u['id'],['fields'=>['full_name',...array_keys($contacts)]]);
            return [...$this->profile($u),'message'=>'Your account details have been saved.'];
        });
    }
    private function roleId(string $role):int {
        Problem::require(in_array($role,self::EMPLOYEE_ROLES,true),'ROLE','Choose an employee role.');
        $row=$this->db->one('SELECT id FROM roles WHERE code=?',[$role]);
        Problem::require($row!==null,'ROLE_SETUP','Apply the current database update before assigning this role.',503);
        return (int)$row['id'];
    }
    public function staff(array $actor):array {
        $this->gate->owner($actor,false);$items=[];
        foreach($this->db->rows('SELECT id FROM staff ORDER BY full_name,id')as $row){
            $u=$this->gate->user((int)$row['id']);
            $signup=$this->db->one('SELECT requested_role,status FROM staff_signups WHERE staff_id=?',[$u['id']]);
            $items[]=[...Gate::publicUser($u),'requested_role'=>$signup['requested_role']??$u['role'],'contacts'=>$this->contacts((int)$u['id'])];
        }
        return ['users'=>$items,'roles'=>array_map(static fn($r)=>['value'=>$r,'label'=>Gate::LABELS[$r]],self::EMPLOYEE_ROLES)];
    }
    public function reviewStaff(array $actor,array $data):array {
        Input::exactKeys($data,['staff_id','version','decision','role']);
        $this->gate->owner($actor);
        $id=Input::id($data['staff_id']??0);$decision=Input::choice($data['decision']??'',['approve','reject','deactivate','reactivate','role']);
        $role=isset($data['role'])?Input::choice($data['role'],self::EMPLOYEE_ROLES):null;
        return $this->db->transaction(function()use($actor,$data,$id,$decision,$role){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $this->gate->owner($actor,true,true);$u=$this->db->record('staff',$id,true);Input::version($u,$data['version']??0);
            Problem::require(!(int)$u['is_owner']&&(int)$actor['id']!==$id,'OWNER_PROTECTED','Owner access cannot be changed through employee management.',403);
            $statuses=['approve'=>['pending'],'reject'=>['pending'],'deactivate'=>['active'],'reactivate'=>['inactive'],'role'=>['active','inactive']];
            Problem::require(in_array($u['status'],$statuses[$decision],true),'STAFF_STATE','The account status changed. Refresh the employee list.',409);
            $status=match($decision){'approve','reactivate'=>'active','reject'=>'rejected','deactivate'=>'inactive',default=>$u['status']};
            if($status==='active')Problem::require($u['email_verified_at']!==null&&$u['security_ready_at']!==null,'EMAIL_REQUIRED','The employee must verify their email and set a password first.',409);
            $roleId=$u['role_id'];
            if(in_array($decision,['approve','role','reactivate'],true)){
                Problem::require($role!==null,'ROLE','Choose the approved employee role.');
                $roleId=$this->roleId($role);
            }
            $this->db->update('staff',$id,['role_id'=>$roleId,'status'=>$status,'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->identity->revoke($id);
            if(in_array($decision,['approve','reject'],true))$this->db->run('UPDATE staff_signups SET status=?,reviewed_by=?,reviewed_at=?,updated_at=? WHERE staff_id=?',[$decision==='approve'?'approved':'rejected',$actor['id'],$this->clock->now(),$this->clock->now(),$id]);
            $this->audit->record((int)$actor['id'],'staff.'.$decision,'staff:'.$id,['role_id'=>(int)$roleId,'status'=>$status]);
            $this->mail->queue($u['email'],'security_notice',['event'=>match($decision){'approve'=>'Your employee account was approved. You can now sign in.','reject'=>'Your employee registration was not approved. Contact a Business Owner.','deactivate'=>'Your employee account was deactivated.','reactivate'=>'Your employee account was reactivated. Sign in again.',default=>'Your employee role changed. Sign in again.'}],$id);
            return ['message'=>'Employee access updated.','user'=>Gate::publicUser($this->gate->user($id))];
        });
    }
}
