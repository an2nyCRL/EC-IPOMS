<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Config,Crypto,Clock,Problem,Audit,Input};
/** Initial owner control has a one-time, local sealing step; there is no web superuser bypass. */
final class BootstrapOwners {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Factors $factors,private Identity $identity,private MailProofs $mail,private Audit $audit) {
    }
    public function manifest():array {
        $state=$this->db->one('SELECT * FROM system_state WHERE id=1');
        Problem::require($state!==null&&!(int)$state['bootstrap_complete'],'BOOTSTRAP_CLOSED','Owner bootstrap is already sealed.',409);
        $owners=$this->db->rows("SELECT id,full_name,email,access_version,security_ready_at FROM staff WHERE is_owner=1 AND status='pending' ORDER BY id");
        Problem::require(count($owners)===2,'OWNERS_PENDING','Exactly two invited owners must complete enrollment before consent.',409);
        foreach($owners as &$u){
            Problem::require($u['security_ready_at']!==null,'ENROLLMENT','Both owners must finish enrollment first.',409);
            $u['credentials']=$this->db->rows("SELECT credential_hash,aaguid FROM authenticators WHERE staff_id=? AND kind='webauthn' AND hardware_eligible=1 AND status='verified' ORDER BY credential_hash",[$u['id']]);
            Problem::require(count($u['credentials'])>=2,'ENROLLMENT','Each owner needs a primary and spare hardware credential.',409);
        }
        $body=['schema'=>1,'epoch'=>$this->cfg->get('DEPLOYMENT_EPOCH'),'owners'=>$owners];
        return ['manifest'=>$body,'hash'=>hash('sha256',Crypto::canonical($body))];
    }
    public function consent(array $u,array $data,string $context):array {
        Problem::require($u['scope']==='onboarding'&&(int)$u['is_owner']===1,'FORBIDDEN','Owner onboarding is required.',403);
        $m=$this->manifest();
        Problem::require(hash_equals($m['hash'],(string)($data['hash']??'')),'MANIFEST','Ownership manifest changed. Review the current version.',409);
        $this->factors->verify($u,$data['factor']??[],$context,'bootstrap:'.$m['hash']);
        return $this->db->transaction(function()use($u,$m){
            $check=$this->manifest();
            Problem::require(hash_equals($m['hash'],$check['hash']),'MANIFEST','Manifest changed during consent.',409);
            $r=$this->db->one('SELECT id FROM bootstrap_consents WHERE staff_id=?',[$u['id']]);
            $values=['staff_id'=>$u['id'],'access_version'=>$u['access_version'],'manifest_hash'=>$m['hash'],'created_at'=>$this->clock->now()];
            if($r)$this->db->update('bootstrap_consents',(int)$r['id'],$values);
            else $this->db->insert('bootstrap_consents',$values);
            $this->audit->record((int)$u['id'],'bootstrap.consent','ownership:'.$m['hash']);
            return ['message'=>'Hardware-authenticated consent recorded. The local owner-controlled seal command is still required.'];
        });
    }
    /** CLI only; hardware_evidence lists separately witnessed primary/spare physical devices. */
    public function seal(array $witness):array {
        Problem::require(PHP_SAPI==='cli','FORBIDDEN','Sealing is a local administrative operation.',403);
        return $this->db->transaction(function()use($witness){
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            $m=$this->manifest();
            Problem::require(($witness['manifest_hash']??'')===$m['hash'],'MANIFEST','Witness the exact current ownership manifest.');
            Input::text($witness['hardware_evidence']??'',255);
            foreach($m['manifest']['owners']as $owner){
                $u=$this->db->record('staff',(int)$owner['id'],true);
                $c=$this->db->one('SELECT * FROM bootstrap_consents WHERE staff_id=?',[$u['id']]);
                Problem::require($c!==null&&hash_equals($m['hash'],$c['manifest_hash'])&&(int)$c['access_version']===(int)$u['access_version']&&strtotime($c['created_at'].' UTC')>$this->clock->timestamp()-1800,'CONSENT','Both owners need fresh consent to this exact manifest.');
            }
            foreach($m['manifest']['owners']as $owner){
                $this->db->update('staff',(int)$owner['id'],['status'=>'active','access_version'=>(int)$owner['access_version']+1,'record_version'=>2,'updated_at'=>$this->clock->now()]);
                $this->identity->revoke((int)$owner['id']);
                $this->db->run("UPDATE registration_requests SET request_status='approved',reviewed_at=? WHERE created_staff_id=?",[$this->clock->now(),$owner['id']]);
            }
            $this->db->update('system_state',1,['bootstrap_complete'=>1]);
            $this->audit->record(null,'bootstrap.sealed','ownership:'.$m['hash'],['hardware_evidence'=>$witness['hardware_evidence']]);
            $this->mail->ownersNotice('Owner bootstrap sealed. No developer production account was created.');
            return ['message'=>'Ownership sealed. Both owners sign in normally with their own passwords and hardware credentials.'];
        });
    }
}
