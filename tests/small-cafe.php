<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use EclissiTests\Fixture;
use Eclissi\Core\{Crypto,Migrator,Problem};
use Eclissi\Security\TerminalAccess;
$results=[];
function scTest(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: ".$e->getMessage()."\n";}}
function scExpect(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function scDeny(callable $fn,?string $type=null):void {try{$fn();}catch(Problem $e){if($type!==null)scExpect($e->type===$type,'Expected '.$type.'; got '.$e->type);return;}throw new RuntimeException('Expected rejection');}
function scMail(Fixture $f,string $purpose,string $email):array {
    $j=$f->app->db->one('SELECT * FROM email_outbox WHERE purpose=? AND recipient=? ORDER BY created_at DESC,id DESC',[$purpose,$email]);
    $pair=sodium_crypto_box_keypair_from_secretkey_and_publickey($f->worker->key('OUTBOX_PRIVATE_KEY'),$f->app->config->key('OUTBOX_PUBLIC_KEY'));
    return json_decode(sodium_crypto_box_seal_open(base64_decode($j['ciphertext']),$pair),true,64,JSON_THROW_ON_ERROR)['details'];
}
function scProof(Fixture $f,array $u,string $context,string $purpose):array {
    $c=$f->app->factors->webOptions($u,$context,'get',$purpose);
    return ['challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode($u['username'].':0'),'+/','-_'),'='),'test_verified'=>true]];
}
function scOwner(Fixture $f,string $name='owner1',string $context='owner-session'):array {
    $a=$f->app;$s=$a->identity->login(['username'=>$name,'password'=>'A reliable test passphrase 456!'],$context,'local-owner-test');
    $u=$a->identity->current($s['session_token'],$context,false,['preauth']);
    $s=$a->identity->finishLogin($u,scProof($f,$u,$context,'login'),$context);
    return $a->identity->current($s['session_token'],$context);
}
function scPin(Fixture $f,string $name,string $pin='482915'):void {
    $a=$f->app;$u=$f->actor($name);$context='pin-'.$name;
    $r=$a->terminals->requestPin($u,['current_password'=>'A reliable test passphrase 456!'],$context,'local-pin-test');
    $g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),$context,'local-pin-test');
    $a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>$pin,'confirmation'=>$pin],$context);
}
function scPos(Fixture $f,string $name='lead',string $context='lead-pos'):array {
    scPin($f,$name);$a=$f->app;$owner=scOwner($f);
    $t=$a->terminals->enroll($owner,['label'=>'Synthetic cafe counter','confirm'=>true]);
    $s=$a->terminals->unlock($t['terminal_token'],['staff_id'=>$f->users[$name],'pin'=>'482915'],$context,'local-terminal-test');
    return [$a->identity->current($s['session_token'],$context,false,['pos'],$t['terminal_token']),$t['terminal_token'],$s];
}
function scRegister(Fixture $f,string $name='newemployee'):array {
    $a=$f->app;$email=$name.'@example.test';$context='enroll-'.$name;
    $a->identity->invite($f->actor('owner1'),['email'=>$email]);
    $mail=scMail($f,'invitation',$email);
    $r=$a->identity->register(['invitation'=>$mail['invitation'],'email'=>$email,'full_name'=>'Synthetic Employee','username'=>$name],$context,'local-enrollment-test');
    $g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),$context,'local-enrollment-test');
    return [$context,$g,$r];
}
scTest('Profiles: original roles and employee IDs remain, is_owner determines authority',function(){
    $f=new Fixture();$a=$f->app;
    foreach(['cashier'=>2,'lead'=>3,'kitchen'=>4,'admin'=>1] as $name=>$id){$u=$a->gate->user($f->users[$name]);scExpect((int)$u['role_id']===$id&&$u['role']==='lead'&&$u['profile_label']==='Lead Operator');}
    scExpect($a->gate->user($f->users['owner1'])['role']==='owner');
    scDeny(fn()=>$a->gate->owner([...$f->actor('admin'),'role'=>'owner','is_owner'=>1,'role_id'=>1]),'FORBIDDEN');
    scDeny(fn()=>$a->identity->users($f->actor('admin')),'FORBIDDEN');
});
scTest('Login: ordinary employee password goes directly to operational normal scope; owner remains preauth',function(){
    $f=new Fixture();$a=$f->app;$s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'staff','ip');
    scExpect($s['scope']==='normal'&&$s['user']['role']==='lead');
    scExpect($a->identity->current($s['session_token'],'staff')['factor_at']===null);
    $o=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],'owner','ip');
    scExpect($o['scope']==='preauth'&&$o['factor_kind']==='webauthn');
    scDeny(fn()=>$a->identity->current($o['session_token'],'owner'),'LOGIN_REQUIRED');
});
scTest('Invitations: only a fresh owner may approve the single employee profile',function(){
    $f=new Fixture();$a=$f->app;
    scDeny(fn()=>$a->identity->invite($f->actor('lead'),['email'=>'new@example.test']),'FORBIDDEN');
    scDeny(fn()=>$a->identity->invite($f->actor('owner1'),['email'=>'new@example.test','role_id'=>1]),'PROFILE');
    scDeny(fn()=>$a->identity->invite([...$f->actor('owner1'),'factor_at'=>$f->clock->after(-301)],['email'=>'new@example.test']),'REAUTH_REQUIRED');
});
scTest('Onboarding: approved email + own password/PIN activates without TOTP or second review',function(){
    $f=new Fixture();$a=$f->app;[$ctx,$g,$r]=scRegister($f);
    scExpect($r['is_owner']===false&&$r['profile']==='lead');
    $v=$a->identity->finishRegistration(['proof'=>$g['proof'],'password'=>'An employee chosen passphrase 123!','confirmation'=>'An employee chosen passphrase 123!','pin'=>'482915','pin_confirmation'=>'482915','is_owner'=>1,'role_id'=>1],$ctx);
    $u=$a->db->record('staff',$v['user']['id']);scExpect($u['status']==='active'&&(int)$u['is_owner']===0&&(int)$u['role_id']===3&&$v['logout']===true);
    scExpect((int)$a->db->one('SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=?',[$u['id']])['n']===0);
    $pin=$a->db->record('pos_credentials',$u['id']);scExpect((int)$pin['enabled']===1&&!password_verify('482915',$pin['pin_hash']));
    scExpect($a->db->one('SELECT request_status FROM registration_requests WHERE created_staff_id=?',[$u['id']])['request_status']==='approved');
    scDeny(fn()=>$a->identity->finishRegistration(['proof'=>$g['proof'],'password'=>'An employee chosen passphrase 123!','confirmation'=>'An employee chosen passphrase 123!','pin'=>'482915','pin_confirmation'=>'482915'],$ctx),'INVALID_PROOF');
});
scTest('Onboarding: weak PIN and wrong context do not consume a valid enrollment',function(){
    $f=new Fixture();$a=$f->app;[$ctx,$g]=scRegister($f);
    $d=['proof'=>$g['proof'],'password'=>'An employee chosen passphrase 123!','confirmation'=>'An employee chosen passphrase 123!','pin'=>'123456','pin_confirmation'=>'123456'];
    scDeny(fn()=>$a->identity->finishRegistration($d,'another-browser'),'INVALID_PROOF');
    scDeny(fn()=>$a->identity->finishRegistration($d,$ctx),'PIN');
    scExpect($a->db->one('SELECT id FROM staff WHERE username=?',['newemployee'])===null);
    $d['pin']=$d['pin_confirmation']='918274';scExpect($a->identity->finishRegistration($d,$ctx)['logout']===true);
});
scTest('Onboarding: an inactive invitation approver cannot grant new staff access',function(){
    $f=new Fixture();$a=$f->app;[$ctx,$g]=scRegister($f);$a->db->update('staff',$f->users['owner1'],['status'=>'inactive']);
    scDeny(fn()=>$a->identity->finishRegistration(['proof'=>$g['proof'],'password'=>'An employee chosen passphrase 123!','confirmation'=>'An employee chosen passphrase 123!','pin'=>'482915','pin_confirmation'=>'482915'],$ctx),'INVITATION');
});
scTest('PIN: owners cannot provision a PIN; legacy non-owner administrator has only employee access',function(){
    $f=new Fixture();$a=$f->app;
    scDeny(fn()=>$a->terminals->requestPin($f->actor('owner1'),['current_password'=>'A reliable test passphrase 456!'],'owner-pin','ip'),'FORBIDDEN');
    [$op,$t]=scPos($f,'admin');scExpect($op['role']==='lead'&&$op['scope']==='pos');
    scDeny(fn()=>$a->terminals->enroll($op,['label'=>'Attempt','confirm'=>true]),'BACKOFFICE_REQUIRED');
    $rows=$a->terminals->employees($t);scExpect(count($rows)===1&&$rows[0]['role']==='lead'&&!array_key_exists('email',$rows[0]));
});
scTest('Operational PIN: receives stock, records an immutable count, and rejects stale or changed repeats',function(){
    $f=new Fixture();$a=$f->app;[$op]=scPos($f);$owner=$f->actor('owner1');
    $cat=$a->inventory->category($owner,['name'=>'Synthetic pantry']);$item=$a->inventory->create($owner,['category_id'=>$cat['id'],'name'=>'Test rice','unit'=>'gram','reorder_level'=>'2.0000']);
    $a->inventory->receive($op,['inventory_id'=>$item['id'],'quantity'=>'10.0000','reference'=>'TEST-RECEIPT-1','submission_key'=>Crypto::token()]);
    $before=$a->db->record('inventory_items',$item['id']);
    $d=['inventory_id'=>$item['id'],'version'=>$before['record_version'],'counted_quantity'=>'9.0000','notes'=>'Synthetic physical count','submission_key'=>Crypto::token()];
    $count=$a->inventory->count($op,$d);scExpect($count['variance_q4']===-10000);
    scExpect($a->db->record('inventory_items',$item['id'])===$before);
    scExpect($a->inventory->count($op,$d)['replayed']===true);
    scDeny(fn()=>$a->inventory->count($op,[...$d,'counted_quantity'=>'8.0000']),'IDEMPOTENCY_CONFLICT');
    $a->inventory->receive($op,['inventory_id'=>$item['id'],'quantity'=>'1.0000','reference'=>'TEST-RECEIPT-2','submission_key'=>Crypto::token()]);
    scDeny(fn()=>$a->inventory->count($op,[...$d,'submission_key'=>Crypto::token()]),'STALE_RECORD');
    scExpect(count($a->inventory->list($op)['counts'])===1);
    scDeny(fn()=>$a->inventory->adjust($op,[]),'BACKOFFICE_REQUIRED');
});
scTest('Operational PIN: Lead creates order, pays, issues invoice, reports and closes balanced day',function(){
    $f=new Fixture();$a=$f->app;[$op]=scPos($f);
    $day=$a->reports->open($op,['opening_float'=>'100.00']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic tea','category'=>'Drinks','price'=>1000,'is_unli'=>0]);
    $o=$a->pos->create($op,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $p=$a->pos->pay($op,['id'=>$o['id'],'target'=>'order','version'=>1,'method'=>'cash','amount'=>'20.00','submission_key'=>Crypto::token()]);
    scExpect($p['change']===1000);$a->pos->invoice($op,$p['payment_id']);
    $report=$a->reports->report($op,['type'=>'sales']);scExpect(count($report['rows'])===1);
    $preview=$a->reports->previewClose($op,$day['id']);
    $a->reports->close($op,['day_id'=>$day['id'],'version'=>1,'counted_cash'=>'110.00','variance_reason'=>'','snapshot_hash'=>$preview['snapshot_hash'],'confirm'=>true]);
    scExpect($a->db->record('business_days',$day['id'])['status']==='closed');
    scExpect($a->reports->previewClose($op,$day['id'])['expected_cash']===11000);
    scExpect((int)$a->db->record('payments',$p['payment_id'])['cashier_id']===(int)$op['id']);
});
scTest('Closing: confirmation and current ledger required; cash variance needs owner consent',function(){
    $f=new Fixture();$a=$f->app;[$op]=scPos($f);$d=$a->reports->open($op,['opening_float'=>'100.00']);$preview=$a->reports->previewClose($op,$d['id']);
    $payload=['counted_cash'=>'99.00','variance_reason'=>'One peso short during physical count','snapshot_hash'=>$preview['snapshot_hash']];
    scDeny(fn()=>$a->reports->close($op,['day_id'=>$d['id'],'version'=>1,...$payload]),'CONFIRM');
    scDeny(fn()=>$a->reports->close($op,['day_id'=>$d['id'],'version'=>1,'confirm'=>true,...$payload]));
    $p=$a->governance->propose($op,['action'=>'day.close','target_id'=>$d['id'],'target_version'=>1,'payload'=>$payload,'reason'=>'Owner review of cash variance']);
    scDeny(fn()=>$a->governance->decide($f->actor('lead'),$p['id'],'approve',[],'staff'),'FORBIDDEN');
    $owner=$f->actor('owner1');$a->governance->decide($owner,$p['id'],'approve',scProof($f,$owner,'owner-variance','approval:'.$p['id'].':'.$p['payload_hash']),'owner-variance');
    $a->reports->close($op,['day_id'=>$d['id'],'version'=>1,'confirm'=>true,'approval_id'=>$p['id'],...$payload]);
    scExpect((int)$a->db->record('business_days',$d['id'])['variance']===-100);
});
scTest('Kitchen: any employee may mark availability but cannot rewrite flavor definitions',function(){
    $f=new Fixture();$a=$f->app;[$op]=scPos($f,'cashier');$id=$a->db->insert('flavors',['name'=>'Test garlic','spice_level'=>0]);
    $a->catalog->flavor($op,['id'=>$id,'version'=>1,'status'=>'unavailable']);scExpect($a->db->record('flavors',$id)['status']==='unavailable');
    scDeny(fn()=>$a->catalog->flavor($op,['id'=>$id,'version'=>2,'status'=>'available','name'=>'Unauthorized rename']),'INPUT');
});
scTest('Protected overrides: neither Lead password nor forged role obtains owner control',function(){
    $f=new Fixture();$a=$f->app;$u=[...$f->actor('lead'),'role'=>'owner','is_owner'=>1];
    scDeny(fn()=>$a->finance->reserve($u,[]),'FORBIDDEN');
    scDeny(fn()=>$a->pos->paymentEdit($u,[]),'FORBIDDEN');
    scDeny(fn()=>$a->inventory->adjust($u,[]),'FORBIDDEN');
    scDeny(fn()=>$a->catalog->table($u,['table_number'=>1]),'FORBIDDEN');
    scDeny(fn()=>$a->governance->quarantine($u,['staff_id'=>$f->users['owner1'],'reason'=>'Forged profile']),'FORBIDDEN');
});
scTest('Owner invitations: two distinct owners are required and profile is bound to the invitation',function(){
    $f=new Fixture();$a=$f->app;
    $p=$a->governance->propose($f->actor('owner1'),['action'=>'owner.invite','target_id'=>0,'target_version'=>0,'payload'=>['email'=>'thirdowner@example.test'],'reason'=>'Business-approved additional custodian']);
    scExpect((int)$p['quorum']===2&&(int)$p['owner_only']===1);
    scDeny(fn()=>$a->governance->executeAccount($f->actor('owner1'),$p['id']),'APPROVAL');
    foreach(['owner1','owner2'] as $name){$u=$f->actor($name);$ctx='approve-'.$name;$a->governance->decide($u,$p['id'],'approve',scProof($f,$u,$ctx,'approval:'.$p['id'].':'.$p['payload_hash']),$ctx);}
    $a->governance->executeAccount($f->actor('owner1'),$p['id']);
    $inv=$a->db->one('SELECT * FROM invitations WHERE email=?',['thirdowner@example.test']);scExpect((int)$inv['is_owner']===1&&(int)$inv['role_id']===1);
    $mail=scMail($f,'invitation','thirdowner@example.test');scExpect($mail['is_owner']===true);
});
scTest('Owner enrollment: hardware and independent final review remain required after invitation',function(){
    $f=new Fixture();$a=$f->app;$a->db->update('system_state',1,['bootstrap_complete'=>1]);
    $p=$f->approve('owner1','owner.invite',0,0,['email'=>'thirdowner@example.test']);$a->governance->executeAccount($f->actor('owner1'),$p['id']);
    $mail=scMail($f,'invitation','thirdowner@example.test');
    $r=$a->identity->register(['invitation'=>$mail['invitation'],'email'=>'thirdowner@example.test','full_name'=>'Synthetic Third Owner','username'=>'thirdowner'],'owner-enroll','ip');
    scExpect($r['is_owner']===true);$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'owner-enroll','ip');
    $en=$a->identity->finishRegistration(['proof'=>$g['proof'],'password'=>'Owner chosen private passphrase 987!','confirmation'=>'Owner chosen private passphrase 987!'],'owner-enroll');
    $u=$a->identity->current($en['session_token'],'owner-enroll',false,['onboarding']);scExpect($u['status']==='pending');
    scDeny(fn()=>$a->identity->finishEnrollment($u),'FACTOR');
    // Synthetic eligible key records are fixtures, not a physical hardware verification.
    for($i=0;$i<2;$i++)$a->db->insert('authenticators',['staff_id'=>$u['id'],'kind'=>'webauthn','label'=>'Synthetic key '.$i,'credential_hash'=>hash('sha256','thirdowner:'.$i),'source_json'=>'{}','status'=>'verified','hardware_eligible'=>1,'created_at'=>$f->clock->now(),'verified_at'=>$f->clock->now()]);
    $a->identity->finishEnrollment($u);$reg=$a->db->record('registration_requests',$r['registration_id']);
    scDeny(fn()=>$a->identity->approveRegistration($f->actor('owner1'),['id'=>$reg['id'],'version'=>$reg['record_version'],'decision'=>'approve']),'SELF_APPROVAL');
    $a->identity->approveRegistration($f->actor('owner2'),['id'=>$reg['id'],'version'=>$reg['record_version'],'decision'=>'approve']);
    scExpect($a->db->record('staff',$u['id'])['status']==='active');
    scDeny(fn()=>$a->identity->current($en['session_token'],'owner-enroll',false,['onboarding']),'LOGIN_REQUIRED');
    $login=$a->identity->login(['username'=>'thirdowner','password'=>'Owner chosen private passphrase 987!'],'third-login','ip');scExpect($login['scope']==='preauth'&&$login['factor_kind']==='webauthn');
});
scTest('Upgrade continuity: an interrupted legacy employee enrollment completes in place with email and PIN',function(){
    $f=new Fixture();$a=$f->app;[$ctx,$g]=scRegister($f,'pendingemployee');
    $en=$a->identity->finishRegistration(['proof'=>$g['proof'],'password'=>'A legacy employee passphrase 234!','confirmation'=>'A legacy employee passphrase 234!','pin'=>'482915','pin_confirmation'=>'482915'],$ctx);$id=$en['user']['id'];
    // Reconstruct the previous release's pending enrollment state without replacing its identity.
    $a->db->update('staff',$id,['status'=>'pending','security_ready_at'=>null]);$a->db->run('DELETE FROM pos_credentials WHERE id=?',[$id]);$a->db->run("UPDATE registration_requests SET request_status='pending_approval' WHERE created_staff_id=?",[$id]);
    $resume=$a->identity->requestEnrollmentResume(['username'=>'pendingemployee','password'=>'A legacy employee passphrase 234!'],'resume','ip');scExpect($resume['is_owner']===false);
    $g=$a->mail->verify($resume['challenge_id'],$f->mailCode($resume['challenge_id']),'resume','ip');
    scDeny(fn()=>$a->identity->resumeEnrollment(['proof'=>$g['proof'],'pin'=>'123456','pin_confirmation'=>'123456'],'resume'),'PIN');
    $done=$a->identity->resumeEnrollment(['proof'=>$g['proof'],'pin'=>'918274','pin_confirmation'=>'918274'],'resume');scExpect($done['logout']===true);
    scExpect($a->db->record('staff',$id)['status']==='active');scExpect((int)$a->db->record('pos_credentials',$id)['enabled']===1);
    scExpect((int)$a->db->one('SELECT COUNT(*) AS n FROM authenticators WHERE staff_id=?',[$id])['n']===0);
});
scTest('Optional owner hardware preparation: email proof permits only restricted enrollment and preserves Lead authority',function(){
    $f=new Fixture();$a=$f->app;scPin($f,'lead');$pinBefore=$a->db->record('pos_credentials',$f->users['lead']);$authBefore=$a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$f->users['lead']]);
    $s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'prepare','ip');$u=$a->identity->current($s['session_token'],'prepare');
    scDeny(fn()=>$a->recovery->startFactorChange($u,['current_password'=>'incorrect'],'prepare','ip'),'PASSWORD');
    $r=$a->recovery->startFactorChange($u,['current_password'=>'A reliable test passphrase 456!','factor'=>[]],'prepare','ip');scExpect($r['hardware_only']===true&&$r['minimum_keys']===2);
    $g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'prepare','ip');$en=$a->recovery->factorEnrollment($u,['proof'=>$g['proof']],'prepare');
    $restricted=$a->identity->current($en['session_token'],'prepare',false,['factor_enrollment']);scExpect($restricted['role']==='lead'&&(int)$restricted['is_owner']===0);
    scExpect($a->db->record('pos_credentials',$u['id'])===$pinBefore);scExpect($a->db->rows('SELECT * FROM authenticators WHERE staff_id=?',[$u['id']])===$authBefore);
    scDeny(fn()=>$a->identity->current($s['session_token'],'prepare'),'LOGIN_REQUIRED');
    scDeny(fn()=>$a->reports->dashboard($restricted),'LOGIN_REQUIRED');scDeny(fn()=>$a->factors->beginTotp($restricted),'FACTOR');scDeny(fn()=>$a->recovery->finishFactorEnrollment($restricted),'ENROLLMENT');
    for($i=0;$i<2;$i++)$a->db->insert('authenticators',['staff_id'=>$u['id'],'kind'=>'webauthn','label'=>'Synthetic candidate key '.$i,'credential_hash'=>hash('sha256','lead-candidate:'.$i),'source_json'=>'{}','status'=>'verified','hardware_eligible'=>$i===0?1:0,'created_at'=>$f->clock->now(),'verified_at'=>$f->clock->now()]);
    scDeny(fn()=>$a->recovery->finishFactorEnrollment($restricted),'ENROLLMENT');
    $a->db->run("UPDATE authenticators SET hardware_eligible=1 WHERE staff_id=? AND kind='webauthn'",[$u['id']]);
    $done=$a->recovery->finishFactorEnrollment($restricted);scExpect($done['logout']===true);scExpect((int)$a->db->record('staff',$u['id'])['is_owner']===0);
    scExpect($a->db->record('pos_credentials',$u['id'])===$pinBefore);
    $s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'prepared-lead','ip');scExpect($s['scope']==='normal'&&$s['user']['role']==='lead');
    $current=$a->db->record('staff',$u['id']);$keys=array_column($a->db->rows("SELECT credential_hash FROM authenticators WHERE staff_id=? AND kind='webauthn' AND status='verified' ORDER BY credential_hash",[$u['id']]),'credential_hash');
    $payload=['hardware_evidence'=>'Synthetic separately witnessed test fixture','credential_hashes'=>$keys];
    scDeny(fn()=>$a->governance->propose($f->actor('lead'),['action'=>'owner.promote','target_id'=>$u['id'],'target_version'=>$current['record_version'],'payload'=>$payload,'reason'=>'Attempted self promotion']),'FORBIDDEN');
    $p=$f->approve('owner1','owner.promote',$u['id'],(int)$current['record_version'],$payload);$a->governance->executeAccount($f->actor('owner1'),$p['id']);
    scExpect((int)$a->db->record('staff',$u['id'])['is_owner']===1&&(int)$a->db->record('pos_credentials',$u['id'])['enabled']===0);
    scDeny(fn()=>$a->identity->current($s['session_token'],'prepared-lead'),'LOGIN_REQUIRED');
    $s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'promoted-owner','ip');scExpect($s['scope']==='preauth'&&$s['factor_kind']==='webauthn');
});
scTest('Owner hardware replacement still requires existing hardware; employee preparation cannot consume another account proof',function(){
    $f=new Fixture();$a=$f->app;
    scDeny(fn()=>$a->recovery->startFactorChange($f->actor('owner1'),['current_password'=>'A reliable test passphrase 456!','factor'=>[]],'owner-replace','ip'),'FACTOR');
    $lead=$f->actor('lead');$r=$a->recovery->startFactorChange($lead,['current_password'=>'A reliable test passphrase 456!'],'other-proof','ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'other-proof','ip');
    scDeny(fn()=>$a->recovery->factorEnrollment($f->actor('cashier'),['proof'=>$g['proof']],'other-proof'),'PROOF');
    scExpect($a->recovery->factorEnrollment($lead,['proof'=>$g['proof']],'other-proof')['scope']==='factor_enrollment');
});
scTest('Recovery: staff email reset revokes old PIN while owner email alone cannot reset',function(){
    $f=new Fixture();$a=$f->app;scPin($f,'lead');
    $r=$a->identity->requestReset(['identifier'=>'lead'],'reset','ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'reset','ip');
    $a->identity->completeReset(['proof'=>$g['proof'],'password'=>'A different chosen passphrase 123!','confirmation'=>'A different chosen passphrase 123!'],'reset');
    scExpect((int)$a->db->record('pos_credentials',$f->users['lead'])['enabled']===0);
    $r=$a->identity->requestReset(['identifier'=>'owner1'],'owner-reset','ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'owner-reset','ip');
    scDeny(fn()=>$a->identity->completeReset(['proof'=>$g['proof'],'password'=>'A different chosen passphrase 123!','confirmation'=>'A different chosen passphrase 123!'],'owner-reset'),'FACTOR');
});
scTest('Password change: a valid employee email proof after five minutes never requires a staff factor',function(){
    $f=new Fixture();$a=$f->app;$lead=$f->actor('lead');
    $r=$a->identity->requestPasswordChange($lead,['current_password'=>'A reliable test passphrase 456!'],'staff-change','ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'staff-change','ip');
    $f->clock->advance(301);$r=$a->identity->completePasswordChange($lead,['proof'=>$g['proof'],'password'=>'An employee replacement passphrase 567!','confirmation'=>'An employee replacement passphrase 567!'],'staff-change');scExpect($r['logout']===true);
    scExpect($a->identity->login(['username'=>'lead','password'=>'An employee replacement passphrase 567!'],'changed','ip')['scope']==='normal');
    $owner=$f->actor('owner1');$r=$a->identity->requestPasswordChange($owner,['current_password'=>'A reliable test passphrase 456!','factor'=>scProof($f,$owner,'owner-change','password_change')],'owner-change','ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'owner-change','ip');
    $f->clock->advance(301);scDeny(fn()=>$a->identity->completePasswordChange($owner,['proof'=>$g['proof'],'password'=>'An owner replacement passphrase 678!','confirmation'=>'An owner replacement passphrase 678!'],'owner-change'),'REAUTH_REQUIRED');
});
scTest('Migration: original checksums/data preserved, old sessions/proposals ended once, rerun is safe',function(){
    $f=new Fixture();$a=$f->app;$db=$a->db;
    // Reconstruct a v0.3 boundary in an isolated test database only.
    $db->run('DROP TABLE inventory_counts');$db->run("DELETE FROM schema_migrations WHERE id IN ('003_small_cafe','004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory')");
    $staff=$db->rows('SELECT * FROM staff ORDER BY id');$roles=$db->rows('SELECT * FROM roles ORDER BY id');
    $checks=$db->rows('SELECT id,checksum FROM schema_migrations ORDER BY id');
    $s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'before-upgrade','ip');
    $p=$a->governance->propose($f->actor('lead'),['action'=>'order.cancel','target_id'=>999,'target_version'=>1,'payload'=>['confirm'=>true],'reason'=>'Synthetic pending request']);
    Migrator::migrate($db,$a->config);
    scExpect($staff===$db->rows('SELECT * FROM staff ORDER BY id')&&$roles===$db->rows('SELECT * FROM roles ORDER BY id'));
    scExpect($checks===$db->rows("SELECT id,checksum FROM schema_migrations WHERE id IN ('001_initial','002_pos_access') ORDER BY id"));
    scExpect($db->record('approval_requests',$p['id'])['status']==='cancelled');
    scDeny(fn()=>$a->identity->current($s['session_token'],'before-upgrade'),'LOGIN_REQUIRED');
    $s=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'after-upgrade','ip');Migrator::migrate($db,$a->config);
    scExpect($a->identity->current($s['session_token'],'after-upgrade')['role']==='lead');
    scExpect((int)$db->one('SELECT COUNT(*) AS n FROM inventory_counts')['n']===0);
});
scTest('POS allowlist includes routine stock/counts/reports/closing and excludes protected changes',function(){
    foreach(['GET /api/inventory','POST /api/inventory/receive','POST /api/inventory/count','GET /api/days','POST /api/days/open','GET /api/days/preview','POST /api/days/close','POST /api/reports','POST /api/flavors'] as $route)scExpect(in_array($route,TerminalAccess::ROUTES,true),$route.' missing');
    foreach(['POST /api/inventory/adjust','POST /api/catalog','POST /api/approvals/decide','POST /api/terminal/enroll','POST /api/payments/edit'] as $route)scExpect(!in_array($route,TerminalAccess::ROUTES,true),$route.' must remain protected');
});
$failed=count(array_filter($results,fn($r)=>!$r['pass']));
file_put_contents(__DIR__.'/small-cafe-results.json',json_encode(['generated_at'=>gmdate(DATE_ATOM),'scope'=>'Actual PHP services with isolated SQLite adapter and test-only WebAuthn factor provider. No real Gmail, MySQL concurrency, hardware key, or production installation is asserted.','passed'=>count($results)-$failed,'failed'=>$failed,'tests'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo (count($results)-$failed).'/'.count($results)." passed\n";exit($failed?1:0);
