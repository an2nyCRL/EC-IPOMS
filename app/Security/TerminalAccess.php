<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Input,Problem,Audit};

/** Device authorization is a revocable browser bearer credential, NOT personal MFA.
 * PIN sessions are a distinct least-privilege scope. This service never upgrades one
 * into a Back Office session and never discloses or assigns another person's PIN. */
final class TerminalAccess {
    public const IDLE_SECONDS=120;
    public const SESSION_SECONDS=28800;
    public const DEVICE_SECONDS=2592000;
    public const ROUTES=[
        'GET /api/service/tables','POST /api/service/tables/close',
        'GET /api/service/kitchen','POST /api/service/kitchen/status',
        'POST /api/orders/service','GET /api/payment-qr','GET /api/reports/options',
        'GET /api/inventory/purchase-orders','POST /api/inventory/purchase-orders/save',
        'POST /api/inventory/purchase-orders/transition','POST /api/inventory/purchase-orders/receive',
        'POST /api/inventory/lots/save','POST /api/inventory/count/apply',
        'POST /api/auth/activity','GET /api/dashboard','GET /api/menu','GET /api/flavors',
        'GET /api/orders','GET /api/order','POST /api/orders','POST /api/orders/status',
        'POST /api/payments/status','POST /api/orders/edit','POST /api/orders/cancel',
        'POST /api/orders/discount','POST /api/orders/buyer','POST /api/payments','POST /api/invoices',
        'GET /api/billing/verification-guide','POST /api/orders/discount-review','GET /api/orders/discount-review','POST /api/orders/discount-review/execute',
        'GET /api/invoice','GET /api/invoice/pdf','GET /api/billing/settings','POST /api/invoices/qr','POST /api/invoices/qr-render',
        'GET /api/sessions','GET /api/refills','POST /api/initial/flavors',
        'POST /api/sessions/diners','POST /api/sessions/diner-handoff','POST /api/sessions/diner-name','POST /api/sessions/diner-end',
        'POST /api/initial/status','POST /api/refills','POST /api/refills/status',
        'POST /api/sessions/end','POST /api/sessions/release',
        'GET /api/penalties','GET /api/penalties/candidates','GET /api/penalty','POST /api/penalties',
        'GET /api/approvals','POST /api/approvals',
        'GET /api/inventory/receipt-image','POST /api/catalog/availability','POST /api/orders/refresh-totals',
        'GET /api/inventory','POST /api/inventory/receive','POST /api/inventory/use','POST /api/inventory/count',
        'POST /api/inventory','POST /api/inventory/edit','POST /api/categories','POST /api/suppliers',
        'GET /api/inventory/reconcile','GET /api/days','POST /api/days/open',
        'GET /api/days/preview','POST /api/days/close','POST /api/reports','POST /api/flavors'
    ];
    public function __construct(private Database $db,private Config $cfg,private Crypto $crypto,
        private Clock $clock,private Gate $gate,private RateLimiter $rate,
        private MailProofs $mail,private Identity $identity,private Audit $audit) {}

