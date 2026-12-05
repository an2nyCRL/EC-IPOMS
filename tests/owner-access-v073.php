<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,Driver,Migrator,Problem};
use Eclissi\Http\Kernel;
use Eclissi\Security\{MailWorker,OwnerAccess,TerminalAccess};
use Eclissi\Tools\Installer;
use EclissiTests\{Fixture,SqlitePdoDriver,TestClock,TestFactors};

const OA_PASSWORD='A reliable test passphrase 456!';
const OA_NEW_PASSWORD='NewOwner-739!';
$checks=[];
function oaTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function oaEq(mixed $a,mixed $b):void {if($a!==$b)throw new RuntimeException(json_encode(['actual'=>$a,'expected'=>$b]));}
function oaTrue(bool $v,string $message='Assertion failed'):void {if(!$v)throw new RuntimeException($message);}
function oaDeny(callable $fn,string $code):Problem {
    try{$fn();}catch(Problem $e){oaEq($e->type,$code);return $e;}
    throw new RuntimeException('Expected '.$code);
}
function oaFixture(string $path=':memory:'):Fixture {
    $f=new Fixture($path);$f->app->db->update('system_state',1,['bootstrap_complete'=>1]);return $f;
}
function oaCount(Fixture $f,string $table):int {return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];}
function oaRows(Fixture $f,string $table):array {return $f->app->db->rows('SELECT * FROM '.$table.' ORDER BY id');}
function oaPayloads(Fixture $f,?string $recipient=null):array {
    $items=[];$keys=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    foreach($f->app->db->rows('SELECT * FROM email_outbox WHERE ciphertext IS NOT NULL ORDER BY created_at,id')as $row){
        if($recipient!==null&&$row['recipient']!==$recipient)continue;
        $raw=sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$keys);
        $items[]=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    }
    return $items;
}
function oaToken(Fixture $f,string $email,string $purpose='owner_invite'):string {
    $latest=null;
    foreach(oaPayloads($f,$email)as $p)if($p['purpose']==='account_link'&&$p['details']['action']===$purpose&&(!$latest||$p['details']['link_id']>$latest['details']['link_id']))$latest=$p;
    oaTrue($latest!==null,'No matching encrypted account link.');
    parse_str((string)parse_url($latest['details']['url'],PHP_URL_QUERY),$query);return $query['account_link'];
}
function oaInvite(Fixture $f,string $email='newowner@example.test',string $who='owner1'):array {
    return $f->app->ownerAccess->invite($f->actor($who),['email'=>$email,'reason'=>'Synthetic owner handover request'],'synthetic-owner-ip');
}
function oaNew(string $token,string $username='newowner'):array {
    return ['token'=>$token,'full_name'=>'Synthetic new owner','username'=>$username,'password'=>OA_NEW_PASSWORD,'confirmation'=>OA_NEW_PASSWORD];
}
function oaComplete(Fixture $f,array $data):array {return $f->app->onboarding->complete($data,'synthetic-link-browser','synthetic-link-ip');}
function oaChange(Fixture $f,string $target,string $operation='demote',string $actor='owner1',string $role='lead'):array {
    $u=$f->app->db->record('staff',$f->users[$target]);
    $d=['id'=>$u['id'],'version'=>$u['record_version'],'operation'=>$operation,'reason'=>'Synthetic ownership handover'];
    if($operation==='demote')$d['role']=$role;
    return $f->app->ownerAccess->access($f->actor($actor),$d);
}
function oaRemove(string $path):void {
    if(is_dir($path)){foreach(scandir($path)as $name)if($name!=='.'&&$name!=='..')oaRemove($path.'/'.$name);rmdir($path);}
    elseif(is_file($path))unlink($path);
}
final class OaDriver implements Driver {
    public array $queries=[];public array $transactions=[];private ?int $trace=null;public ?string $fail=null;public bool $mysql=false;public bool $mailOnly=false;
    public function __construct(private Driver $inner){}
    public function execute(string $sql,array $params=[]):array {
        $this->queries[]=$sql;
        if($this->trace!==null)$this->transactions[$this->trace][]=$sql;
        if($this->fail!==null&&str_contains($sql,$this->fail))throw new RuntimeException('Synthetic transaction failure');
        if($this->mailOnly&&(str_contains($sql,'password_hash')||preg_match('/SELECT\s+\*\s+FROM\s+`?(staff|roles|owner_invitations|staff_signups)`?\b/i',$sql)))throw new RuntimeException('Mail worker attempted a secret or unrestricted identity read.');
        $translated=preg_replace('/ FOR UPDATE$/','',$sql);
        // Preserve the original MySQL SQL in the trace while using disposable SQLite.
        $translated=preg_replace('/^INSERT INTO rate_limits (.*) ON DUPLICATE KEY UPDATE id=id$/','INSERT OR IGNORE INTO rate_limits $1',$translated);
        return $this->inner->execute($translated,$params);
    }
    public function lastId():int{return $this->inner->lastId();}
    public function begin():void{$this->inner->begin();$this->transactions[]=[];$this->trace=array_key_last($this->transactions);}
    public function commit():void{$this->inner->commit();$this->trace=null;}
    public function rollback():void{$this->inner->rollback();$this->trace=null;}
    public function dialect():string{return $this->mysql?'mysql':$this->inner->dialect();}
}
function oaTraceApplication(Fixture $f):array {
    $driver=new OaDriver($f->app->db->driver);$driver->mysql=true;
    return [new Application($f->app->config,new Database($driver),$f->clock,new TestFactors()),$driver];
}
function oaStateFirst(OaDriver $driver,string $path):void {
    $audited=0;
    foreach($driver->transactions as $queries){
        if(!array_filter($queries,fn($sql)=>str_starts_with($sql,'INSERT INTO `audit_events`')))continue;
        $audited++;$state=array_search('SELECT * FROM system_state WHERE id=1 FOR UPDATE',$queries,true);
        oaTrue($state!==false,$path.' has no shared state lock in its audited transaction.');
        foreach($queries as $i=>$sql){
            $protectedWrite=preg_match('/^(UPDATE|INSERT INTO) `?(staff|staff_profiles|authentication_sessions|pos_credentials|pos_terminals|pos_sessions)`?(?:\s|\()/',$sql);
            if(str_ends_with($sql,' FOR UPDATE')||$protectedWrite)oaTrue($i>=$state,$path.' locks or writes an account/session/device before shared state.');
        }
    }
    oaTrue($audited>0,$path.' did not execute an audited account transaction.');
}

