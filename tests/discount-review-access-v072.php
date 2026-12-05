<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Crypto,Problem};
use EclissiTests\Fixture;

$checks=[];
function drTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function drEq(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException(json_encode(['actual'=>$actual,'expected'=>$expected]));}
function drTrue(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function drDeny(callable $fn,string $type):void {
    try{$fn();}catch(Problem $e){drEq($e->type,$type);return;}
    throw new RuntimeException('Expected '.$type);
}
function drSetup():array {
    $f=new Fixture();$a=$f->app;$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic review meal','category'=>'Test','price'=>10000,'is_unli'=>0]);
    $discount=$a->db->insert('discounts',['name'=>'Synthetic PWD benefit','kind'=>'pwd','value'=>2000,'requires_validation'=>1]);
    $copy=$a->db->record('staff',$f->users['cashier']);unset($copy['id']);
    $copy['username']='cashier2';$copy['full_name']='Other synthetic cashier';$copy['email']=$copy['email_key']='cashier2@example.test';$f->users['cashier2']=$a->db->insert('staff',$copy);
    return [$f,$menu,$discount];
}
function drRequest(Fixture $f,int $menu,int $discount,?array $actor=null):array {
    $actor??=$f->actor('cashier');$o=$f->app->pos->create($actor,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $line=$f->app->db->one('SELECT id FROM order_items WHERE order_id=?',[$o['id']]);
    return ['order_id'=>$o['id'],'version'=>1,'discount_id'=>$discount,'allocations'=>[['order_item_id'=>(int)$line['id'],'quantity'=>'1.0000']],
        'proof'=>['checklist_version'=>2,'cardholder_name'=>'Synthetic beneficiary only','id_number'=>'SYNTHETIC-NOT-AN-ID-072','beneficiary_type'=>'pwd',
            'issuing_office'=>'Synthetic test office','document_type'=>'pwd_id','physically_verified'=>true,
            'holder_matches_document'=>true,'document_details_checked'=>true,'registry_check'=>'not_checked','registry_source'=>'none',
            'authenticity_concern'=>'other','review_note'=>'Synthetic concern requiring independent inspection.']];
}
function drCase(Fixture $f,int $menu,int $discount,?array $actor=null):array {
    $actor??=$f->actor('cashier');$request=drRequest($f,$menu,$discount,$actor);
    return [$f->app->pos->requestDiscountReview($actor,$request),$request];
}
function drApprove(Fixture $f,int $id,string $who='owner1',string $decision='approve',?array $actor=null):void {
    $f->app->governance->decide($actor??$f->actor($who),$id,$decision,['identity_review_confirmed'=>true],'synthetic-review');
}
function drEvidence(Fixture $f,int $order):array {
    $row=$f->app->db->one('SELECT * FROM order_discounts WHERE order_id=?',[$order]);
    return json_decode($f->app->crypto->decrypt($row['proof_ciphertext'],'discount:'.$order),true,32,JSON_THROW_ON_ERROR);
}
function drCount(Fixture $f,string $table):int {return (int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];}

// These are disposable service fixtures. No real ID, person, mailbox or installed cafe database is used.
drTest('Cashier can inspect their own encrypted review without changing pending totals',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case,$request]=drCase($f,$menu,$discount);
    $detail=$a->pos->discountReviewDetail($f->actor('cashier'),$case['approval_id']);drEq($detail['requester_id'],$f->users['cashier']);drEq($detail['proof']['id_number'],$request['proof']['id_number']);drEq($detail['system_validated'],false);
    drEq((int)$a->db->record('customer_orders',$request['order_id'])['total_amount'],10000);drEq(drCount($f,'order_discounts'),0);drEq(drCount($f,'payments'),0);
    foreach(['approval_requests','audit_events','email_outbox']as $table)drTrue(!str_contains(json_encode($a->db->rows('SELECT * FROM '.$table)),$request['proof']['id_number']),'Plaintext identity evidence leaked to '.$table);
    $repeat=$a->pos->requestDiscountReview($f->actor('cashier'),$request);drEq($repeat['approval_id'],$case['approval_id']);drEq($repeat['replayed'],true);
});
drTest('Only the originating cashier sees their case; unrelated cashiers and leads cannot inspect it',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount);
    foreach(['cashier2','lead','kitchen']as $who)drDeny(fn()=>$a->pos->discountReviewDetail($f->actor($who),$case['approval_id']),'FORBIDDEN');
    $forged=[...$f->actor('cashier2'),'role'=>'owner','is_owner'=>1];drDeny(fn()=>$a->pos->discountReviewDetail($forged,$case['approval_id']),'FORBIDDEN');
    drEq($a->governance->list($f->actor('cashier2'))['items'],[]);drEq((int)$a->governance->list($f->actor('cashier'))['items'][0]['id'],$case['approval_id']);
});
drTest('Cashier remains unable to inspect a lead requester’s protected evidence',function(){
    [$f,$menu,$discount]=drSetup();[$case]=drCase($f,$menu,$discount,$f->actor('lead'));
    drDeny(fn()=>$f->app->pos->discountReviewDetail($f->actor('cashier'),$case['approval_id']),'FORBIDDEN');
    drEq($f->app->pos->discountReviewDetail($f->actor('lead'),$case['approval_id'])['requester_id'],$f->users['lead']);
});
drTest('Owner evidence viewing and independent approval retain recent-password requirements',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount);$stale=[...$f->actor('owner1'),'factor_at'=>$f->clock->after(-301)];
    drDeny(fn()=>$a->pos->discountReviewDetail($stale,$case['approval_id']),'REAUTH_REQUIRED');
    drDeny(fn()=>drApprove($f,$case['approval_id'],'owner1','approve',$stale),'REAUTH_REQUIRED');
    drEq($a->pos->discountReviewDetail($f->actor('owner1'),$case['approval_id'])['requester_id'],$f->users['cashier']);
    drDeny(fn()=>$a->governance->decide($f->actor('owner1'),$case['approval_id'],'approve',[],'synthetic-review'),'DISCOUNT_REVIEW_CONFIRMATION');
    drEq(drCount($f,'approval_decisions'),0);
});
drTest('Cashier execution requires an independent owner decision and matches the displayed availability',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case,$request]=drCase($f,$menu,$discount);
    $pending=$a->governance->list($f->actor('cashier'))['items'][0];drEq($pending['can_execute'],false);drEq($pending['can_decide'],false);
    drDeny(fn()=>$a->pos->executeDiscountReview($f->actor('cashier'),['approval_id'=>$case['approval_id']]),'APPROVAL');
    drDeny(fn()=>drApprove($f,$case['approval_id'],'cashier'),'FORBIDDEN');drEq(drCount($f,'order_discounts'),0);
    drApprove($f,$case['approval_id']);drEq($a->governance->list($f->actor('cashier'))['items'][0]['can_execute'],true);
    $result=$a->pos->executeDiscountReview($f->actor('cashier'),['approval_id'=>$case['approval_id']]);drEq($result['identity_status'],'independently_reviewed');drEq($result['totals']['total_amount'],8000);
    $record=$a->db->one('SELECT * FROM order_discounts');drEq((int)$record['validated_by'],$f->users['cashier']);$evidence=drEvidence($f,$request['order_id']);
    drEq($evidence['independent_review']['requester_id'],$f->users['cashier']);drEq((int)$evidence['independent_review']['decisions'][0]['signer_id'],$f->users['owner1']);
    drEq((int)$a->db->one("SELECT actor_id FROM audit_events WHERE action='discount.applied'")['actor_id'],$f->users['cashier']);drEq($a->db->record('approval_requests',$case['approval_id'])['status'],'consumed');$a->audit->verify();
});
drTest('Approval does not let another cashier, lead or reviewing owner execute the requester’s case',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount);drApprove($f,$case['approval_id']);
    foreach(['cashier2','lead','owner1','owner2']as $who)drDeny(fn()=>$a->pos->executeDiscountReview($f->actor($who),['approval_id'=>$case['approval_id']]),'FORBIDDEN');
    drEq(drCount($f,'order_discounts'),0);drEq($a->db->record('approval_requests',$case['approval_id'])['status'],'pending');
});
drTest('Changed evidence and stale order versions cannot consume a cashier’s approval',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case,$request]=drCase($f,$menu,$discount);drApprove($f,$case['approval_id']);
    $changed=$request;$changed['proof']['cardholder_name']='Changed synthetic beneficiary';$changed['review_approval_id']=$case['approval_id'];
    drDeny(fn()=>$a->pos->discount($f->actor('cashier'),$changed),'APPROVAL');
    $a->pos->setBuyer($f->actor('cashier'),['order_id'=>$request['order_id'],'version'=>1,'buyer'=>['name'=>'Synthetic buyer revision']]);
    drDeny(fn()=>$a->pos->executeDiscountReview($f->actor('cashier'),['approval_id'=>$case['approval_id']]),'STALE_RECORD');
    drEq($a->db->record('approval_requests',$case['approval_id'])['status'],'pending');drEq(drCount($f,'order_discounts'),0);
});
drTest('Expired, rejected and revoked-owner decisions remain unusable by the cashier',function(){
    foreach(['expired','rejected','revoked']as $mode){
        [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount);drApprove($f,$case['approval_id'],'owner1',$mode==='rejected'?'reject':'approve');
        if($mode==='expired')$f->clock->advance(601);
        if($mode==='revoked')$a->db->update('staff',$f->users['owner1'],['access_version'=>2]);
        drDeny(fn()=>$a->pos->executeDiscountReview($f->actor('cashier'),['approval_id'=>$case['approval_id']]),'APPROVAL');drEq(drCount($f,'order_discounts'),0);
    }
});
drTest('Disabled or changed requester access is rechecked before protected reads and writes',function(){
    foreach(['inactive','changed']as $mode){
        [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount);drApprove($f,$case['approval_id']);$actor=$f->actor('cashier');
        $a->db->update('staff',$f->users['cashier'],$mode==='inactive'?['status'=>'inactive']:['access_version'=>2]);
        drDeny(fn()=>$a->pos->discountReviewDetail($actor,$case['approval_id']),'ACCESS_REVOKED');drDeny(fn()=>$a->pos->executeDiscountReview($actor,['approval_id'=>$case['approval_id']]),'ACCESS_REVOKED');drEq(drCount($f,'order_discounts'),0);
    }
});
drTest('Owner requesters still need another owner and consumed approvals cannot be reused',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;[$case]=drCase($f,$menu,$discount,$f->actor('owner1'));
    drDeny(fn()=>drApprove($f,$case['approval_id']),'SELF_APPROVAL');drApprove($f,$case['approval_id'],'owner2');
    drEq($a->pos->executeDiscountReview($f->actor('owner1'),['approval_id'=>$case['approval_id']])['identity_status'],'independently_reviewed');
    drDeny(fn()=>$a->pos->executeDiscountReview($f->actor('owner1'),['approval_id'=>$case['approval_id']]),'STALE_RECORD');drEq(drCount($f,'order_discounts'),1);
});
drTest('An enrolled cashier PIN can read and execute its own approved review without signing it',function(){
    [$f,$menu,$discount]=drSetup();$a=$f->app;$context='synthetic-review-terminal';
    $a->terminals->setPin($f->actor('cashier'),['current_password'=>'A reliable test passphrase 456!','pin'=>'693827','confirmation'=>'693827'],'synthetic-ip');
    $login=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],'synthetic-owner','synthetic-ip');
    $owner=$a->identity->current($login['session_token'],'synthetic-owner');$terminal=$a->terminals->enroll($owner,['label'=>'Synthetic review register','confirm'=>true]);
    $session=$a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$f->users['cashier'],'pin'=>'693827'],$context,'synthetic-ip');
    $actor=$a->identity->current($session['session_token'],$context,false,['pos'],$terminal['terminal_token']);
    [$case]=drCase($f,$menu,$discount,$actor);drEq($a->pos->discountReviewDetail($actor,$case['approval_id'])['requester_id'],$f->users['cashier']);
    drDeny(fn()=>$a->governance->decide($actor,$case['approval_id'],'approve',['identity_review_confirmed'=>true],$context),'BACKOFFICE_REQUIRED');
    drApprove($f,$case['approval_id']);drEq($a->governance->list($actor)['items'][0]['can_execute'],true);
    drEq($a->pos->executeDiscountReview($actor,['approval_id'=>$case['approval_id']])['identity_status'],'independently_reviewed');
});

$failed=count(array_filter($checks,static fn($r)=>!$r['pass']));$source=[];
foreach(['app/Modules/Pos.php','app/Security/Governance.php','app/Security/Gate.php','tests/discount-review-access-v072.php']as $file)$source[$file]=hash_file('sha256',dirname(__DIR__).'/'.$file);
$result=['suite'=>'v0.7.2 cashier discount-review authorization','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Actual service methods with native PHP/PDO SQLite synthetic identity evidence. Includes real password/PIN session issuance in fixtures. No external mail, government verification or deployed database is used.','source_sha256'=>$source,'checks'=>$checks];
file_put_contents(__DIR__.'/discount-review-access-v072-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode(['passed'=>$result['passed'],'failed'=>$failed])."\n";exit($failed?1:0);