    public function terminal(string $token,bool $lock=false):array {
        Problem::require(preg_match('/^[A-Za-z0-9_-]{43}$/D',$token)===1,
            'TERMINAL_REQUIRED','This browser is not an enrolled cafe terminal.',401);
        $sql='SELECT * FROM pos_terminals WHERE token_hash=?';
        $r=$lock?$this->db->lock($sql,[$this->crypto->digest($token)]):$this->db->one($sql,[$this->crypto->digest($token)]);
        Problem::require($r&&$r['revoked_at']===null&&!$this->clock->expired($r['expires_at'])
            &&hash_equals($r['epoch'],$this->cfg->get('DEPLOYMENT_EPOCH')),
            'TERMINAL_REQUIRED','Terminal authorization ended. Ask a Business Owner to enroll this browser again.',401);
        return $r;
    }
    public function status(string $token):?array {
        try{$r=$this->terminal($token);}catch(Problem){return null;}
        return ['id'=>(int)$r['id'],'label'=>$r['label'],'expires_at'=>$r['expires_at']];
    }
    public function employees(string $token):array {
        $this->terminal($token);
        // Only a trusted device can list selectable operational identities. No emails or hashes.
        return $this->db->rows("SELECT s.id,s.full_name,s.username,r.code AS role FROM staff s
            JOIN roles r ON r.id=s.role_id JOIN pos_credentials p ON p.id=s.id
            WHERE s.status='active' AND s.is_owner=0 AND r.code IN ('cashier','lead','kitchen')
            AND s.email_verified_at IS NOT NULL AND s.security_ready_at IS NOT NULL
            AND p.enabled=1 AND (s.quarantine_until IS NULL OR s.quarantine_until<=?)
            ORDER BY s.full_name,s.id",[$this->clock->now()]);
    }
    public function enroll(array $actor,array $data,string $oldToken=''):array {
        $this->gate->check($actor,['administrator','owner'],true);
        Input::exactKeys($data,['label','confirm']);
        $label=Input::text($data['label']??'',100);
        Problem::require(($data['confirm']??false)===true,'CONFIRM','Confirm that this is a business-controlled browser.');
        $token=Crypto::token();
        return $this->db->transaction(function()use($actor,$label,$token,$oldToken){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $this->gate->check($actor,['administrator','owner'],true,true);
            // Re-enrollment explicitly revokes the old device grant and its operator sessions.
            $old=$oldToken!==''?$this->db->one('SELECT id FROM pos_terminals WHERE token_hash=?',[$this->crypto->digest($oldToken)]):null;
            if($old)$this->revokeWithin((int)$old['id']);
            $n=$this->db->one('SELECT COUNT(*) AS n FROM pos_terminals WHERE revoked_at IS NULL AND expires_at>?',[$this->clock->now()]);
            Problem::require((int)$n['n']<20,'TERMINAL_LIMIT','Review and revoke unused terminals before adding another.',409);
            $id=$this->db->insert('pos_terminals',['token_hash'=>$this->crypto->digest($token),'label'=>$label,
                'enrolled_by'=>$actor['id'],'epoch'=>$this->cfg->get('DEPLOYMENT_EPOCH'),
                'created_at'=>$this->clock->now(),'expires_at'=>$this->clock->after(self::DEVICE_SECONDS)]);
            $this->audit->record((int)$actor['id'],'terminal.enrolled','terminal:'.$id,['label'=>$label]);
            $this->mail->ownersNotice('POS terminal enrolled',['terminal_id'=>$id,'label'=>$label,'enrolled_by'=>$actor['id']]);
            $this->identity->logout($actor);
            return ['terminal_token'=>$token,'logout'=>true,'message'=>'Terminal enrolled. Management access is signed out. Staff can now use their own PIN.'];
        });
    }
    public function list(array $actor):array {
        $this->gate->check($actor,['administrator','owner']);
        return $this->db->rows('SELECT id,label,enrolled_by,created_at,expires_at,revoked_at FROM pos_terminals ORDER BY CASE WHEN revoked_at IS NULL AND expires_at>? THEN 0 ELSE 1 END,id DESC LIMIT 200',[$this->clock->now()]);
    }
    private function revokeWithin(int $id):void {
        $this->db->update('pos_terminals',$id,['revoked_at'=>$this->clock->now()]);
        $this->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE id IN (SELECT id FROM pos_sessions WHERE terminal_id=?) AND revoked_at IS NULL',[$this->clock->now(),$id]);
    }
    public function revoke(array $actor,array $data):array {
        $this->gate->check($actor,['administrator','owner'],true);
        $id=Input::id($data['id']??0);
        return $this->db->transaction(function()use($actor,$id){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $this->gate->check($actor,['administrator','owner'],true,true);
            $this->db->record('pos_terminals',$id,true);
            $this->revokeWithin($id);
            $this->audit->record((int)$actor['id'],'terminal.revoked','terminal:'.$id);
            $this->mail->ownersNotice('POS terminal revoked',['terminal_id'=>$id,'revoked_by'=>$actor['id']]);
            return ['message'=>'Terminal authorization and its staff sessions were revoked.'];
        });
    }
    public static function validatePin(string $pin):string {
        Problem::require(preg_match('/^[0-9]{6}$/D',$pin)===1,'PIN','Use exactly six digits.');
        Problem::require(!preg_match('/^([0-9])\1{5}$/D',$pin)
            &&!in_array($pin,['012345','123456','234567','345678','456789','987654','876543','765432','654321','543210'],true),
            'PIN','Choose a less predictable PIN, not repeated digits or a simple sequence.');
        return $pin;
    }
    private function pinHash(int $id,string $pin):string {
        Problem::require(defined('PASSWORD_ARGON2ID'),'EXTENSION','Argon2id is required.',503);
        return password_hash($this->crypto->digest('pos-pin:'.$id.':'.$pin),PASSWORD_ARGON2ID,
            ['memory_cost'=>65536,'time_cost'=>3,'threads'=>1]);
    }
    public function pinState(array $actor):array {
        $u=$this->gate->check($actor,['cashier','lead','kitchen']);
        $p=$this->db->one('SELECT enabled,pin_version,updated_at FROM pos_credentials WHERE id=?',[$u['id']]);
        return ['enabled'=>(bool)($p['enabled']??false),'updated_at'=>$p['updated_at']??null];
    }
    /** The employee controls their PIN; a current password authorizes this change. */
    public function setPin(array $actor,array $data,string $ip):array {
        Input::exactKeys($data,['current_password','pin','confirmation']);
        $u=$this->gate->check($actor,['cashier','lead','kitchen']);
        $errors=[];
        if(!is_string($data['current_password']??null)||$data['current_password']==='')$errors['current_password']='Enter your current password.';
        if(!is_string($data['pin']??null)||$data['pin']==='')$errors['pin']='Enter your new six-digit PIN.';
        if(!is_string($data['confirmation']??null)||$data['confirmation']==='')$errors['confirmation']='Confirm your PIN.';
        if($errors)throw new Problem('VALIDATION','Complete the highlighted fields.',422,['fields'=>$errors]);
        $this->identity->verifyCurrentPassword($u,$data['current_password'],$ip);
        try{$pin=self::validatePin($data['pin']);}catch(Problem $e){throw new Problem('VALIDATION','Choose a different PIN.',422,['fields'=>['pin'=>$e->getMessage()]]);}
        if(!hash_equals($pin,$data['confirmation']))throw new Problem('VALIDATION','The PINs do not match.',422,['fields'=>['confirmation'=>'The PINs do not match.']]);
        $hash=$this->pinHash((int)$u['id'],$pin);
        return $this->db->transaction(function()use($u,$hash){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $this->gate->check($u,['cashier','lead','kitchen'],false,true);
            $this->savePin((int)$u['id'],$hash);
            $this->audit->record((int)$u['id'],'pos.pin_replaced','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your personal POS PIN changed. Previous terminal sessions were signed out.'],(int)$u['id']);
            return ['message'=>'Your PIN is ready for an enrolled café terminal.'];
        });
    }
    public function requestPin(array $actor,array $data,string $context,string $ip):array {
        $u=$this->gate->check($actor,['cashier','lead','kitchen'],true);
        Input::exactKeys($data,['current_password']);
        $this->identity->verifyCurrentPassword($u,(string)($data['current_password']??''),$ip);
        return ['challenge_id'=>$this->mail->issue('pos_pin',$u['email'],$context,$ip,$u),
            'message'=>'Verify the code sent to your existing email, then choose your personal PIN.'];
    }
    public function completePin(array $actor,array $data,string $context):array {
        $this->gate->check($actor,['cashier','lead','kitchen'],true);
        Input::exactKeys($data,['proof','pin','confirmation']);
        $pin=self::validatePin((string)($data['pin']??''));
        Problem::require($pin===($data['confirmation']??null),'PIN','The two PINs do not match.');
        $hash=$this->pinHash((int)$actor['id'],$pin);
        return $this->db->transaction(function()use($actor,$data,$context,$hash){
            $u=$this->gate->check($actor,['cashier','lead','kitchen'],true,true);
            $g=$this->mail->grant((string)($data['proof']??''),'pos_pin',$context,true);
            Problem::require((int)$g['staff_id']===(int)$u['id'],'PROOF','That proof does not belong to this account.',403);
            $this->savePin((int)$u['id'],$hash);
            $this->audit->record((int)$u['id'],'pos.pin_replaced','staff:'.$u['id']);
            $this->mail->queue($u['email'],'security_notice',['event'=>'Your POS PIN changed. Previous POS sessions were revoked. Contact the business if unexpected.'],(int)$u['id']);
            return ['message'=>'Your PIN is ready. Use Lock / switch staff on an enrolled terminal. The old PIN and POS sessions no longer work.'];
        });
    }
    private function savePin(int $staff,string $hash):void {
        $p=$this->db->one('SELECT * FROM pos_credentials WHERE id=?',[$staff]);
        if($p)$this->db->update('pos_credentials',$staff,['pin_hash'=>$hash,'pin_version'=>(int)$p['pin_version']+1,'enabled'=>1,'updated_at'=>$this->clock->now()]);
        else $this->db->insert('pos_credentials',['id'=>$staff,'pin_hash'=>$hash,'updated_at'=>$this->clock->now()]);
        $this->db->run("UPDATE authentication_sessions SET revoked_at=? WHERE staff_id=? AND scope='pos' AND revoked_at IS NULL",[$this->clock->now(),$staff]);
    }
    /** Isolated disposable demo only; not a web endpoint or production PIN-reset bypass. */
    public function demoPin(int $staff):string {
        Problem::require(PHP_SAPI==='cli'&&$this->cfg->get('APP_ENV')==='development','DEMO_FORBIDDEN','Demo PINs require the development seed.',403);
        $u=$this->gate->user($staff);
        Problem::require(in_array($u['role'],['cashier','lead','kitchen'],true)&&(int)$u['is_owner']===0,'PIN','Operational accounts only.');
        Problem::require(!$this->db->one('SELECT id FROM pos_credentials WHERE id=?',[$staff]),'PIN','A PIN already exists.',409);
        do{$pin=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);try{self::validatePin($pin);break;}catch(Problem){}}while(true);
        $this->savePin($staff,$this->pinHash($staff,$pin));
        return $pin;
    }
    public function unlock(string $device,array $data,string $context,string $ip,?array $previous=null):array {
        Input::exactKeys($data,['staff_id','pin']);
        $terminal=$this->terminal($device);
        // Aggregate budgets persist across staff selection/resends. A PIN never leaves the request.
        $ok=$this->rate->credential('pin-terminal:'.$terminal['id'],30);
        $ok=$this->rate->credential('pin-network:'.$ip,60)&&$ok;
        Problem::require($ok,'PIN_THROTTLED','Too many terminal attempts. Wait fifteen minutes or use the Back Office.',429);
        $staff=Input::id($data['staff_id']??0);
        Problem::require($this->rate->credential('pin-staff:'.$staff,5),'PIN_THROTTLED','Too many PIN attempts. Wait fifteen minutes or use account recovery.',429);
        $pin=(string)($data['pin']??'');
        $u=$this->db->one('SELECT * FROM staff WHERE id=?',[$staff]);
        $p=$this->db->one('SELECT * FROM pos_credentials WHERE id=?',[$staff]);
        $dummy='$argon2id$v=19$m=65536,t=3,p=1$b2ZmbGluZWR1bW15c2FsdA$NA05zmeQNl/a1rWKTPFuWNeCUuVMX7aGIDUeeDn+mX4';
        $valid=password_verify($this->crypto->digest('pos-pin:'.$staff.':'.$pin),$p['pin_hash']??$dummy);
        Problem::require(preg_match('/^[0-9]{6}$/D',$pin)===1&&$valid&&$p&&(int)$p['enabled']===1&&$u
            &&(int)$u['is_owner']===0
            &&$u['status']==='active'&&$u['security_ready_at']!==null&&$u['email_verified_at']!==null
            &&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),
            'INVALID_PIN','The PIN or account access is not valid.',401);
        return $this->db->transaction(function()use($u,$p,$device,$context,$previous){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $t=$this->terminal($device,true);
            $fresh=$this->gate->check($u,['cashier','lead','kitchen'],false,true);
            $credential=$this->db->record('pos_credentials',(int)$u['id'],true);
            Problem::require((int)$credential['enabled']===1&&(int)$credential['pin_version']===(int)$p['pin_version'],'INVALID_PIN','Access changed. Try again.',401);
            // One active operator per enrolled terminal, including concurrent browser contexts.
            foreach($this->db->rows('SELECT session_id.id FROM authentication_sessions session_id JOIN pos_sessions ps ON ps.id=session_id.id WHERE ps.terminal_id=? AND session_id.revoked_at IS NULL',[(int)$t['id']]) as $old){
                $this->db->run('UPDATE authentication_sessions SET revoked_at=? WHERE id=?',[$this->clock->now(),$old['id']]);
            }
            if($previous)$this->identity->logout($previous);
            $issued=$this->identity->posSession($fresh,$context,(int)$t['id'],(int)$p['pin_version']);
            $this->audit->record((int)$fresh['id'],'pos.unlocked','terminal:'.$t['id']);
            $this->rate->credentialSucceeded('pin-staff:'.$fresh['id']);
            return [...$issued,'user'=>Gate::publicUser($fresh)];
        });
    }
}