// Two real PHP processes attempt self-removal against one disposable SQLite cafe.
if(($argv[1]??'')==='--concurrent-leave'){
    $dir=$argv[2];$id=(int)$argv[3];$state=json_decode(file_get_contents($dir.'/state.json'),true,32,JSON_THROW_ON_ERROR);
    $clock=new TestClock();$clock->time=$state['time'];
    $app=new Application(new Config($state['config']),new Database(new SqlitePdoDriver($dir.'/cafe.sqlite')),$clock,new TestFactors());
    $actor=[...$app->gate->user($id),'factor_at'=>$clock->now()];file_put_contents($dir.'/ready-'.$id,'ready');
    $until=microtime(true)+8;while(!is_file($dir.'/go')&&microtime(true)<$until)usleep(10000);
    if(!is_file($dir.'/go'))throw new RuntimeException('Synthetic concurrency barrier expired.');
    try{$result=$app->ownerAccess->access($actor,['id'=>$id,'version'=>1,'operation'=>'demote','role'=>'lead','reason'=>'Concurrent synthetic self leave']);echo json_encode(['ok'=>true,'logout'=>$result['logout']]);}
    catch(Problem $e){echo json_encode(['ok'=>false,'error'=>$e->type]);}
    exit;
}

oaTest('Owner listing is restricted, bounded and omits credential material',function(){
    $f=oaFixture();$a=$f->app;
    foreach(['cashier','lead','kitchen','admin']as $who)oaDeny(fn()=>$a->ownerAccess->list($f->actor($who)),'FORBIDDEN');
    oaDeny(fn()=>$a->ownerAccess->list([...$f->actor('cashier'),'is_owner'=>1,'role'=>'owner']),'FORBIDDEN');
    oaDeny(fn()=>$a->ownerAccess->list([...$f->actor('owner1'),'scope'=>'pos']),'BACKOFFICE_REQUIRED');
    $r=$a->ownerAccess->list($f->actor('owner1'));oaEq($r['active_owner_count'],2);oaEq(count($r['items']),2);oaEq($r['current_staff_id'],$f->users['owner1']);oaEq(count($r['roles']),5);
    foreach($r['items']as $u){oaTrue($u['can_demote']&&$u['can_deactivate']);foreach(['password_hash','contact_ciphertext','token_hash','pin_hash']as $key)oaTrue(!array_key_exists($key,$u));}
    oaEq($r['limits']['items'],100);oaEq($r['limits']['items_total'],2);oaEq($r['limits']['invitations_truncated'],false);
});
oaTest('All owner writes require a current owner and recent password confirmation',function(){
    $f=oaFixture();$a=$f->app;$r=oaInvite($f);$inv=$r['invitation'];$u=$a->db->record('staff',$f->users['owner2']);
    $stale=[...$f->actor('owner1'),'factor_at'=>gmdate('Y-m-d H:i:s',$f->clock->timestamp()-301)];
    foreach([$stale,[...$f->actor('owner1'),'scope'=>'pos'],$f->actor('lead')]as $actor){
        $code=$actor===$stale?'REAUTH_REQUIRED':(($actor['scope']??'')==='pos'?'BACKOFFICE_REQUIRED':'FORBIDDEN');
        oaDeny(fn()=>$a->ownerAccess->invite($actor,['email'=>'another@example.test','reason'=>'Synthetic request'],'ip'),$code);
        oaDeny(fn()=>$a->ownerAccess->revokeInvitation($actor,['id'=>$inv['id'],'version'=>1,'reason'=>'Synthetic revoke']),$code);
        oaDeny(fn()=>$a->ownerAccess->access($actor,['id'=>$u['id'],'version'=>1,'operation'=>'deactivate','reason'=>'Synthetic removal']),$code);
    }
    oaEq(oaCount($f,'owner_invitations'),1);oaEq($a->db->record('staff',$u['id']),$u);
});
oaTest('An invitation binds inviter authority and stores only a digest of its five-minute token',function(){
    $f=oaFixture();$a=$f->app;$owners=oaRows($f,'staff');$r=oaInvite($f);$token=oaToken($f,'newowner@example.test');
    $link=$a->mail->inspectLink($token);$inv=$a->db->record('owner_invitations',$r['invitation']['id']);
    oaEq($r['resend_after_seconds'],60);oaEq($link['purpose'],'owner_invite');oaEq($link['expires_at'],$f->clock->after(300));oaEq($inv['inviter_access_version'],1);
    oaEq($inv['invited_by'],$f->users['owner1']);oaEq($inv['link_id'],$link['id']);oaEq($link['token_hash'],$a->crypto->digest($token));oaEq(oaRows($f,'staff'),$owners);
    foreach(['account_links','owner_invitations','owner_access_history','audit_events','email_outbox']as $table)oaTrue(!str_contains(json_encode(oaRows($f,$table)),$token),'Plaintext token in '.$table);
    $audit=$a->db->one("SELECT * FROM audit_events WHERE action='owner.invited'");oaEq($audit['actor_id'],$f->users['owner1']);
    oaEq(json_decode($audit['payload'],true)['invitation_id'],$inv['id']);oaTrue(!str_contains($audit['payload'],'newowner@example.test'));oaTrue(!array_key_exists('token',$r));
});
oaTest('Opening or scanning a valid owner link is read-only and returns the exact recipient contract',function(){
    $f=oaFixture();$a=$f->app;oaInvite($f);$token=oaToken($f,'newowner@example.test');$links=oaRows($f,'account_links');$staff=oaRows($f,'staff');$history=oaRows($f,'audit_events');
    $expected=['purpose'=>'owner_invite','existing_account'=>false,'email'=>'newowner@example.test','full_name'=>'','username'=>'','invited_by'=>'Owner1 Test','expires_at'=>$f->clock->after(300),'password_min'=>6,'password_max'=>15];
    oaEq($a->onboarding->linkInfo(['token'=>$token],'scanner'),$expected);oaEq($a->onboarding->linkInfo(['token'=>$token],'other-browser'),$expected);
    oaEq(oaRows($f,'account_links'),$links);oaEq(oaRows($f,'staff'),$staff);oaEq(oaRows($f,'audit_events'),$history);
});
oaTest('A new recipient creates one owner without replacing any existing owner or signing in automatically',function(){
    $f=oaFixture();$a=$f->app;$before=oaRows($f,'staff');$state=$a->db->record('system_state',1);oaInvite($f);$token=oaToken($f,'newowner@example.test');
    $result=oaComplete($f,oaNew($token));oaEq($result['logout'],true);oaEq($result['awaiting_approval'],false);oaTrue(!isset($result['session_token']));
    $u=$a->db->one("SELECT * FROM staff WHERE username='newowner'");oaTrue($a->crypto->passwordMatches(OA_NEW_PASSWORD,$u['password_hash']));oaEq([$u['is_owner'],$u['role_id'],$u['status']],[1,1,'active']);oaEq(oaCount($f,'staff'),count($before)+1);
    foreach($before as $row)oaEq($a->db->record('staff',$row['id']),$row);
    oaEq($a->db->record('system_state',1)['bootstrap_complete'],$state['bootstrap_complete']);oaEq(oaCount($f,'authentication_sessions'),0);
    oaEq($a->identity->login(['username'=>'newowner','password'=>OA_NEW_PASSWORD],'new-owner-browser','new-owner-ip')['user']['role'],'owner');
    $e=oaDeny(fn()=>oaComplete($f,oaNew($token)),'INVALID_LINK');oaEq($e->details['purpose'],'owner_invite');oaEq(oaCount($f,'owner_access_history'),1);$a->audit->verify();
});
oaTest('New owner validation reports all empty fields and preserves the usable link',function(){
    $f=oaFixture();oaInvite($f);$token=oaToken($f,'newowner@example.test');$before=oaRows($f,'staff');
    $e=oaDeny(fn()=>oaComplete($f,['token'=>$token,'full_name'=>'','username'=>'','password'=>'','confirmation'=>'']),'VALIDATION');
    $keys=array_keys($e->details['fields']);sort($keys);oaEq($keys,['confirmation','full_name','password','username']);oaEq(oaRows($f,'staff'),$before);oaEq($f->app->mail->inspectLink($token)['consumed_at'],null);
    oaDeny(fn()=>oaComplete($f,[...oaNew($token),'is_owner'=>1]),'INPUT');oaEq(oaCount($f,'owner_access_history'),0);
});
oaTest('Existing active employees prove their current password and retain their identity, password and history',function(){
    $f=oaFixture();$a=$f->app;$id=$f->users['cashier'];$before=$a->db->record('staff',$id);$factors=$a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$id]);
    $a->onboarding->updateProfile($f->actor('cashier'),['version'=>1,'full_name'=>$before['full_name'],'phone'=>'09123456789','emergency_name'=>'Synthetic contact','emergency_relationship'=>'Sibling','emergency_phone'=>'09987654321']);
    $profile=$a->db->record('staff_profiles',$id);$before=$a->db->record('staff',$id);
    $login=$a->identity->login(['username'=>'cashier','password'=>OA_PASSWORD],'existing-browser','existing-ip');$a->terminals->setPin($f->actor('cashier'),['current_password'=>OA_PASSWORD,'pin'=>'693827','confirmation'=>'693827'],'pin-ip');
    oaInvite($f,'cashier@example.test');$token=oaToken($f,'cashier@example.test');$info=$a->onboarding->linkInfo(['token'=>$token],'info');oaEq([$info['existing_account'],$info['full_name'],$info['username']],[true,$before['full_name'],'cashier']);
    oaDeny(fn()=>oaComplete($f,['token'=>$token]),'VALIDATION');oaDeny(fn()=>oaComplete($f,['token'=>$token,'current_password'=>'Incorrect password']),'PASSWORD');
    $rate=$a->db->one('SELECT * FROM rate_limits WHERE id=?',[$a->crypto->digest('credential:account:cashier').':300']);oaEq($rate['count'],1);
    $r=oaComplete($f,['token'=>$token,'current_password'=>OA_PASSWORD]);oaEq($r['logout'],true);$after=$a->db->record('staff',$id);
    foreach(['full_name','username','email','email_key','password_hash','email_verified_at','created_at']as $key)oaEq($after[$key],$before[$key]);oaEq($after['access_version'],$before['access_version']+1);oaEq($after['is_owner'],1);
    oaEq($a->db->record('staff_profiles',$id),$profile);oaEq($a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$id]),$factors);oaEq((int)$a->db->record('pos_credentials',$id)['enabled'],0);
    oaDeny(fn()=>$a->identity->current($login['session_token'],'existing-browser'),'LOGIN_REQUIRED');oaEq(oaCount($f,'staff'),6);$a->audit->verify();
});
oaTest('Existing-account acceptance refuses replacement names, passwords and alternate email fields',function(){
    $f=oaFixture();oaInvite($f,'lead@example.test');$token=oaToken($f,'lead@example.test');$before=$f->app->db->record('staff',$f->users['lead']);
    foreach(['full_name'=>'Changed name','username'=>'replacement','password'=>OA_NEW_PASSWORD,'email'=>'replacement@example.test','confirmation'=>OA_NEW_PASSWORD]as $field=>$value)
        oaDeny(fn()=>oaComplete($f,['token'=>$token,'current_password'=>OA_PASSWORD,$field=>$value]),'INPUT');
    oaEq($f->app->db->record('staff',$before['id']),$before);oaEq($f->app->mail->inspectLink($token)['consumed_at'],null);
});
oaTest('Pending, disabled, unverified, unready, quarantined and unassigned recipients cannot gain ownership',function(){
    foreach([['status'=>'pending'],['status'=>'inactive'],['status'=>'rejected'],['email_verified_at'=>null],['security_ready_at'=>null],['quarantine_until'=>'2099-01-01 00:00:00'],['role_id'=>1]]as $changes){
        $f=oaFixture();$f->app->db->update('staff',$f->users['cashier'],$changes);$before=oaRows($f,'staff');
        oaDeny(fn()=>oaInvite($f,'cashier@example.test'),'OWNER_RECIPIENT');oaEq(oaRows($f,'staff'),$before);oaEq(oaCount($f,'owner_invitations'),0);oaEq(oaCount($f,'account_links'),0);
    }
    $f=oaFixture();oaDeny(fn()=>oaInvite($f,'owner2@example.test'),'OWNER_RECIPIENT');oaDeny(fn()=>oaInvite($f,'owner1@example.test'),'OWNER_RECIPIENT');
});
oaTest('An unfinished signup is not silently promoted and a live owner invitation reserves its email',function(){
    $f=oaFixture();$a=$f->app;
    $a->onboarding->register(['kind'=>'employee','full_name'=>'Pending applicant','username'=>'pendingapplicant','email'=>'pending@example.test','requested_role'=>'cashier'],'signup','signup-ip');
    oaDeny(fn()=>oaInvite($f,'pending@example.test'),'OWNER_RECIPIENT');oaEq(oaCount($f,'staff'),6);
    oaInvite($f);$token=oaToken($f,'newowner@example.test');
    $a->onboarding->register(['kind'=>'employee','full_name'=>'Other applicant','username'=>'unrelatedclaim','email'=>'newowner@example.test','requested_role'=>'cashier'],'signup2','signup-ip2');
    oaEq((int)$a->db->one("SELECT COUNT(*) AS n FROM staff_signups WHERE email_key='newowner@example.test'")['n'],0);oaEq($a->mail->inspectLink($token)['purpose'],'owner_invite');
});
oaTest('Username conflicts roll back redemption and allow correcting the same invitation',function(){
    $f=oaFixture();$a=$f->app;oaInvite($f);$token=oaToken($f,'newowner@example.test');
    $a->onboarding->register(['kind'=>'employee','full_name'=>'Pending username','username'=>'reservedname','email'=>'reserved@example.test','requested_role'=>'cashier'],'signup','signup-ip');
    foreach(['owner1','reservedname']as $username){$e=oaDeny(fn()=>oaComplete($f,oaNew($token,$username)),'VALIDATION');oaTrue(isset($e->details['fields']['username']));oaEq($a->mail->inspectLink($token)['consumed_at'],null);}
    oaComplete($f,oaNew($token,'uniqueowner'));oaEq((int)$a->db->one("SELECT COUNT(*) AS n FROM staff WHERE username='uniqueowner' AND is_owner=1")['n'],1);
});
oaTest('Resending respects cooldown and supersedes every previous link for that mailbox',function(){
    $f=oaFixture();$a=$f->app;$first=oaInvite($f);$old=oaToken($f,'newowner@example.test');oaDeny(fn()=>oaInvite($f),'THROTTLED');
    $f->clock->advance(61);$next=oaInvite($f,'NEWOWNER@example.test','owner2');$token=oaToken($f,'NEWOWNER@example.test');
    oaDeny(fn()=>oaComplete($f,oaNew($old)),'INVALID_LINK');oaEq($a->db->record('owner_invitations',$first['invitation']['id'])['status'],'superseded');oaEq($next['invitation']['status'],'pending');
    oaComplete($f,oaNew($token));oaEq(oaCount($f,'owner_access_history'),1);oaEq($a->db->one("SELECT actor_id FROM audit_events WHERE action='owner.invitation_resent'")['actor_id'],$f->users['owner2']);
});
oaTest('Owner invitations expire at five minutes and invalid links never become public owner setup',function(){
    $f=oaFixture();oaInvite($f);$token=oaToken($f,'newowner@example.test');$f->clock->advance(300);
    $e=oaDeny(fn()=>$f->app->onboarding->linkInfo(['token'=>$token],'info'),'INVALID_LINK');oaEq($e->details,['purpose'=>'owner_invite']);
    oaDeny(fn()=>oaComplete($f,oaNew($token)),'INVALID_LINK');oaEq($f->app->ownerAccess->list($f->actor('owner1'))['invitations'][0]['status'],'expired');
    oaEq(oaDeny(fn()=>$f->app->onboarding->linkInfo(['token'=>Crypto::token(32)],'unknown'),'INVALID_LINK')->details,[]);oaEq(oaCount($f,'staff'),6);
});
oaTest('Revocation checks record version, consumes the link and preserves its history',function(){
    $f=oaFixture();$a=$f->app;$r=oaInvite($f);$id=$r['invitation']['id'];$token=oaToken($f,'newowner@example.test');
    oaDeny(fn()=>$a->ownerAccess->revokeInvitation($f->actor('owner2'),['id'=>$id,'version'=>2,'reason'=>'Wrong version']),'STALE_RECORD');oaEq($a->mail->inspectLink($token)['consumed_at'],null);
    $revoked=$a->ownerAccess->revokeInvitation($f->actor('owner2'),['id'=>$id,'version'=>1,'reason'=>'Invitation sent to the wrong person']);oaEq($revoked['invitation']['status'],'revoked');oaEq($revoked['invitation']['can_revoke'],false);
    oaDeny(fn()=>oaComplete($f,oaNew($token)),'INVALID_LINK');oaDeny(fn()=>$a->ownerAccess->revokeInvitation($f->actor('owner1'),['id'=>$id,'version'=>2,'reason'=>'Again']),'INVITATION_STATE');
    oaEq(oaCount($f,'owner_invitations'),1);oaEq(oaCount($f,'owner_access_history'),0);$a->audit->verify();
});
oaTest('Inviter password changes, demotion and deactivation invalidate outstanding authorization',function(){
    foreach(['password','demote','deactivate']as $change){
        $f=oaFixture();$a=$f->app;oaInvite($f);$token=oaToken($f,'newowner@example.test');
        if($change==='password')$a->onboarding->changePassword($f->actor('owner1'),['current_password'=>OA_PASSWORD,'password'=>OA_NEW_PASSWORD,'confirmation'=>OA_NEW_PASSWORD],'password-ip');
        else oaChange($f,'owner1',$change,'owner2');
        oaDeny(fn()=>oaComplete($f,oaNew($token)),'INVALID_LINK');oaEq($a->ownerAccess->list($f->actor('owner2'))['invitations'][0]['status'],'invalidated');
        oaTrue($a->db->one("SELECT consumed_at FROM account_links WHERE purpose='owner_invite'")['consumed_at']!==null);oaEq(oaCount($f,'staff'),6);
    }
});
oaTest('Recipient password, email or access changes invalidate the invitation without restoring earlier access',function(){
    foreach(['password','email','deactivate']as $change){
        $f=oaFixture();$a=$f->app;oaInvite($f,'cashier@example.test');$token=oaToken($f,'cashier@example.test');
        if($change==='password')$a->onboarding->changePassword($f->actor('cashier'),['current_password'=>OA_PASSWORD,'password'=>OA_NEW_PASSWORD,'confirmation'=>OA_NEW_PASSWORD],'password-ip');
        elseif($change==='email'){$a->onboarding->requestEmailChange($f->actor('cashier'),['current_password'=>OA_PASSWORD,'new_email'=>'changed@example.test'],'email-ip');oaComplete($f,['token'=>oaToken($f,'changed@example.test','email_change')]);}
        else $a->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$f->users['cashier'],'version'=>1,'decision'=>'deactivate']);
        $before=$a->db->record('staff',$f->users['cashier']);oaDeny(fn()=>oaComplete($f,['token'=>$token,'current_password'=>OA_PASSWORD]),'INVALID_LINK');oaEq($a->db->record('staff',$before['id']),$before);oaEq($before['is_owner'],0);
    }
});
oaTest('A transaction failure rolls back the new owner, consumed link, invitation and audit together',function(){
    $f=oaFixture();oaInvite($f);$token=oaToken($f,'newowner@example.test');$before=[];foreach(['staff','owner_invitations','account_links','owner_access_history','audit_events']as $table)$before[$table]=oaRows($f,$table);
    $driver=new OaDriver($f->app->db->driver);$app=new Application($f->app->config,new Database($driver),$f->clock,new TestFactors());$driver->fail='INSERT INTO `owner_access_history`';
    try{$app->onboarding->complete(oaNew($token),'atomic','atomic-ip');throw new RuntimeException('Expected the injected failure.');}catch(RuntimeException $e){oaEq($e->getMessage(),'Synthetic transaction failure');}
    foreach($before as $table=>$rows)oaEq(oaRows($f,$table),$rows);$driver->fail=null;
    $app->onboarding->complete(oaNew($token),'atomic','atomic-ip');oaEq(oaCount($f,'owner_access_history'),1);$app->audit->verify();
});
oaTest('Demotion retains account credentials, contacts and historical ownership while revoking sessions',function(){
    $f=oaFixture();$a=$f->app;$id=$f->users['owner2'];$before=$a->db->record('staff',$id);$factors=$a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$id]);
    $login=$a->identity->login(['username'=>'owner2','password'=>OA_PASSWORD],'old-owner','old-owner-ip');$r=oaChange($f,'owner2','demote','owner1','inventory');$after=$a->db->record('staff',$id);
    oaEq($r['logout'],false);oaEq([$after['is_owner'],$after['role_id'],$after['status']],[0,5,'active']);foreach(['full_name','username','email','email_key','password_hash','created_at']as $key)oaEq($after[$key],$before[$key]);
    oaEq($after['access_version'],2);oaEq($a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$id]),$factors);oaDeny(fn()=>$a->identity->current($login['session_token'],'old-owner'),'LOGIN_REQUIRED');
    $items=array_column($a->ownerAccess->list($f->actor('owner1'))['items'],null,'id');oaEq($items[$id]['role'],'inventory');oaEq($items[$id]['can_demote'],false);oaEq($items[$id]['can_deactivate'],false);
    oaEq(oaCount($f,'staff'),6);oaEq($a->db->record('system_state',1)['bootstrap_complete'],1);$a->audit->verify();
});
oaTest('Deactivated owners receive their personal notice but no later owner-only notices',function(){
    $f=oaFixture();$a=$f->app;oaChange($f,'owner2','deactivate');$before=oaPayloads($f,'owner2@example.test');oaEq(count($before),1);oaTrue(str_contains($before[0]['details']['event'],'deactivated'));
    oaInvite($f);oaEq(oaPayloads($f,'owner2@example.test'),$before);oaEq($a->ownerAccess->list($f->actor('owner1'))['active_owner_count'],1);
    oaDeny(fn()=>$a->identity->login(['username'=>'owner2','password'=>OA_PASSWORD],'inactive','inactive-ip'),'INVALID_LOGIN');
    $r=oaChange($f,'owner2','demote','owner1','cashier');oaEq($r['user']['status'],'inactive');oaEq($r['user']['is_owner'],0);oaEq(oaCount($f,'staff'),6);
});
oaTest('The last usable owner cannot leave when other owner rows are inactive or unverified',function(){
    foreach([['status'=>'inactive'],['email_verified_at'=>null],['security_ready_at'=>null],['quarantine_until'=>'2099-01-01 00:00:00']]as $changes){
        $f=oaFixture();$a=$f->app;$a->db->update('staff',$f->users['owner2'],$changes);$before=oaRows($f,'staff');$r=$a->ownerAccess->list($f->actor('owner1'));oaEq($r['active_owner_count'],1);
        $self=array_column($r['items'],null,'id')[$f->users['owner1']];oaEq([$self['can_demote'],$self['can_deactivate']],[false,false]);
        foreach(['demote','deactivate']as $op)oaDeny(fn()=>oaChange($f,'owner1',$op,'owner1'),'LAST_OWNER');oaEq(oaRows($f,'staff'),$before);oaEq(oaCount($f,'owner_access_history'),0);
    }
});
oaTest('Self leave signs out the departing owner and a stale second leave cannot remove the survivor',function(){
    $f=oaFixture();$a=$f->app;$old=$f->actor('owner2');$result=oaChange($f,'owner1','demote','owner1');oaEq($result['logout'],true);oaEq($result['active_owner_count'],1);
    oaDeny(fn()=>$a->ownerAccess->access($old,['id'=>$old['id'],'version'=>1,'operation'=>'deactivate','reason'=>'Second cached departure']),'LAST_OWNER');
    oaEq($a->db->record('staff',$old['id'])['is_owner'],1);oaEq(oaCount($f,'owner_access_history'),1);
});
oaTest('A sole usable owner can invite a replacement and leave only after that recipient accepts',function(){
    $f=oaFixture();$a=$f->app;$a->db->update('staff',$f->users['owner2'],['status'=>'inactive']);$original=$a->db->record('staff',$f->users['owner1']);
    oaInvite($f);oaDeny(fn()=>oaChange($f,'owner1','demote','owner1'),'LAST_OWNER');
    oaComplete($f,oaNew(oaToken($f,'newowner@example.test')));$r=oaChange($f,'owner1','demote','owner1','lead');oaEq($r['logout'],true);oaEq($r['active_owner_count'],1);
    oaEq($a->db->record('staff',$f->users['owner1'])['password_hash'],$original['password_hash']);oaEq($a->db->record('staff',$f->users['owner2'])['status'],'inactive');
    oaEq($a->db->one("SELECT is_owner FROM staff WHERE username='newowner'")['is_owner'],1);oaEq($a->db->record('system_state',1)['bootstrap_complete'],1);
});
oaTest('Stale owner changes and invalid replacement roles leave the account and history untouched',function(){
    $f=oaFixture();$a=$f->app;$id=$f->users['owner2'];
    foreach(['owner','administrator','invented']as $role)oaDeny(fn()=>$a->ownerAccess->access($f->actor('owner1'),['id'=>$id,'version'=>1,'operation'=>'demote','role'=>$role,'reason'=>'Invalid role']),'VALIDATION');
    oaDeny(fn()=>$a->ownerAccess->access($f->actor('owner1'),['id'=>$id,'version'=>1,'operation'=>'deactivate','reason'=>'']),'VALIDATION');
    oaChange($f,'owner2');$before=$a->db->record('staff',$id);$history=oaRows($f,'owner_access_history');
    oaDeny(fn()=>$a->ownerAccess->access($f->actor('owner1'),['id'=>$id,'version'=>1,'operation'=>'deactivate','reason'=>'Cached change']),'STALE_RECORD');
    oaEq($a->db->record('staff',$id),$before);oaEq(oaRows($f,'owner_access_history'),$history);
});
oaTest('Two simultaneous self-removals serialize and leave exactly one usable owner',function(){
    $dir=sys_get_temp_dir().'/ecipoms-owner-concurrency-'.bin2hex(random_bytes(6));mkdir($dir,0700);$processes=[];
    try{
        $f=oaFixture($dir.'/cafe.sqlite');file_put_contents($dir.'/state.json',json_encode(['config'=>$f->app->config->all(),'time'=>$f->clock->timestamp()]));chmod($dir.'/state.json',0600);
        foreach(['owner1','owner2']as $who){$id=$f->users[$who];$pipes=[];$p=proc_open([PHP_BINARY,__FILE__,'--concurrent-leave',$dir,(string)$id],[1=>['pipe','w'],2=>['pipe','w']],$pipes);oaTrue(is_resource($p));$processes[]=[$p,$pipes,$id];}
        $until=microtime(true)+6;while((!is_file($dir.'/ready-'.$f->users['owner1'])||!is_file($dir.'/ready-'.$f->users['owner2']))&&microtime(true)<$until)usleep(10000);
        oaTrue(is_file($dir.'/ready-'.$f->users['owner1'])&&is_file($dir.'/ready-'.$f->users['owner2']),'Workers did not reach the concurrency barrier.');file_put_contents($dir.'/go','go');$results=[];
        foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);oaEq(proc_close($p),0);oaEq($err,'');$results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);}$processes=[];
        oaEq(count(array_filter($results,fn($r)=>$r['ok'])),1);$loser=array_values(array_filter($results,fn($r)=>!$r['ok']))[0];oaEq($loser['error'],'LAST_OWNER');
        oaEq((int)$f->app->db->one("SELECT COUNT(*) AS n FROM staff WHERE is_owner=1 AND status='active'")['n'],1);oaEq(oaCount($f,'owner_access_history'),1);$f->app->audit->verify();
    }finally{foreach($processes as [$p,$pipes]){if(is_resource($p))proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);}oaRemove($dir);}
});
oaTest('MySQL-shaped mutation SQL locks shared state before staff rows and ownership writes',function(){
    $f=oaFixture();$driver=new OaDriver($f->app->db->driver);$driver->mysql=true;$app=new Application($f->app->config,new Database($driver),$f->clock,new TestFactors());
    $app->ownerAccess->access($f->actor('owner1'),['id'=>$f->users['owner2'],'version'=>1,'operation'=>'deactivate','reason'=>'Lock-order check']);
    $locks=array_values(array_filter($driver->queries,fn($sql)=>str_ends_with($sql,' FOR UPDATE')));oaEq($locks[0],'SELECT * FROM system_state WHERE id=1 FOR UPDATE');
    $state=array_search($locks[0],$driver->queries,true);$write=null;foreach($driver->queries as $i=>$sql)if(str_starts_with($sql,'UPDATE `staff`')){$write=$i;break;}oaTrue($write!==null&&$state<$write);
});
oaTest('Active profile, password, recovery, email and staff-review transactions follow owner lock ordering',function(){
    foreach(['profile','password','reset','email','staff-review']as $operation){
        $f=oaFixture();$token=null;
        if($operation==='reset'){$f->app->onboarding->requestReset(['identifier'=>'owner2'],'trace-reset');$token=oaToken($f,'owner2@example.test','password_reset');}
        [$a,$driver]=oaTraceApplication($f);$actor=$f->actor('owner2');
        if($operation==='profile')$a->onboarding->updateProfile($actor,['version'=>1,'full_name'=>'Owner profile trace','phone'=>'','emergency_name'=>'','emergency_relationship'=>'','emergency_phone'=>'']);
        elseif($operation==='password')$a->onboarding->changePassword($actor,['current_password'=>OA_PASSWORD,'password'=>OA_NEW_PASSWORD,'confirmation'=>OA_NEW_PASSWORD],'trace-password');
        elseif($operation==='reset')$a->onboarding->complete(['token'=>$token,'password'=>OA_NEW_PASSWORD,'confirmation'=>OA_NEW_PASSWORD],'trace-browser','trace-reset-complete');
        elseif($operation==='email')$a->onboarding->requestEmailChange($actor,['current_password'=>OA_PASSWORD,'new_email'=>'trace-new@example.test'],'trace-email');
        else $a->onboarding->reviewStaff($actor,['staff_id'=>$f->users['cashier'],'version'=>1,'decision'=>'role','role'=>'lead']);
        oaStateFirst($driver,'Onboarding '.$operation);$a->audit->verify();
    }
});
oaTest('Password login, reauthentication and logout lock shared state before account or session mutations',function(){
    foreach(['login','reauthenticate','logout']as $operation){
        $f=oaFixture();$context='trace-owner-browser';$actor=null;
        if($operation!=='login'){$login=$f->app->identity->login(['username'=>'owner2','password'=>OA_PASSWORD],$context,'trace-login');$actor=$f->app->identity->current($login['session_token'],$context);}
        [$a,$driver]=oaTraceApplication($f);
        if($operation==='login')$a->identity->login(['username'=>'owner2','password'=>OA_PASSWORD],$context,'trace-login');
        elseif($operation==='reauthenticate')$a->identity->reauthenticate($actor,['password'=>OA_PASSWORD],$context,'reauth','trace-reauth');
        else $a->identity->logout($actor);
        oaStateFirst($driver,'Identity '.$operation);$a->audit->verify();
    }
});
oaTest('Active PIN and terminal device transactions take shared state before staff, credentials and sessions',function(){
    foreach(['set-pin','enroll','revoke','unlock']as $operation){
        $f=oaFixture();$context='trace-device-browser';$terminal=null;
        $login=$f->app->identity->login(['username'=>'owner1','password'=>OA_PASSWORD],$context,'trace-device-login');$owner=$f->app->identity->current($login['session_token'],$context);
        if(in_array($operation,['revoke','unlock'],true))$terminal=$f->app->terminals->enroll($owner,['label'=>'Synthetic trace tablet','confirm'=>true]);
        if($operation==='unlock')$f->app->terminals->setPin($f->actor('cashier'),['current_password'=>OA_PASSWORD,'pin'=>'693827','confirmation'=>'693827'],'trace-pin-setup');
        [$a,$driver]=oaTraceApplication($f);
        if($operation==='set-pin')$a->terminals->setPin($f->actor('cashier'),['current_password'=>OA_PASSWORD,'pin'=>'693827','confirmation'=>'693827'],'trace-pin');
        elseif($operation==='enroll')$a->terminals->enroll($owner,['label'=>'Synthetic trace tablet','confirm'=>true]);
        elseif($operation==='revoke')$a->terminals->revoke($f->actor('owner1'),['id'=>$a->db->one('SELECT id FROM pos_terminals')['id']]);
        else oaEq($a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$f->users['cashier'],'pin'=>'693827'],'trace-pos-browser','trace-pos-ip')['scope'],'pos');
        oaStateFirst($driver,'TerminalAccess '.$operation);$a->audit->verify();
    }
});
oaTest('Employee management and archived governance proposals cannot bypass owner safeguards',function(){
    $f=oaFixture();$a=$f->app;oaDeny(fn()=>$a->onboarding->reviewStaff($f->actor('owner1'),['staff_id'=>$f->users['owner2'],'version'=>1,'decision'=>'deactivate']),'OWNER_PROTECTED');
    oaDeny(fn()=>$a->governance->quarantine($f->actor('owner1'),['staff_id'=>$f->users['owner2'],'reason'=>'Synthetic quarantine']),'OWNER_PROTECTED');
    foreach(['owner.promote','owner.retire']as $action){
        oaDeny(fn()=>$a->governance->propose($f->actor('owner1'),['action'=>$action]),'WORKFLOW_UPDATED');$payload='{"retained":true}';
        $id=$a->db->insert('approval_requests',['requested_by'=>$f->users['owner1'],'action'=>$action,'target_id'=>$f->users['owner2'],'target_version'=>1,'payload'=>$payload,'payload_hash'=>hash('sha256',$payload),'reason'=>'Archived synthetic proposal','quorum'=>2,'owner_only'=>1,'not_before'=>$f->clock->now(),'expires_at'=>$f->clock->after(600),'created_at'=>$f->clock->now()]);$before=$a->db->record('approval_requests',$id);
        oaDeny(fn()=>$a->governance->decide($f->actor('owner2'),$id,'approve',[],'legacy'),'WORKFLOW_UPDATED');oaDeny(fn()=>$a->governance->executeAccount($f->actor('owner1'),$id),'WORKFLOW_UPDATED');oaEq($a->db->record('approval_requests',$id),$before);
        $row=array_column($a->governance->list($f->actor('owner1'),['view'=>'all'])['items'],null,'id')[$id];oaEq([$row['can_decide'],$row['can_execute'],$row['workflow_updated']],[false,false,true]);oaTrue(str_contains($row['execution_note'],'Staff access → Owners'));
    }
    oaEq(oaCount($f,'approval_decisions'),0);oaEq(oaCount($f,'owner_access_history'),0);
});
oaTest('A sealed installation never reopens public owner bootstrap even with zero usable owners',function(){
    $f=oaFixture();$cfg=new Config([...$f->app->config->all(),'BOOTSTRAP_OWNER_EMAIL'=>'original@example.test']);$a=new Application($cfg,$f->app->db,$f->clock,new TestFactors());
    $a->db->run("UPDATE staff SET status='inactive' WHERE is_owner=1");$before=oaRows($f,'staff');$state=$a->db->record('system_state',1);
    oaEq($a->onboarding->options()['owner_setup_allowed'],false);oaDeny(fn()=>$a->onboarding->register(['kind'=>'owner','email'=>'original@example.test','username'=>'replacementowner','full_name'=>'Replacement attempt'],'public','public-ip'),'OWNER_SETUP_CLOSED');
    oaDeny(fn()=>$a->owners->manifest(),'BOOTSTRAP_CLOSED');oaEq($a->db->record('system_state',1),$state);oaEq(oaRows($f,'staff'),$before);
});
oaTest('Mail delivery validates current invitation authority without reading password columns',function(){
    $f=oaFixture();oaInvite($f,'cashier@example.test');$token=oaToken($f,'cashier@example.test');$driver=new OaDriver($f->app->db->driver);$driver->mailOnly=true;
    try{$worker=new MailWorker(new Database($driver),$f->app->config,$f->worker,$f->clock);$r=$worker->run();oaEq($r['retry'],0);oaEq($r['failed'],0);oaEq($r['accepted'],3);
        $messages=glob($f->worker->get('MAIL_SINK_DIR').'/*.eml');$matching=array_values(array_filter($messages,fn($file)=>str_contains(file_get_contents($file),'Accept your Business Owner invitation')));oaEq(count($matching),1);$message=file_get_contents($matching[0]);oaTrue(str_contains($message,$token));oaTrue(str_contains($message,'expires 5 minutes'));oaTrue(!str_contains($message,'Code: '));
    }finally{oaRemove($f->worker->get('MAIL_SINK_DIR'));}
});
oaTest('The mail worker discards a revoked or no-longer-authorized owner link',function(){
    foreach(['revoke','inviter']as $kind){$f=oaFixture();$r=oaInvite($f);$token=oaToken($f,'newowner@example.test');
        if($kind==='revoke')$f->app->ownerAccess->revokeInvitation($f->actor('owner1'),['id'=>$r['invitation']['id'],'version'=>1,'reason'=>'Synthetic cancellation']);
        else $f->app->db->update('staff',$f->users['owner1'],['access_version'=>2]);
        try{$worker=new MailWorker($f->app->db,$f->app->config,$f->worker,$f->clock);$out=$worker->run();oaEq($out['expired'],1);oaEq($out['retry'],0);foreach(glob($f->worker->get('MAIL_SINK_DIR').'/*.eml')as $file)oaTrue(!str_contains(file_get_contents($file),$token));}
        finally{oaRemove($f->worker->get('MAIL_SINK_DIR'));}
    }
});
oaTest('List limits retain current owners first and expose truncation without leaking history secrets',function(){
    $f=oaFixture();$a=$f->app;$template=$a->db->record('staff',$f->users['lead']);unset($template['id']);
    for($i=0;$i<101;$i++){
        $id=$a->db->insert('staff',[...$template,'username'=>'former'.$i,'email'=>'former'.$i.'@example.test','email_key'=>'former'.$i.'@example.test','full_name'=>'Former owner '.$i]);
        $a->db->insert('owner_access_history',['staff_id'=>$id,'actor_id'=>$f->users['owner1'],'operation'=>'demoted','reason'=>'Synthetic retained history','from_role'=>'owner','to_role'=>'lead','from_status'=>'active','to_status'=>'active','previous_access_version'=>1,'new_access_version'=>2,'created_at'=>$f->clock->now()]);
        $a->db->insert('owner_invitations',['email'=>'past'.$i.'@example.test','email_key'=>'past'.$i.'@example.test','invited_by'=>$f->users['owner1'],'inviter_access_version'=>1,'status'=>'revoked','reason'=>'Synthetic history','expires_at'=>$f->clock->now(),'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    }
    $r=$a->ownerAccess->list($f->actor('owner1'));oaEq([count($r['items']),count($r['invitations'])],[100,100]);oaEq([$r['limits']['items_total'],$r['limits']['invitations_total']],[103,101]);oaEq([$r['limits']['items_truncated'],$r['limits']['invitations_truncated']],[true,true]);oaEq(array_column(array_slice($r['items'],0,2),'is_owner'),[1,1]);
    oaTrue(!str_contains(json_encode($r),'password_hash'));oaTrue(!str_contains(json_encode($r),'token_hash'));
});
oaTest('Migration, SQL export and privilege examples retain history without granting the mail worker secrets',function(){
    $f=oaFixture();$a=$f->app;$before=oaRows($f,'staff');$state=$a->db->record('system_state',1);Migrator::migrate($a->db,$a->config);oaEq(oaRows($f,'staff'),$before);oaEq($a->db->record('system_state',1),$state);
    oaEq($a->db->one("SELECT state FROM schema_migrations WHERE id='013_owner_access'")['state'],'applied');oaEq(oaCount($f,'owner_invitations'),0);oaEq(oaCount($f,'owner_access_history'),0);
    $root=dirname(__DIR__);$sql=implode("\n\n",Migrator::tableSql(require $root.'/database/013_owner_access.php','mysql'))."\n";oaEq(file_get_contents($root.'/database/013_owner_access.mysql.sql'),$sql);
    oaTrue(!preg_match('/^\s*(DROP|ALTER|DELETE|UPDATE)\b/m',$sql));
    $grants=file_get_contents($root.'/deployment/privileges.example.sql');oaTrue(str_contains($grants,"GRANT INSERT ON ec_ipoms.owner_access_history TO 'ec_ipoms_app'"));oaTrue(!preg_match('/GRANT [^;]*(UPDATE|DELETE)[^;]*ON ec_ipoms\.owner_access_history/',$grants));
    $mailLines=array_filter(explode("\n",$grants),fn($line)=>str_contains($line,"TO 'ec_ipoms_mail'"));$mailSql=implode("\n",$mailLines);oaTrue(!str_contains($mailSql,'password_hash'));oaTrue(!preg_match('/GRANT SELECT ON ec_ipoms\.(staff|owner_invitations|staff_signups|roles) TO/',$mailSql));
    foreach(['owner_invitations','staff_signups','roles']as $table)oaTrue(str_contains($mailSql,'ON ec_ipoms.'.$table.' TO'));
    $doctor=array_column(Installer::doctor($a->config,$a)['checks'],null,'check');oaEq($doctor['Migration 013_owner_access']['pass'],true);
});

$failed=count(array_filter($checks,static fn($r)=>!$r['pass']));$source=[];
foreach(['app/Security/OwnerAccess.php','app/Security/AccountPassword.php','app/Security/Onboarding.php','app/Security/Identity.php','app/Security/TerminalAccess.php','app/Security/Gate.php','app/Security/Governance.php','app/Security/MailProofs.php','app/Security/MailWorker.php','app/Application.php','app/Http/Kernel.php','app/Core/Migrator.php','app/Tools/Installer.php','database/013_owner_access.php','database/013_owner_access.mysql.sql','deployment/privileges.example.sql','tests/owner-access-v073.php']as $file)$source[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$result=['suite'=>'v0.7.3 secure multi-owner lifecycle','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual PHP services with disposable native PDO SQLite records, real password verification, encrypted mail payloads and a local file mail sink. Includes two simultaneous PHP workers on one SQLite database, plus a MySQL-shaped lock-order trace and static privilege assertions; no MySQL server or live SMTP was exercised.','source_sha256'=>$source,'checks'=>$checks];
file_put_contents(__DIR__.'/owner-access-v073-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$result['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
