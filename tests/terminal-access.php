<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Problem,Crypto,Migrator};
use EclissiTests\Fixture;
$results=[];
function test(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: ".$e->getMessage()."\n";}}
function expect(bool $v,string $why='Assertion failed'):void{if(!$v)throw new RuntimeException($why);}
function denies(callable $fn,string $code):void{try{$fn();}catch(Problem $e){expect($e->type===$code,'Expected '.$code.'; got '.$e->type);return;}throw new RuntimeException('Expected '.$code);}
$f=new Fixture();$a=$f->app;$db=$a->db;$token='';$op=[];$ps=[];
function full(Fixture $f,string $name,string $context):array {
    $f->clock->advance(31);$a=$f->app;
    $s=$a->identity->login(['username'=>$name,'password'=>'A reliable test passphrase 456!'],$context,'test-management');
    if($s['scope']==='normal')return $a->identity->current($s['session_token'],$context);
    $u=$a->identity->current($s['session_token'],$context,false,['preauth']);
    $c=$a->factors->webOptions($u,$context,'get','login');
    $s=$a->identity->finishLogin($u,['challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode($name.':0'),'+/','-_'),'='),'test_verified'=>true]],$context);
    return $a->identity->current($s['session_token'],$context);
}
function pin(Fixture $f,string $name,string $pin):void{
    $u=$f->actor($name);$a=$f->app;$context='pin-setup-'.$name;
    $r=$a->terminals->requestPin($u,['current_password'=>'A reliable test passphrase 456!'],$context,'test-pin-setup');
    $g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),$context,'test-pin-setup');
    $a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>$pin,'confirmation'=>$pin],$context);
}
test('Migration: preserved 001 checksum and additive 002 is repeatable',function()use($db,$a){$old=$db->one("SELECT checksum FROM schema_migrations WHERE id='001_initial'");Migrator::migrate($db,$a->config);expect($old===$db->one("SELECT checksum FROM schema_migrations WHERE id='001_initial'"));expect($db->one("SELECT state FROM schema_migrations WHERE id='002_pos_access'")['state']==='applied');});
test('Terminal: unenrolled browser cannot list staff or unlock',function()use($a,$f){denies(fn()=>$a->terminals->employees(''),'TERMINAL_REQUIRED');denies(fn()=>$a->terminals->unlock('', ['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'op','ip'),'TERMINAL_REQUIRED');});
test('Terminal: cashier cannot enroll a device',function()use($a,$f){denies(fn()=>$a->terminals->enroll($f->actor('cashier'),['label'=>'Not allowed','confirm'=>true]),'FORBIDDEN');});
test('Terminal: stale management authentication requires a fresh factor',function()use($a,$f){$u=$f->actor('owner1');$u['factor_at']=$f->clock->after(-301);denies(fn()=>$a->terminals->enroll($u,['label'=>'Counter','confirm'=>true]),'REAUTH_REQUIRED');});
test('PIN: owners cannot provision PINs and ordinary legacy administrators cannot enroll devices',function()use($a,$f){denies(fn()=>$a->terminals->requestPin($f->actor('owner1'),['current_password'=>'A reliable test passphrase 456!'],'o','ip'),'FORBIDDEN');denies(fn()=>$a->terminals->enroll($f->actor('admin'),['label'=>'Unauthorized','confirm'=>true]),'FORBIDDEN');});
test('PIN: verified self-service stores only a salted, peppered verifier',function()use($a,$db,$f){pin($f,'cashier','482915');$p=$db->record('pos_credentials',$f->users['cashier']);expect(str_starts_with($p['pin_hash'],'$argon2id$'));expect(!password_verify('482915',$p['pin_hash']));expect(!str_contains(json_encode($db->rows('SELECT * FROM audit_events')),'482915'));});
test('PIN: common sequence rejected without consuming email proof',function()use($a,$f){$u=$f->actor('lead');$r=$a->terminals->requestPin($u,['current_password'=>'A reliable test passphrase 456!'],'seq','seq');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'seq','seq');denies(fn()=>$a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>'123456','confirmation'=>'123456'],'seq'),'PIN');$a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>'693827','confirmation'=>'693827'],'seq');});
test('PIN: email proof cannot set a different employee PIN',function()use($a,$f){$r=$a->terminals->requestPin($f->actor('kitchen'),['current_password'=>'A reliable test passphrase 456!'],'cross','cross');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),'cross','cross');denies(fn()=>$a->terminals->completePin($f->actor('cashier'),['proof'=>$g['proof'],'pin'=>'918274','confirmation'=>'918274'],'cross'),'PROOF');$a->terminals->completePin($f->actor('kitchen'),['proof'=>$g['proof'],'pin'=>'918274','confirmation'=>'918274'],'cross');denies(fn()=>$a->terminals->completePin($f->actor('kitchen'),['proof'=>$g['proof'],'pin'=>'628491','confirmation'=>'628491'],'cross'),'INVALID_PROOF');});
test('Terminal: enrollment signs out management and stores only token hash',function()use($a,$db,$f,&$token){$admin=full($f,'owner1','admin-enroll');$r=$a->terminals->enroll($admin,['label'=>'Front counter','confirm'=>true]);$token=$r['terminal_token'];expect($r['logout']===true);expect($db->record('authentication_sessions',$admin['auth_session_id'])['revoked_at']!==null);expect(!str_contains(json_encode($db->rows('SELECT * FROM pos_terminals')),$token));});
test('Terminal: only enabled operational names are returned, no passwords or email',function()use($a,$token){$rows=$a->terminals->employees($token);expect(count($rows)===3);foreach($rows as $r)expect(array_keys($r)===['id','full_name','username','role']);});
test('PIN: forged role fields are rejected',function()use($a,$f,$token){denies(fn()=>$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915','role'=>'administrator'],'op','ip'),'INPUT');});
test('PIN: successful unlock creates only a pos session without a fresh factor',function()use($a,$f,$token,&$ps,&$op){$ps=$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'op','ip');$op=$a->identity->current($ps['session_token'],'op',false,['pos'],$token);expect($op['scope']==='pos'&&$op['factor_at']===null);});
test('PIN: operator session fails without the matching device cookie',function()use($a,$ps){denies(fn()=>$a->identity->current($ps['session_token'],'op',false,['pos'],''),'ACCESS_REVOKED');});
test('PIN: full-login session selector cannot accept a pos session',function()use($a,$ps,$token){denies(fn()=>$a->identity->current($ps['session_token'],'op',false,['normal'],$token),'LOGIN_REQUIRED');});
test('PIN: administrator role cannot be forged into Gate',function()use($a,$op){$bad=[...$op,'role'=>'administrator','role_id'=>1];denies(fn()=>$a->inventory->adjust($bad,[]),'BACKOFFICE_REQUIRED');});
test('PIN: reauthentication cannot upgrade an operator session',function()use($a,$op){denies(fn()=>$a->identity->reauthenticate($op,['code'=>'123456'],'op'),'BACKOFFICE_REQUIRED');});
test('PIN: owner settings and full account details remain denied',function()use($a,$op){denies(fn()=>$a->gate->owner($op),'BACKOFFICE_REQUIRED');denies(fn()=>$a->terminals->requestPin($op,['current_password'=>'A reliable test passphrase 456!'],'op','ip'),'BACKOFFICE_REQUIRED');});
test('PIN: routine payment and operational reporting work under the individual Lead identity',function()use($a,$f,$op){$a->reports->open($f->actor('owner1'),['opening_float'=>'10.00']);$id=$a->db->insert('menu_items',['name'=>'Test tea','category'=>'Tea','price'=>1000,'is_unli'=>0]);$o=$a->pos->create($op,['items'=>[['menu_item_id'=>$id,'quantity'=>1]],'submission_key'=>Crypto::token()]);$pay=$a->pos->pay($op,['id'=>$o['id'],'target'=>'order','version'=>1,'method'=>'cash','amount'=>'20.00','submission_key'=>Crypto::token()]);expect($pay['change']===1000);$a->pos->invoice($op,(int)$pay['payment_id']);expect($a->reports->report($op,['type'=>'sales','from'=>'2026-10-19','to'=>'2026-10-20'])['type']==='sales');});
test('PIN: may request pending-order review but never sign it',function()use($a,$op){$o=$a->pos->create($op,['items'=>[['menu_item_id'=>1,'quantity'=>1]],'submission_key'=>Crypto::token()]);$p=$a->governance->propose($op,['action'=>'order.cancel','target_id'=>$o['id'],'target_version'=>1,'payload'=>['cancel'=>true],'reason'=>'Operator requested review']);denies(fn()=>$a->governance->decide($op,$p['id'],'approve',['code'=>'123456'],'op'),'BACKOFFICE_REQUIRED');denies(fn()=>$a->governance->propose($op,['action'=>'account.change']),'BACKOFFICE_REQUIRED');});
test('PIN: direct unpaid cancellation requires a reason and confirmation and cannot be reused',function()use($a,$op){
    $o=$a->pos->create($op,['items'=>[['menu_item_id'=>1,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $requests=$a->db->rows('SELECT * FROM approval_requests ORDER BY id');$decisions=$a->db->rows('SELECT * FROM approval_decisions ORDER BY id');
    $data=['id'=>$o['id'],'version'=>1,'reason'=>'Customer changed their mind','confirm'=>true];
    denies(fn()=>$a->pos->edit($op,[...$data,'confirm'=>false],true),'CONFIRM');
    denies(fn()=>$a->pos->edit($op,[...$data,'reason'=>''],true),'INPUT');
    $a->pos->edit($op,$data,true);
    expect($a->db->record('customer_orders',$o['id'])['status']==='cancelled');
    expect($a->db->rows('SELECT * FROM approval_requests ORDER BY id')===$requests);
    expect($a->db->rows('SELECT * FROM approval_decisions ORDER BY id')===$decisions);
    denies(fn()=>$a->pos->edit($op,$data,true),'STALE_RECORD');
    expect((int)$a->db->one("SELECT COUNT(*) AS n FROM audit_events WHERE action='order.cancelled' AND target=?",['order:'.$o['id']])['n']===1);
});
test('PIN: sensitive refund/correction reject POS; closing still requires explicit confirmation',function()use($a,$op){denies(fn()=>$a->pos->paymentEdit($op,[]),'BACKOFFICE_REQUIRED');denies(fn()=>$a->finance->reserve($op,[]),'BACKOFFICE_REQUIRED');denies(fn()=>$a->reports->close($op,[]),'CONFIRM');});
test('PIN: lock revokes operator while preserving terminal enrollment',function()use($a,$op,$ps,$token){$a->identity->logout($op);denies(fn()=>$a->identity->current($ps['session_token'],'op',false,['pos'],$token),'LOGIN_REQUIRED');expect($a->terminals->status($token)!==null);});
test('PIN: switch employee revokes the previous operator session',function()use($a,$f,$token){$one=$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'switch','sw');$actor=$a->identity->current($one['session_token'],'switch',false,['pos'],$token);$two=$a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'918274'],'switch','sw',$actor);denies(fn()=>$a->identity->current($one['session_token'],'switch',false,['pos'],$token),'LOGIN_REQUIRED');expect($a->identity->current($two['session_token'],'switch',false,['pos'],$token)['role']==='lead');});
test('PIN: unlocking a second context revokes every earlier operator on that terminal',function()use($a,$f,$token){
    $one=$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'one','one');
    $a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'918274'],'two','two');
    denies(fn()=>$a->identity->current($one['session_token'],'one',false,['pos'],$token),'LOGIN_REQUIRED');
});
test('PIN: background polling cannot extend the two-minute idle lifetime',function()use($a,$f,$token){$s=$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'idle','idle');$f->clock->advance(119);$a->identity->current($s['session_token'],'idle',true,['pos'],$token);$f->clock->advance(2);denies(fn()=>$a->identity->current($s['session_token'],'idle',true,['pos'],$token),'LOGIN_REQUIRED');});
test('PIN: repeated failures persist through clock-window boundaries',function()use($a,$f,$token){for($i=0;$i<5;$i++)denies(fn()=>$a->terminals->unlock($token,['staff_id'=>$f->users['lead'],'pin'=>'928371'],'guess','guess'),'INVALID_PIN');$f->clock->advance(301);denies(fn()=>$a->terminals->unlock($token,['staff_id'=>$f->users['lead'],'pin'=>'693827'],'guess','guess'),'PIN_THROTTLED');expect($a->db->record('staff',$f->users['lead'])['status']==='active');});
test('PIN: password/role revocation also invalidates operational access',function()use($a,$f,$token){$s=$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'revoke','rev');$a->db->transaction(fn()=>$a->identity->revoke($f->users['cashier']));denies(fn()=>$a->identity->current($s['session_token'],'revoke',false,['pos'],$token),'LOGIN_REQUIRED');denies(fn()=>$a->terminals->unlock($token,['staff_id'=>$f->users['cashier'],'pin'=>'482915'],'revoke','rev'),'INVALID_PIN');});
test('PIN: replacement revokes earlier PIN sessions and old code',function()use($a,$f,$token){$f->clock->advance(901);$s=$a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'918274'],'replace','replace');pin($f,'kitchen','374829');denies(fn()=>$a->identity->current($s['session_token'],'replace',false,['pos'],$token),'LOGIN_REQUIRED');denies(fn()=>$a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'918274'],'replace','replace'),'INVALID_PIN');$a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'374829'],'replace','replace');});
test('Terminal: revocation immediately invalidates sessions on it',function()use($a,$f,$token){$s=$a->terminals->unlock($token,['staff_id'=>$f->users['kitchen'],'pin'=>'374829'],'terminal-revoke','r');$a->terminals->revoke($f->actor('owner1'),['id'=>$a->terminals->status($token)['id']]);denies(fn()=>$a->identity->current($s['session_token'],'terminal-revoke',false,['pos'],$token),'LOGIN_REQUIRED');expect($a->terminals->status($token)===null);});
test('Terminal: expiry requires deliberate re-enrollment, not a PIN bypass',function()use($a,$f){$r=$a->terminals->enroll(full($f,'owner1','last'),['label'=>'Expiry','confirm'=>true]);$f->clock->advance(2592001);denies(fn()=>$a->terminals->employees($r['terminal_token']),'TERMINAL_REQUIRED');});
test('Terminal: restored deployment epoch invalidates old terminal proof',function()use($a,$f){$r=$a->terminals->enroll(full($f,'owner1','epoch'),['label'=>'Old epoch','confirm'=>true]);$a->db->run("UPDATE pos_terminals SET epoch='old-epoch' WHERE token_hash=?",[$a->crypto->digest($r['terminal_token'])]);expect($a->terminals->status($r['terminal_token'])===null);});
$failed=count(array_filter($results,fn($r)=>!$r['pass']));
file_put_contents(__DIR__.'/terminal-results.json',json_encode(['scope'=>'Actual PHP services on isolated SQLite adapter; factors injected only in tests; not MySQL, real MFA or SMTP verification.','tests'=>$results],JSON_PRETTY_PRINT));
echo (count($results)-$failed).'/'.count($results)." passed\n";exit($failed?1:0);
