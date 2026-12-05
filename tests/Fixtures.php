<?php
declare(strict_types=1);
namespace EclissiTests;
require_once __DIR__.'/SqlitePdoDriver.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Clock,Migrator,Crypto};
use Eclissi\Security\FactorProvider;

final class TestClock extends Clock {public int $time=1792458000;public function timestamp():int{return $this->time;}public function advance(int $n=31):void{$this->time+=$n;}}
/** TEST DOUBLE ONLY. The production factory always constructs LibraryFactors. */
final class TestFactors implements FactorProvider {
    public function totpSecret():string{return 'JBSWY3DPEHPK3PXP';}
    public function totpUri(string $s,string $email):string{return 'otpauth://totp/ECIPOMS:'.rawurlencode($email).'?secret='.$s.'&issuer=ECIPOMS';}
    public function totpStep(string $s,string $code,int $timestamp,int $lastStep):?int{return $code==='123456'&&intdiv($timestamp,30)>$lastStep?intdiv($timestamp,30):null;}
    public function creationOptions(array $u,array $sources):array{return ['challenge'=>Crypto::token(),'rp'=>['id'=>'localhost'],'user'=>['id'=>base64_encode((string)$u['id'])]];}
    public function requestOptions(array $u,array $sources):array{return ['challenge'=>Crypto::token()];}
    public function verifyCreation(array $u,array $options,array $credential):array {throw new \RuntimeException('Real WebAuthn registration requires vendor integration tests.');}
    public function verifyAssertion(array $u,array $options,array $credential,string $json):string {if(($credential['test_verified']??false)!==true)throw new \RuntimeException('Test assertion refused.');return $json;}
}
final class Fixture {
    public Application $app;public TestClock $clock;public Config $worker;public array $users=[];
    public function __construct(string $path=':memory:'){
        $this->clock=new TestClock();$kp=sodium_crypto_box_keypair();$v=['APP_ENV'=>'test','APP_ORIGIN'=>'http://localhost:8080','WEBAUTHN_RP_ID'=>'localhost','DEPLOYMENT_EPOCH'=>Crypto::token(),'BUSINESS_NAME'=>'Eclissi Cafe - Test','BUSINESS_ADDRESS'=>'Synthetic test records','BILLING_MODE'=>'demo','BILLING_PROFILE_VERSION'=>'demo-1','INVOICE_PREFIX'=>'TEST','PENALTY_PER_PIECE'=>'25.00','VAT_REGISTERED'=>'0'];
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY']as $k)$v[$k]=base64_encode(random_bytes(32));$v['OUTBOX_PUBLIC_KEY']=base64_encode(sodium_crypto_box_publickey($kp));
        $cfg=new Config($v);$this->worker=new Config(['OUTBOX_PRIVATE_KEY'=>base64_encode(sodium_crypto_box_secretkey($kp)),'MAIL_TRANSPORT'=>'file','MAIL_SINK_DIR'=>sys_get_temp_dir().'/ec-ipoms-mail-test-'.bin2hex(random_bytes(5))]);
        $db=new Database(extension_loaded('pdo_sqlite')?new SqlitePdoDriver($path):new SqliteFfiDriver($path));Migrator::migrate($db,$cfg);$this->app=new Application($cfg,$db,$this->clock,new TestFactors());
        // These are pre-existing accounts. Keep their original long credential to
        // prove that policy updates never lock existing users out of login/reauth.
        $hash=password_hash('A reliable test passphrase 456!',PASSWORD_ARGON2ID,['memory_cost'=>65536,'time_cost'=>3,'threads'=>1]);
        foreach([['owner1',1,1],['owner2',1,1],['cashier',2,0],['lead',3,0],['kitchen',4,0],['admin',1,0]]as [$name,$role,$owner]){
            $id=$db->insert('staff',['full_name'=>ucfirst($name).' Test','username'=>$name,'email'=>$name.'@example.test','email_key'=>$name.'@example.test','password_hash'=>$hash,'role_id'=>$role,'is_owner'=>$owner,'status'=>'active','email_verified_at'=>$this->clock->now(),'security_ready_at'=>$this->clock->now(),'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            if(!$owner)$db->insert('authenticators',['staff_id'=>$id,'kind'=>'totp','label'=>'Test fixture','secret_ciphertext'=>$this->app->crypto->encrypt('JBSWY3DPEHPK3PXP','totp:'.$id),'status'=>'verified','created_at'=>$this->clock->now(),'verified_at'=>$this->clock->now()]);
            else for($i=0;$i<2;$i++)$db->insert('authenticators',['staff_id'=>$id,'kind'=>'webauthn','label'=>'Test double '.$i,'credential_hash'=>hash('sha256',$name.':'.$i),'source_json'=>'{}','status'=>'verified','aaguid'=>'test-only','hardware_eligible'=>1,'created_at'=>$this->clock->now(),'verified_at'=>$this->clock->now()]);
            $this->users[$name]=$id;
        }
    }
    public function actor(string $name):array{return [...$this->app->gate->user($this->users[$name]),'factor_at'=>$this->clock->now()];}
    /** Explicit synthetic roster setup for non-roster regression scenarios. */
    public function registerDiners(int $session,string $prefix='Synthetic diner'):array {
        $db=$this->app->db;$old=$db->rows('SELECT * FROM dining_diners WHERE session_id=? ORDER BY slot_number',[$session]);if($old)return $old;
        $s=$db->record('dining_sessions',$session);$names=[];
        foreach($db->rows('SELECT * FROM session_entitlements WHERE session_id=? ORDER BY id',[$session])as $e)for($n=0;$n<(int)$e['participants'];$n++)$names[]=['entitlement_id'=>(int)$e['id'],'display_name'=>$prefix.' '.(count($names)+1)];
        return $this->app->sessions->saveDiners($this->actor('lead'),['session_id'=>$session,'version'=>$s['record_version'],'diners'=>$names])['diners'];
    }
    public function dinerIds(int $session,string $kind='wings'):array {
        $rows=$this->app->db->rows('SELECT d.id,e.includes_rice,e.includes_drinks,e.includes_fries FROM dining_diners d JOIN session_entitlements e ON e.id=d.entitlement_id WHERE d.session_id=? ORDER BY d.id',[$session]);
        $eligible=$kind==='wings'?$rows:array_values(array_filter($rows,static fn($r)=>(int)$r['includes_'.$kind]===1));
        // Negative entitlement tests deliberately select the group's actual diners.
        return array_map(static fn($r)=>(int)$r['id'],$eligible?:$rows);
    }
    public function approve(string $who,string $action,int $target,int $version,array $payload,?array $signers=null):array {
        $p=$this->app->governance->propose($this->actor($who),['action'=>$action,'target_id'=>$target,'target_version'=>$version,'payload'=>$payload,'reason'=>'Test independently reviewed correction']);
        $signers??=((int)$p['quorum']===2?['owner1','owner2']:['owner2']);
        foreach($signers as $signer){$u=$this->actor($signer);if($u['is_owner']){$c=$this->app->factors->webOptions($u,'test-context','get','approval:'.$p['id'].':'.$p['payload_hash']);$proof=['challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode($signer.':0'),'+/','-_'),'='),'test_verified'=>true]];}else {$this->clock->advance();$u=$this->actor($signer);$proof=['code'=>'123456'];}$this->app->governance->decide($u,(int)$p['id'],'approve',$proof,'test-context');}
        return $p;
    }
    public function mailCode(string $id):string{
        $j=$this->app->db->one('SELECT * FROM email_outbox WHERE challenge_id=?',[$id]);$raw=sodium_crypto_box_seal_open(base64_decode($j['ciphertext']),sodium_crypto_box_keypair_from_secretkey_and_publickey($this->worker->key('OUTBOX_PRIVATE_KEY'),$this->app->config->key('OUTBOX_PUBLIC_KEY')));return json_decode($raw,true)['details']['code'];
    }
}
