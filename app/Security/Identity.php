<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem,Audit};
final class Identity {
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,private Clock $clock,private Gate $gate,private RateLimiter $rate,private MailProofs $mail,private Factors $factors,private Audit $audit){
    }
    private function session(array $u,string $scope,string $context,?string $factorAt=null):array{
        $t=Crypto::token();
        $id=$this->db->insert('authentication_sessions',['token_hash'=>$this->crypto->digest($t),'staff_id'=>$u['id'],'scope'=>$scope,'access_version'=>$u['access_version'],'epoch'=>$this->cfg->get('DEPLOYMENT_EPOCH'),'context_hash'=>$this->crypto->digest($context),'issued_at'=>$this->clock->now(),'last_activity'=>$this->clock->now(),'expires_at'=>$this->clock->after(in_array($scope,['normal','pos'],true)?28800:600),'factor_at'=>$factorAt]);
        return ['session_token'=>$t,'scope'=>$scope,'session_id'=>$id];
    }
    public function restrictedSession(array $u,string $scope,string $context):array {
        Problem::require($this->db->inTransaction()&&in_array($scope,['factor_enrollment','assisted_enrollment','onboarding'],true),'SESSION','Restricted sessions must be issued within a verified transaction.',500);
        return $this->session($u,$scope,$context);
    }
    public function current(string $token,string $context,bool $poll=false,array $scopes=['normal'],string $terminalToken=''):array{
        $r=$this->db->one('SELECT * FROM authentication_sessions WHERE token_hash=?',[$this->crypto->digest($token)]);
        Problem::require($r!==null&&$r['revoked_at']===null&&!$this->clock->expired($r['expires_at'])&&hash_equals($r['context_hash'],$this->crypto->digest($context))&&hash_equals($r['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH')),'LOGIN_REQUIRED','Please sign in.',401);
        Problem::require(in_array($r['scope'],$scopes,true),'LOGIN_REQUIRED','Complete verification first.',401);
        $idle=$r['scope']==='pos'?120:900;
        Problem::require(strtotime($r['last_activity'].' UTC')>$this->clock->timestamp()-$idle,'LOGIN_REQUIRED','Your session expired while idle. Sign in again.',401);
        $u=$this->gate->user((int)$r['staff_id']);
        // Disabling the local showcase immediately invalidates its existing owner sessions.
        Problem::require(!DemoOwner::synthetic($u)||DemoOwner::account($this->cfg,$u),
            'DEMO_DISABLED','The local owner simulation is disabled.',403);
        ClassroomAccess::check($this->cfg,$this->db,$u);
        Problem::require((int)$u['access_version']===(int)$r['access_version']&&!in_array($u['status'],['inactive','rejected'],true)&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'ACCESS_REVOKED','Access is unavailable. Contact a business owner.',401);
        if($r['scope']==='pos'){
            $t=$this->db->one('SELECT t.*,ps.pin_version,p.pin_version AS current_pin_version,p.enabled FROM pos_sessions ps JOIN pos_terminals t ON t.id=ps.terminal_id JOIN pos_credentials p ON p.id=? WHERE ps.id=?',[$u['id'],$r['id']]);
            Problem::require($t&&$t['revoked_at']===null&&!$this->clock->expired($t['expires_at'])&&hash_equals($t['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH'))&&hash_equals($t['token_hash'],$this->crypto->digest($terminalToken))&&(int)$t['enabled']===1&&(int)$t['pin_version']===(int)$t['current_pin_version'],'ACCESS_REVOKED','Terminal access ended. Sign in again.',401);
            $this->gate->check([...$u,'scope'=>'pos','auth_session_id'=>(int)$r['id']],['cashier','lead','kitchen'],false,false,true);
        }
        if($r['scope']==='normal')$this->gate->check($u,Gate::ROLES);
        if(!$poll)$this->db->update('authentication_sessions',(int)$r['id'],['last_activity'=>$this->clock->now()]);
        return [...$u,'factor_at'=>$r['factor_at'],'auth_session_id'=>(int)$r['id'],'scope'=>$r['scope'],'terminal_id'=>$t['id']??null,'session_idle_until'=>gmdate('Y-m-d H:i:s',($poll ? strtotime($r['last_activity'].' UTC') : $this->clock->timestamp())+$idle),'session_expires_at'=>$r['expires_at']];
    }
    /** Only TerminalAccess issues this after checking the device and the PIN under lock. */
    public function posSession(array $u,string $context,int $terminal,int $pinVersion):array {
        Problem::require($this->db->inTransaction(),'SESSION','POS sessions require a transaction.',500);
        $s=$this->session($u,'pos',$context);
        $this->db->insert('pos_sessions',['id'=>$s['session_id'],'terminal_id'=>$terminal,'pin_version'=>$pinVersion]);
        return $s;
    }
    public function login(array $data,string $context,string $ip):array{
        $errors=[];
        if(!is_string($data['username']??null)||trim($data['username'])==='')$errors['username']='Enter your username.';
        if(!is_string($data['password']??null)||$data['password']==='')$errors['password']='Enter your password.';
        if($errors)throw new Problem('VALIDATION','Complete the highlighted fields.',422,['fields'=>$errors]);
        $name=Input::username($data['username']??'');
        $pass=(string)($data['password']??'');
        $ok=$this->rate->credential('account:'.$name);
        $ok=$this->rate->credential('ip:'.$ip,30)&&$ok;
        Problem::require($ok,'LOGIN_THROTTLED','Too many sign-in attempts. Wait fifteen minutes before trying again.',429);
        $u=$this->db->one('SELECT * FROM staff WHERE username=?',[$name]);
        // A real Argon2id verifier for unknown usernames avoids a cheap timing oracle.
        $dummy='$argon2id$v=19$m=65536,t=3,p=1$b2ZmbGluZWR1bW15c2FsdA$NA05zmeQNl/a1rWKTPFuWNeCUuVMX7aGIDUeeDn+mX4';
        $valid=$this->crypto->passwordMatches($pass,$u['password_hash']??$dummy);
        Problem::require($valid&&$u!==null,'INVALID_LOGIN','The username or password is incorrect.',401);
        Problem::require($u['status']!=='pending','ACCOUNT_PENDING',$u['email_verified_at']!==null?'Your email is verified. A Business Owner must approve your account before you can sign in.':'Complete email verification before signing in.',403);
        Problem::require($u['status']==='active'&&$u['email_verified_at']!==null&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'INVALID_LOGIN','Account access is unavailable. Contact a Business Owner.',401);
        Problem::require(!DemoOwner::synthetic($u)||DemoOwner::account($this->cfg,$u),
            'DEMO_DISABLED','The local owner simulation is disabled.',403);
        ClassroomAccess::check($this->cfg,$this->db,$u);
        $this->rate->credentialSucceeded('account:'.$name);
        return $this->db->transaction(function()use($u,$context){
            $this->audit->record((int)$u['id'],'login.password_verified','staff:'.$u['id']);
            $locked=$this->db->record('staff',(int)$u['id'],true);
            Problem::require((int)$locked['access_version']===(int)$u['access_version']&&$locked['status']==='active','ACCESS_REVOKED','Your account changed. Sign in again.',401);
            // Active, verified legacy accounts can use conventional password access.
            // Pending accounts are never activated here and stored authenticators are retained.
            if($locked['security_ready_at']===null)$this->db->update('staff',(int)$u['id'],['security_ready_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $fresh=$this->gate->check($u,Gate::ROLES,false,true);
            $this->audit->record((int)$u['id'],'login.succeeded','staff:'.$u['id'],['method'=>'password']);
            return [...$this->session($fresh,'normal',$context,$this->clock->now()),'user'=>Gate::publicUser([...$fresh,'factor_at'=>$this->clock->now()])];
        });
    }
    public function finishLogin(array $u,array $proof,string $context):array{
        Problem::require($u['scope']==='preauth','LOGIN_REQUIRED','Start login again.',401);
        $this->factors->verify($u,$proof,$context,'login');
        return $this->db->transaction(function()use($u,$context){
            $fresh=$this->gate->check([...$u,'scope'=>'normal'],['owner','lead'],false,true);
            $this->db->update('authentication_sessions',$u['auth_session_id'],['revoked_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'login.succeeded','staff:'.$u['id']);
            return [...$this->session($fresh,'normal',$context,$this->clock->now()),'user'=>Gate::publicUser($fresh)];
        });
    }
    public function reauthenticate(array $u,array $proof,string $context,string $purpose='reauth',string $ip=''):array{
        Problem::require(($u['scope']??'normal')==='normal','BACKOFFICE_REQUIRED','Sign in with your account password for management access.',403);
        $this->gate->check($u,Gate::ROLES);
        $password=$proof['password']??$proof['current_password']??'';
        if(!is_string($password)||$password==='')throw new Problem('VALIDATION','Enter your password.',422,['fields'=>['password'=>'Enter your password.']]);
        try{$this->verifyCurrentPassword($u,$password,$ip!==''?$ip:'reauth:'.$u['id']);}
        catch(Problem $e){if($e->type==='PASSWORD')throw new Problem('PASSWORD','Your password is incorrect.',403,['fields'=>['password'=>'Your password is incorrect.']]);throw $e;}
        return $this->db->transaction(function()use($u,$context){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $fresh=$this->gate->check($u,Gate::ROLES,false,true);
            $this->db->update('authentication_sessions',$u['auth_session_id'],['revoked_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'account.reauthenticated','staff:'.$u['id'],['method'=>'password']);
            return [...$this->session($fresh,'normal',$context,$this->clock->now()),'user'=>Gate::publicUser([...$fresh,'factor_at'=>$this->clock->now()]),'message'=>'Password confirmed.'];
        });
    }
    public function logout(?array $u):void{
        if($u){
            $this->db->transaction(function()use($u){
                // Owner removal revokes sessions after taking this same state lock.
                $this->db->lock('SELECT * FROM system_state WHERE id=1');
                $this->db->update('authentication_sessions',$u['auth_session_id'],['revoked_at'=>$this->clock->now()]);
                $this->audit->record((int)$u['id'],'logout','staff:'.$u['id']);
            });
        }
    }
    public function revoke(int $staff):void{
        $this->db->run('UPDATE pos_credentials SET enabled=0,pin_version=pin_version+1 WHERE id=?',[$staff]);
        $this->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE staff_id=? AND revoked_at IS NULL',[$this->clock->now(),$staff]);
        $this->db->run('UPDATE email_challenges SET consumed_at=? WHERE staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$staff]);
        $this->db->run('UPDATE verification_grants SET consumed_at=? WHERE staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$staff]);
        $this->db->run('UPDATE account_links SET consumed_at=? WHERE staff_id=? AND consumed_at IS NULL',[$this->clock->now(),$staff]);
        // Owner authority is part of each invitation. A password/access change cancels
        // invitations issued by this identity as well as invitations addressed to it.
        $this->db->run("UPDATE account_links SET consumed_at=? WHERE consumed_at IS NULL AND id IN (SELECT link_id FROM owner_invitations WHERE status='pending' AND (invited_by=? OR existing_staff_id=?))",[$this->clock->now(),$staff,$staff]);
    }
    public function invite(array $actor,array $data):array{
        $this->gate->owner($actor);
        $email=Input::email($data['email']??'');
        Input::exactKeys($data,['email','role_id']);
        $role=Input::integer($data['role_id']??3,1,4);
        Problem::require($role===3,'PROFILE','Employee invitations use the Lead Operator profile. Owner invitations require independent governance.',403);
        Problem::require(strtolower($email)!==strtolower($actor['email']),'INVITATION','You cannot invite yourself.');
        // Administrator invitations require a consumed two-owner approval provided by Governance.
        Problem::require($role!==1,'GOVERNANCE_REQUIRED','Request an administrator invitation through governance.',403);
        return $this->db->transaction(function()use($actor,$email,$role){
            $this->gate->owner($actor,true,true);
            return $this->createInvitation($email,$role,false,(int)$actor['id']);
        });
    }
    public function createInvitation(string $email,int $role,bool $owner,?int $inviter):array{
        Problem::require(!$this->db->one('SELECT id FROM staff WHERE email_key=?',[strtolower($email)]),'INVITATION','That email is already reserved.',409);
        $token=Crypto::token();
        $id=$this->db->insert('invitations',['token_hash'=>$this->crypto->digest($token),'email'=>$email,'email_key'=>strtolower($email),'role_id'=>$role,'is_owner'=>$owner?1:0,'invited_by'=>$inviter,'expires_at'=>$this->clock->after(172800),'created_at'=>$this->clock->now()]);
        $this->mail->queue($email,'invitation',['invitation'=>$token,'expires_hours'=>48,'is_owner'=>$owner],null,null,172800);
        $this->audit->record($inviter,'invitation.created','invitation:'.$id,['role_id'=>$role,'owner'=>$owner]);
        return ['invitation_id'=>$id,'message'=>'Invitation queued for the intended email address.'];
    }
    public function register(array $data,string $context,string $ip):array{
        $token=Input::key($data['invitation']??'');
        $email=Input::email($data['email']??'');
        $name=Input::text($data['full_name']??'',100);
        $username=Input::username($data['username']??'');
        Problem::require($this->rate->take('registration:'.$ip,30,3600),'THROTTLED','Please try later.',429);
        $inv=$this->db->one('SELECT * FROM invitations WHERE token_hash=?',[$this->crypto->digest($token)]);
        Problem::require($inv!==null&&$inv['status']==='invited'&&!$this->clock->expired($inv['expires_at'])&&hash_equals($inv['email_key'],strtolower($email)),'INVITATION','The invitation could not be verified.',403);
        $reg=$this->db->transaction(function()use($inv,$name,$username,$context){
            $i=$this->db->record('invitations',(int)$inv['id'],true);
            Problem::require($i['status']==='invited'&&!$this->clock->expired($i['expires_at']),'INVITATION','Invitation unavailable.',403);
            $r=$this->db->one('SELECT * FROM registration_requests WHERE invitation_id=?',[$i['id']]);
            if($r){
                Problem::require(hash_equals($r['context_hash'],$this->crypto->digest($context)),'INVITATION','This invitation is already in an enrollment. Ask the owners to review it.',409);
                return $r;
            }
            Problem::require(!$this->db->one('SELECT id FROM staff WHERE username=? OR email_key=?',[$username,$i['email_key']]),'INVITATION','The identity could not be reserved.',409);
            $id=$this->db->insert('registration_requests',['invitation_id'=>$i['id'],'full_name'=>$name,'username'=>$username,'email'=>$i['email'],'requested_role_id'=>$i['role_id'],'context_hash'=>$this->crypto->digest($context),'created_at'=>$this->clock->now()]);
            return $this->db->record('registration_requests',$id);
        });
        $ch=$this->mail->issue('registration',$reg['email'],$context,$ip,null,(int)$reg['id']);
        return ['registration_id'=>(int)$reg['id'],'challenge_id'=>$ch,'is_owner'=>(int)$inv['is_owner']===1,'profile'=>(int)$inv['is_owner']===1?'owner':'lead','message'=>'Enter the code sent to the invited email.'];
    }
    private function approvedStaffInvitation(array $inv):void {
        Problem::require((int)$inv['is_owner']===0&&$inv['invited_by']!==null,'INVITATION','An approved employee invitation is required.',403);
        $owner=$this->db->record('staff',(int)$inv['invited_by'],true);
        Problem::require((int)$owner['is_owner']===1&&$owner['status']==='active'&&$owner['security_ready_at']!==null&&($owner['quarantine_until']===null||$this->clock->expired($owner['quarantine_until'])),'INVITATION','The approving owner is no longer eligible. Request a new invitation.',403);
    }
    /** Never called by the browser directly; a verified enrollment transaction owns it. */
    private function enrollmentPin(int $staff,string $pin,string $confirmation):void {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Enrollment PIN requires a verified transaction.',500);
        TerminalAccess::validatePin($pin);
        Problem::require($pin===$confirmation,'PIN','The two PINs do not match.');
        $hash=password_hash($this->crypto->digest('pos-pin:'.$staff.':'.$pin),PASSWORD_ARGON2ID,['memory_cost'=>65536,'time_cost'=>3,'threads'=>1]);
        $old=$this->db->one('SELECT * FROM pos_credentials WHERE id=?',[$staff]);
        if($old)$this->db->update('pos_credentials',$staff,['pin_hash'=>$hash,'pin_version'=>(int)$old['pin_version']+1,'enabled'=>1,'updated_at'=>$this->clock->now()]);
        else $this->db->insert('pos_credentials',['id'=>$staff,'pin_hash'=>$hash,'updated_at'=>$this->clock->now()]);
    }
    public function finishRegistration(array $data,string $context):array {
        $g=$this->mail->grant((string)($data['proof']??''),'registration',$context);
        $password=(string)($data['password']??'');
        Problem::require($password===(string)($data['confirmation']??''),'PASSWORD','The passwords do not match.');
        $hash=$this->crypto->password($password);
        return $this->db->transaction(function()use($g,$data,$context,$hash){
            $reg=$this->db->record('registration_requests',(int)$g['registration_id'],true);
            $inv=$this->db->record('invitations',(int)$reg['invitation_id'],true);
            Problem::require($reg['created_staff_id']===null&&$inv['status']==='invited'&&!$this->clock->expired($inv['expires_at']),'ENROLLMENT','Enrollment already exists or expired.',409);
            $owner=(int)$inv['is_owner']===1;
            if(!$owner){
                $this->approvedStaffInvitation($inv);
                TerminalAccess::validatePin((string)($data['pin']??''));
                Problem::require(($data['pin']??'')===($data['pin_confirmation']??null),'PIN','The two PINs do not match.');
            }
            $this->mail->grant((string)$data['proof'],'registration',$context,true);
            $id=$this->db->insert('staff',['role_id'=>$inv['role_id'],'full_name'=>$reg['full_name'],'username'=>$reg['username'],'email'=>$inv['email'],'email_key'=>$inv['email_key'],'password_hash'=>$hash,'is_owner'=>$inv['is_owner'],'status'=>$owner?'pending':'active','email_verified_at'=>$this->clock->now(),'security_ready_at'=>$owner?null:$this->clock->now(),'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->db->update('registration_requests',(int)$reg['id'],['created_staff_id'=>$id,'email_verified_at'=>$this->clock->now(),'request_status'=>$owner?'pending_approval':'approved','reviewed_by'=>$owner?null:$inv['invited_by'],'reviewed_at'=>$owner?null:$this->clock->now(),'record_version'=>(int)$reg['record_version']+1]);
            $this->db->update('invitations',(int)$inv['id'],['status'=>'accepted']);
            $u=$this->db->record('staff',$id);
            $this->audit->record($id,'registration.password_set','registration:'.$reg['id']);
            if($owner)return [...$this->session($u,'onboarding',$context),'user'=>Gate::publicUser($u),'factor_kind'=>'webauthn'];
            $this->enrollmentPin($id,(string)$data['pin'],(string)$data['pin_confirmation']);
            $this->audit->record($id,'registration.activated','staff:'.$id,['approved_by'=>$inv['invited_by'],'profile'=>'lead']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your Lead Operator account is ready. Use your own PIN on an owner-enrolled cafe terminal.'],$id);
            return ['user'=>Gate::publicUser($u),'logout'=>true,'message'=>'Your Lead Operator account and personal PIN are ready. Sign in on an enrolled cafe terminal.'];
        });
    }
    public function finishEnrollment(array $u):array{
        Problem::require($u['scope']==='onboarding'&&(int)$u['is_owner']===1,'ENROLLMENT','Owner hardware enrollment is required here. Employees complete their personal PIN setup.',403);
        Problem::require($this->factors->ready($u),'FACTOR','Finish factor enrollment; owners need two different hardware credentials.');
        $this->db->transaction(function()use($u){
            $this->db->update('staff',(int)$u['id'],['security_ready_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'registration.security_ready','staff:'.$u['id']);
            $this->mail->ownersNotice('Staff enrollment awaits independent review',['staff_id'=>$u['id']]);
        });
        return ['message'=>'Email and factor verified. Independent approval is still required.'];
    }
    public function approveRegistration(array $actor,array $data):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $id=Input::id($data['id']??0);
        $decision=Input::choice($data['decision']??'',['approve','reject']);
        return $this->db->transaction(function()use($actor,$id,$decision,$data){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $r=$this->db->record('registration_requests',$id,true);
            Input::version($r,$data['version']??0);
            $inv=$this->db->record('invitations',(int)$r['invitation_id']);
            Problem::require($r['request_status']==='pending_approval'&&$r['created_staff_id']!==null,'REGISTRATION','Registration is not pending approval.',409);
            $u=$this->db->record('staff',(int)$r['created_staff_id'],true);
            Problem::require((int)$actor['id']!==(int)$u['id']&&($inv['invited_by']===null||(int)$actor['id']!==(int)$inv['invited_by']),'SELF_APPROVAL','The final reviewer must differ from the inviter and applicant.',403);
            if((int)$u['is_owner']===1){
                $state=$this->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1');
                Problem::require((int)$state['bootstrap_complete']===1&&$inv['invited_by']!==null,'GOVERNANCE_REQUIRED','Initial owners must complete the local owner sealing ceremony.',403);
            }
            // Elevated invitation itself was governed by two current owners; final reviewer remains independent.
            Problem::require($decision==='reject'||($u['email_verified_at']!==null&&$u['security_ready_at']!==null&&((int)$u['is_owner']===0||$this->factors->ready($u))),'REGISTRATION','Email and authenticator enrollment are required.');
            $this->db->update('staff',(int)$u['id'],['status'=>$decision==='approve'?'active':'rejected','access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->revoke((int)$u['id']);
            $this->db->update('registration_requests',$id,['request_status'=>$decision==='approve'?'approved':'rejected','reviewed_by'=>$actor['id'],'reviewed_at'=>$this->clock->now(),'record_version'=>(int)$r['record_version']+1]);
            $this->audit->record((int)$actor['id'],'registration.'.$decision,'staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Registration '.$decision],(int)$u['id']);
            return ['message'=>'Registration '.$decision.'.'];
        });
    }
    public function requestReset(array $data,string $context,string $ip):array{
        $identifier=Input::text($data['identifier']??'',254);
        $fake=Crypto::token();
        $result=['challenge_id'=>$fake,'message'=>'If an eligible account matches, a verification email will be sent.'];
        $u=$this->db->one('SELECT * FROM staff WHERE username=? OR email_key=?',[strtolower($identifier),strtolower($identifier)]);
        if(!$this->rate->take('reset:ip:'.$ip,30,3600))return $result;
        if($u&&$u['status']==='active'&&$u['email_verified_at']!==null&&$u['security_ready_at']!==null){
            try{
                $result['challenge_id']=$this->mail->issue('password_reset',$u['email'],$context,$ip,$u);
            }
            catch(Problem $e){
                if($e->type!=='THROTTLED')throw $e;
            }
        }
        return $result;
    }
    public function completeReset(array $data,string $context):array{
        $g=$this->mail->grant((string)($data['proof']??''),'password_reset',$context);
        $u=$this->gate->user((int)$g['staff_id']);
        Problem::require($u['status']==='active','RECOVERY','Account recovery is unavailable.',403);
        if((int)$u['is_owner']===1)$this->factors->verify($u,$data['factor']??[],$context,'password_reset',true);
        $password=(string)($data['password']??'');
        Problem::require($password===($data['confirmation']??null),'PASSWORD','Passwords do not match.');
        $hash=$this->crypto->password($password);
        return $this->replacePassword($u,$hash,(string)$data['proof'],'password_reset',$context);
    }
    private function replacePassword(array $u,string $hash,string $proof,string $purpose,string $context):array{
        return $this->db->transaction(function()use($u,$hash,$proof,$purpose,$context){
            $fresh=$this->db->record('staff',(int)$u['id'],true);
            Problem::require((int)$fresh['access_version']===(int)$u['access_version']&&$fresh['status']==='active','RECOVERY','Access changed. Restart verification.',403);
            $this->mail->grant($proof,$purpose,$context,true);
            $this->db->update('staff',(int)$u['id'],['password_hash'=>$hash,'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->revoke((int)$u['id']);
            $this->audit->record((int)$u['id'],$purpose.'.completed','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Password changed. All sessions were signed out.'],(int)$u['id']);
            return ['message'=>((int)$u['is_owner']===1?'Password changed. Sign in with your new password and existing owner hardware credential.':'Password changed. Sign in with your new password, then verify email to set a new personal PIN.'),'logout'=>true];
        });
    }
    public function verifyCurrentPassword(array $u, string $password, string $ip): void {
        $scope = 'account:'.$u['username'];
        $allowed = $this->rate->credential($scope);
        $allowed = $this->rate->credential('ip:'.$ip, 30) && $allowed;
        Problem::require($allowed, 'CREDENTIAL_THROTTLED', 'Too many credential attempts. Wait fifteen minutes before trying again.', 429);
        if(!$this->crypto->passwordMatches($password,$u['password_hash']))throw new Problem('PASSWORD','Current password is incorrect.',403,['fields'=>['current_password'=>'Current password is incorrect.']]);
        $this->rate->credentialSucceeded($scope);
    }
    public function requestPasswordChange(array $u,array $data,string $context,string $ip):array{
        $this->verifyCurrentPassword($u, (string)($data['current_password'] ?? ''), $ip);
        if((int)$u['is_owner']===1)$this->factors->verify($u,$data['factor']??[],$context,'password_change');
        return ['challenge_id'=>$this->mail->issue('password_change',$u['email'],$context,$ip,$u),'message'=>'Verification sent to your existing email.'];
    }
    public function completePasswordChange(array $u,array $data,string $context):array{
        $g=$this->mail->grant((string)($data['proof']??''),'password_change',$context);
        if((int)$u['is_owner']===1)Problem::require(strtotime($g['expires_at'].' UTC')-$this->clock->timestamp()>300,'REAUTH_REQUIRED','Restart password-change verification; the owner hardware-authentication window expired.',428);
        Problem::require((int)$g['staff_id']===(int)$u['id'],'PROOF','Incorrect account.',403);
        $p=(string)($data['password']??'');
        Problem::require($p===($data['confirmation']??null),'PASSWORD','Passwords do not match.');
        return $this->replacePassword($u,$this->crypto->password($p),(string)$data['proof'],'password_change',$context);
    }
    public function requestEmailChange(array $u,array $data,string $context,string $ip):array{
        $this->verifyCurrentPassword($u, (string)($data['current_password'] ?? ''), $ip);
        if((int)$u['is_owner']===1)$this->factors->verify($u,$data['factor']??[],$context,'email_change');
        $email=Input::email($data['new_email']??'');
        Problem::require(!$this->db->one('SELECT id FROM staff WHERE email_key=?',[strtolower($email)]),'EMAIL','This email cannot be used.',409);
        $payload=['new_email'=>$email,'request'=>Crypto::token()];
        $old=$this->mail->issue('email_old',$u['email'],$context,$ip,$u,null,$payload);
        $new=$this->mail->issue('email_new',$email,$context,$ip,$u,null,$payload);
        return ['old_challenge_id'=>$old,'new_challenge_id'=>$new,'message'=>'Verify both the current and proposed addresses.'];
    }
    public function completeEmailChange(array $u,array $data,string $context):array{
        if((int)$u['is_owner']===1)$this->factors->verify($u,$data['factor']??[],$context,'email_change');
        return $this->db->transaction(function()use($u,$data,$context){
            $fresh=$this->db->record('staff',(int)$u['id'],true);
            $old=$this->mail->grant((string)($data['old_proof']??''),'email_old',$context,true);
            $new=$this->mail->grant((string)($data['new_proof']??''),'email_new',$context,true);
            Problem::require((int)$old['staff_id']===(int)$u['id']&&(int)$new['staff_id']===(int)$u['id']&&hash_equals($old['payload'],$new['payload'])&&(int)$fresh['access_version']===(int)$u['access_version'],'PROOF','Email proofs do not match this request.',403);
            $payload=json_decode($new['payload'],true);
            $email=$payload['new_email'];
            $this->db->update('staff',(int)$u['id'],['email'=>$email,'email_key'=>strtolower($email),'email_verified_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->revoke((int)$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your email was changed. Contact the business owners if unexpected.']);
            $this->mail->queue($email,'security_notice',['event'=>'This is now your verified email.'],(int)$u['id']);
            $this->audit->record((int)$u['id'],'email.changed','staff:'.$u['id']);
            return ['message'=>'Email changed. Sign in again.','logout'=>true];
        });
    }
    /** Resume an interrupted restricted enrollment, never a normal login or account activation. */
    public function requestEnrollmentResume(array $d,string $context,string $ip):array {
        $name=Input::username($d['username']??'');
        $allowed=$this->rate->credential('account:'.$name);
        $allowed=$this->rate->credential('ip:'.$ip,30)&&$allowed;
        Problem::require($allowed,'CREDENTIAL_THROTTLED','Wait fifteen minutes before trying again.',429);
        $u=$this->db->one('SELECT * FROM staff WHERE username=?',[$name]);
        $eligible=$u&&$u['email_verified_at']!==null&&($u['status']==='pending'||($u['status']==='active'&&$u['security_ready_at']===null));
        $dummy='$argon2id$v=19$m=65536,t=3,p=1$b2ZmbGluZWR1bW15c2FsdA$NA05zmeQNl/a1rWKTPFuWNeCUuVMX7aGIDUeeDn+mX4';
        $valid=$this->crypto->passwordMatches((string)($d['password']??''),$u['password_hash']??$dummy);
        Problem::require($eligible&&$valid,'ENROLLMENT','The enrollment could not be resumed.',403);
        $this->rate->credentialSucceeded('account:'.$name);
        if((int)$u['is_owner']===1){
            $st=$this->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1');
            Problem::require(!(int)$st['bootstrap_complete']&&$u['status']==='pending','ENROLLMENT','Use a surviving owner hardware credential or supervised continuity recovery.',403);
        }
        return ['challenge_id'=>$this->mail->issue('enrollment_resume',$u['email'],$context,$ip,$u),'is_owner'=>(int)$u['is_owner']===1,'message'=>'Verify the email again to resume the restricted enrollment.'];
    }
    public function resumeEnrollment(array $d,string $context):array {
        return $this->db->transaction(function()use($d,$context){
            $g=$this->mail->grant((string)($d['proof']??''),'enrollment_resume',$context,true);
            $u=$this->db->record('staff',(int)$g['staff_id'],true);
            Problem::require($u['status']==='pending'||($u['status']==='active'&&$u['security_ready_at']===null),'ENROLLMENT','This account is not awaiting enrollment.',403);
            if((int)$u['is_owner']===1){
                $st=$this->db->lock('SELECT * FROM system_state WHERE id=1');
                Problem::require(!(int)$st['bootstrap_complete']&&$u['status']==='pending','ENROLLMENT','Protected ownership cannot be resumed through email alone.',403);
            }
            $this->revoke((int)$u['id']);
            if((int)$u['is_owner']===0){
                if($u['status']==='pending'){
                    $reg=$this->db->one('SELECT * FROM registration_requests WHERE created_staff_id=?',[$u['id']]);
                    Problem::require($reg!==null,'ENROLLMENT','An approved invitation is required.',403);
                    $inv=$this->db->record('invitations',(int)$reg['invitation_id'],true);
                    $this->approvedStaffInvitation($inv);
                    $this->db->update('registration_requests',(int)$reg['id'],['request_status'=>'approved','reviewed_by'=>$inv['invited_by'],'reviewed_at'=>$this->clock->now(),'record_version'=>(int)$reg['record_version']+1]);
                }
                $this->enrollmentPin((int)$u['id'],(string)($d['pin']??''),(string)($d['pin_confirmation']??''));
                $this->db->update('staff',(int)$u['id'],['status'=>'active','security_ready_at'=>$this->clock->now(),'access_version'=>(int)$u['access_version']+1,'record_version'=>(int)$u['record_version']+1,'updated_at'=>$this->clock->now()]);
                $this->audit->record((int)$u['id'],'enrollment.resumed_completed','staff:'.$u['id']);
                return ['logout'=>true,'message'=>'Employee enrollment is complete. Sign in with your personal PIN on an enrolled terminal.'];
            }
            $scope=$u['status']==='pending'?'onboarding':'factor_enrollment';
            $this->audit->record((int)$u['id'],'enrollment.resumed','staff:'.$u['id']);
            return [...$this->restrictedSession($u,$scope,$context),'user'=>Gate::publicUser($u)];
        });
    }
    public function sessions(array $u,array $filters=[]):array{
        return \Eclissi\Core\Page::query($this->db,'id,scope,issued_at,last_activity,expires_at,revoked_at','FROM authentication_sessions','staff_id=?',[$u['id']],'CASE WHEN revoked_at IS NULL AND expires_at>\''.$this->clock->now().'\' THEN 0 ELSE 1 END,id DESC',$filters);
    }
    public function revokeSession(array $u,int $id):void{
        $r=$this->db->record('authentication_sessions',$id);
        Problem::require((int)$r['staff_id']===(int)$u['id'],'FORBIDDEN','Cannot revoke another account through this route.',403);
        $this->db->update('authentication_sessions',$id,['revoked_at'=>$this->clock->now()]);
        $this->audit->record((int)$u['id'],'session.revoked','session:'.$id);
    }
    public function users(array $actor):array{
        $this->gate->check($actor,['administrator','owner']);
        $users=$this->db->rows('SELECT s.id,s.full_name,s.username,s.email,s.role_id,r.name AS role_name,s.status,s.is_owner,s.security_ready_at,s.quarantine_until,s.record_version FROM staff s JOIN roles r ON r.id=s.role_id ORDER BY s.id');
        $regs=$this->db->rows("SELECT rr.*,i.invited_by FROM registration_requests rr JOIN invitations i ON i.id=rr.invitation_id WHERE rr.request_status='pending_approval'");
        foreach($users as &$u){$public=Gate::publicUser($this->gate->user((int)$u['id']));$u['role']=$public['role'];$u['role_name']=$public['profile_label'];}unset($u);
        return ['users'=>$users,'registrations'=>$regs];
    }
}
