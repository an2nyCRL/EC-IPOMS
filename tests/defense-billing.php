<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Config,Crypto,Decimal,Problem};
use Eclissi\Modules\{BillingSettings,DiscountVerification,InvoiceDocument};
use EclissiTests\Fixture;

$results=[];
function bdTest(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'status'=>'PASS'];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()} at ".basename($e->getFile()).':'.$e->getLine()."\n";}}
function bdEq(mixed $actual,mixed $expected,string $why=''):void {if($actual!==$expected)throw new RuntimeException($why.' expected '.json_encode($expected).' got '.json_encode($actual));}
function bdCheck(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function bdDeny(callable $fn,?string $type=null):void {try{$fn();}catch(Problem $e){if($type!==null)bdEq($e->type,$type);return;}throw new RuntimeException('Expected rejection.');}
function bdSetup():array {
    $f=new Fixture();$a=$f->app;$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);
    $a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic defense meal','category'=>'Test','price'=>112000,'is_unli'=>0]);
    $senior=$a->db->insert('discounts',['name'=>'Senior statutory test','kind'=>'senior','value'=>2000,'requires_validation'=>1]);
    $pwd=$a->db->insert('discounts',['name'=>'PWD statutory test','kind'=>'pwd','value'=>2000,'requires_validation'=>1]);
    return [$f,$menu,$senior,$pwd];
}
function bdRequest(Fixture $f,int $menu,int $discount,string $kind='pwd',array $proof=[],?array $actor=null):array {
    $actor??=$f->actor('lead');$o=$f->app->pos->create($actor,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $line=$f->app->db->one('SELECT id FROM order_items WHERE order_id=?',[$o['id']]);
    return ['order_id'=>$o['id'],'version'=>1,'discount_id'=>$discount,'allocations'=>[['order_item_id'=>(int)$line['id'],'quantity'=>'1.0000']],
        'proof'=>['checklist_version'=>2,'cardholder_name'=>'Fictional Defense Beneficiary','id_number'=>'DEMO-ID-NOT-GOVERNMENT-001','beneficiary_type'=>$kind,
            'issuing_office'=>'DEMO issuing office, not a real issued credential','document_type'=>$kind==='senior'?'osca_id':'pwd_id',
            'physically_verified'=>true,'holder_matches_document'=>true,'document_details_checked'=>true,
            'registry_check'=>'not_checked','registry_source'=>'none','authenticity_concern'=>'none','review_note'=>'',...$proof]];
}
function bdApprove(Fixture $f,int $id,string $name='owner1',string $decision='approve'):void {
    $a=$f->app;$owner=$f->actor($name);$p=$a->db->record('approval_requests',$id);$context='defense-review-'.$id.'-'.$name;
    $c=$a->factors->webOptions($owner,$context,'get','approval:'.$id.':'.$p['payload_hash']);
    $a->governance->decide($owner,$id,$decision,['identity_review_confirmed'=>true,'challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode($name.':0'),'+/','-_'),'='),'test_verified'=>true]],$context);
}
function bdEvidence(Fixture $f,int $order):array {
    $row=$f->app->db->one('SELECT proof_ciphertext FROM order_discounts WHERE order_id=?',[$order]);
    return json_decode($f->app->crypto->decrypt($row['proof_ciphertext'],'discount:'.$order),true);
}
function bdCounts(Fixture $f):array {$r=[];foreach(['payments','financial_entries','sales_invoices','inventory_transactions','order_discounts'] as $t)$r[$t]=(int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$t)['n'];return $r;}
function bdPayInvoice(Fixture $f,int $order):array {
    $a=$f->app;$o=$a->db->record('customer_orders',$order);$p=$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$order,'version'=>(int)$o['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'submission_key'=>Crypto::token()]);
    return $a->pos->invoice($f->actor('lead'),$p['payment_id']);
}
function bdOwnerLogin(Fixture $f):array {
    $a=$f->app;$context='defense-owner-enrollment';
    $login=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],$context,'synthetic-ip');
    $u=$a->identity->current($login['session_token'],$context,false,['preauth']);
    $c=$a->factors->webOptions($u,$context,'get','login');
    $session=$a->identity->finishLogin($u,['challenge_id'=>$c['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode('owner1:0'),'+/','-_'),'='),'test_verified'=>true]],$context);
    return $a->identity->current($session['session_token'],$context);
}

bdTest('Defense profile uses supplied seller facts and visibly non-government tax placeholders',function(){
    $f=new Fixture();$r=$f->app->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);$p=$r['profile'];
    bdEq($p['business_name'],'Eclissi Cafe and Unlimited Wings');bdEq($p['trade_name'],'Eclissi Cafe');
    bdEq($p['business_address'],'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600');
    bdEq($p['mode'],'demo');bdEq($p['tin'],'DEMO-TIN-NOT-REGISTERED');bdEq($p['branch_code'],'DEMO');bdEq($p['defense_sample'],true);bdEq($p['registration_reviewed'],false);
    bdCheck(str_contains($p['sample_notice'],'fictional'),'Missing sample disclosure.');bdEq($f->app->billingSettings->view($f->actor('lead'))['registration_verified_by_system'],false);
});
bdTest('Defense load enforces canonical fresh owner, version and nonproduction boundary',function(){
    $f=new Fixture();$a=$f->app;
    bdDeny(fn()=>$a->billingSettings->loadDefense([...$f->actor('lead'),'is_owner'=>1],['version'=>0]),'FORBIDDEN');
    bdDeny(fn()=>$a->billingSettings->loadDefense([...$f->actor('owner1'),'factor_at'=>$f->clock->after(-301)],['version'=>0]),'REAUTH_REQUIRED');
    bdDeny(fn()=>$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>2]),'STALE_RECORD');
    $prod=new BillingSettings($a->db,new Config([...$a->config->all(),'APP_ENV'=>'production']),$f->clock,$a->gate,$a->audit);
    bdDeny(fn()=>$prod->loadDefense($f->actor('owner1'),['version'=>0]),'BILLING_DEMO_BOUNDARY');
    bdEq((int)$a->db->one('SELECT COUNT(*) AS n FROM billing_settings')['n'],0);
});
bdTest('Defense replay preserves its allocated serial and does not replace a registered profile',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$r=bdRequest($f,$menu,$pwd);bdPayInvoice($f,$r['order_id']);
    $prefix=$a->billing->profile()['invoice_prefix'];$before=$a->db->one('SELECT * FROM invoice_sequences WHERE prefix=?',[$prefix]);bdCheck($before!==null,'Missing active serial range.');$saved=$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>1]);
    bdEq($saved['replayed'],true);bdEq($a->db->one('SELECT * FROM invoice_sequences WHERE prefix=?',[$prefix]),$before);bdEq($saved['version'],1);
    $p=$a->billing->profile();$p['mode']='verified';$a->db->update('billing_settings',1,['payload'=>Crypto::canonical($p)]);
    bdDeny(fn()=>$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>1]),'BILLING_DEMO_BOUNDARY');
});
bdTest('Defense placeholders cannot be activated as registered values by changing only mode or flag',function(){
    [$f]=bdSetup();$a=$f->app;$p=$a->billing->profile();
    bdDeny(fn()=>$a->billingSettings->save($f->actor('owner1'),[...$p,'version'=>1,'mode'=>'verified','defense_sample'=>false,'registration_reviewed'=>true]),'BILLING_TIN');
    $prod=new BillingSettings($a->db,new Config([...$a->config->all(),'APP_ENV'=>'production','APP_ORIGIN'=>'https://pos.example.test','REQUIRE_HTTPS'=>'1']),$f->clock,$a->gate,$a->audit);
    bdDeny(fn()=>$prod->save($f->actor('owner1'),[...$p,'version'=>1,'mode'=>'verified','defense_sample'=>false,'registration_reviewed'=>true,'tin'=>'999-888-777','branch_code'=>'00001','invoice_prefix'=>'REGISTERED-EXAMPLE']),'BILLING_DEMO_BOUNDARY');
    bdEq($a->billing->profile()['mode'],'demo');
});
bdTest('Official source guide distinguishes Baguio coverage, National ID checks and NCSC information',function(){
    $f=new Fixture();$g=$f->app->billingSettings->verificationGuide($f->actor('lead'));$links=array_column($g['sources'],null,'id');
    bdEq($g['government_api_connected'],false);bdEq($g['system_validated'],false);bdEq($links['baguio_pdao']['url'],'https://paradigm.baguio.gov.ph/');
    bdCheck(str_contains($links['baguio_pdao']['scope'],'Baguio-issued'),'Local registry misrepresented.');bdCheck(str_contains($links['ncsc']['scope'],'not an ID-number verification database'),'NCSC information misrepresented.');
    foreach($links as $link)if($link['url']!==null)bdCheck(str_starts_with($link['url'],'https://'),'Insecure official link.');
});
bdTest('New checklist requires both explicit checks and prevents a guidance page being claimed as a registry',function(){
    [$f,$menu,$senior,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd);unset($r['proof']['holder_matches_document']);
    bdDeny(fn()=>$f->app->pos->discount($f->actor('lead'),$r),'DISCOUNT_CHECKLIST');
    $r=bdRequest($f,$menu,$senior,'senior',['registry_source'=>'ncsc','registry_check'=>'operator_matched','document_type'=>'digital_senior_id']);
    bdDeny(fn()=>$f->app->pos->discount($f->actor('lead'),$r),'DISCOUNT_SOURCE');
    $r=bdRequest($f,$menu,$pwd,'pwd',['registry_source'=>'psa_national_id','registry_check'=>'operator_matched']);
    bdDeny(fn()=>$f->app->pos->discount($f->actor('lead'),$r),'DISCOUNT_SOURCE');bdEq(bdCounts($f)['order_discounts'],0);
});
bdTest('Document inspection applies the unchanged statutory VAT arithmetic without an online lookup',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd);$out=$f->app->pos->discount($f->actor('lead'),$r);
    bdEq($out['totals']['total_amount'],80000);bdEq($out['totals']['vat_removed'],12000);bdEq($out['totals']['statutory_discount'],20000);
    $e=bdEvidence($f,$r['order_id']);bdEq($e['verification_status'],'staff_inspected');bdEq($e['registry_check']['system_validated'],false);bdEq($e['verified_by'],$f->users['lead']);
});
bdTest('Official registry observations are recorded as staff assertions with source and time',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['registry_source'=>'baguio_pdao','registry_check'=>'operator_matched','registry_reference'=>'DEMO observation, no actual query']);
    $f->app->pos->discount($f->actor('lead'),$r);$e=bdEvidence($f,$r['order_id']);
    bdEq($e['verification_status'],'operator_reported_official_match');bdEq($e['registry_check']['source_url'],'https://paradigm.baguio.gov.ph/');
    bdEq($e['registry_check']['system_validated'],false);bdEq($e['registry_check']['operator_assertion'],true);bdEq($e['registry_check']['checked_at'],$f->clock->now());
});
bdTest('Registry absence and outages are inconclusive and do not automatically deny valid manual evidence',function(){
    foreach(['no_match','unavailable'] as $result){
        [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['registry_source'=>'doh_prpwd','registry_check'=>$result]);
        $out=$f->app->pos->discount($f->actor('lead'),$r);bdEq($out['totals']['total_amount'],80000);$e=bdEvidence($f,$r['order_id']);
        bdEq($e['verification_status'],'manual_evidence_registry_inconclusive');bdEq($e['follow_up_recommended'],true);bdEq($e['registry_check']['system_validated'],false);
    }
});
bdTest('An actual mismatch cannot be applied by a staff or owner assertion alone',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['registry_source'=>'issuing_office','registry_check'=>'mismatch','review_note'=>'DEMO conflicting detail needs independent review.']);$before=bdCounts($f);
    bdDeny(fn()=>$f->app->pos->discount($f->actor('lead'),$r),'DISCOUNT_REVIEW_REQUIRED');
    bdDeny(fn()=>$f->app->pos->discount($f->actor('owner1'),$r),'DISCOUNT_REVIEW_REQUIRED');bdEq(bdCounts($f),$before);bdEq((int)$f->app->db->record('customer_orders',$r['order_id'])['total_amount'],112000);
});
bdTest('Unconfirmed holder and document checks remain truthful in a pending independent review',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;
    $r=bdRequest($f,$menu,$pwd,'pwd',['holder_matches_document'=>false,'document_details_checked'=>false,'review_note'=>'DEMO uncertainty; requester could not establish these checks.']);
    bdDeny(fn()=>$a->pos->discount($f->actor('lead'),$r),'DISCOUNT_CHECKLIST');
    $case=$a->pos->requestDiscountReview($f->actor('lead'),$r);$saved=$a->pos->discountReviewDetail($f->actor('lead'),$case['approval_id']);
    bdEq($saved['proof']['holder_matches_document'],false);bdEq($saved['proof']['document_details_checked'],false);bdEq($saved['proof']['authenticity_concern'],'details_mismatch');
    bdDeny(fn()=>$a->governance->decide($f->actor('owner1'),$case['approval_id'],'approve',[],'unconfirmed-review'),'DISCOUNT_REVIEW_CONFIRMATION');
    bdEq(bdCounts($f)['order_discounts'],0);bdApprove($f,$case['approval_id']);
    $a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]);$e=bdEvidence($f,$r['order_id']);
    bdEq($e['holder_matches_document'],false);bdEq($e['document_details_checked'],false);bdEq($e['verification_status'],'independently_reviewed');
    bdEq($e['independent_review']['original_operator_observations_preserved'],true);bdEq($e['independent_review']['system_validated'],false);
});
bdTest('Pending evidence is encrypted, financially inert, deduplicated, and inaccessible to unrelated staff',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'suspected_alteration','review_note'=>'DEMO concern for an independent check.']);$before=bdCounts($f);
    $case=$a->pos->requestDiscountReview($f->actor('lead'),$r);$again=$a->pos->requestDiscountReview($f->actor('lead'),$r);bdEq($again['replayed'],true);bdEq($again['approval_id'],$case['approval_id']);bdEq(bdCounts($f),$before);
    foreach(['approval_requests','audit_events','email_outbox'] as $table){$json=json_encode($a->db->rows('SELECT * FROM '.$table));bdCheck(!str_contains($json,'DEMO-ID-NOT-GOVERNMENT-001')&&!str_contains($json,'Fictional Defense Beneficiary'),'Identity leak in '.$table);}
    bdEq($a->pos->discountReviewDetail($f->actor('lead'),$case['approval_id'])['proof']['id_number'],'DEMO-ID-NOT-GOVERNMENT-001');
    bdDeny(fn()=>$a->pos->discountReviewDetail($f->actor('cashier'),$case['approval_id']),'FORBIDDEN');
    bdDeny(fn()=>$a->pos->discountReviewDetail([...$f->actor('owner1'),'factor_at'=>$f->clock->after(-301)],$case['approval_id']),'REAUTH_REQUIRED');
    bdEq($a->pos->discountReviewDetail($f->actor('owner1'),$case['approval_id'])['system_validated'],false);
});
bdTest('A recorded unresolved review cannot be bypassed by clearing the concern checkbox',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO recorded concern.']);$f->app->pos->requestDiscountReview($f->actor('lead'),$r);
    $r['proof']['authenticity_concern']='none';$r['proof']['review_note']='';bdDeny(fn()=>$f->app->pos->discount($f->actor('lead'),$r),'DISCOUNT_REVIEW_REQUIRED');bdEq(bdCounts($f)['order_discounts'],0);
});
bdTest('An independent owner decision binds execution to the exact encrypted evidence and requester',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO independent document check requested.']);$case=$a->pos->requestDiscountReview($f->actor('lead'),$r);
    bdDeny(fn()=>$a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]),'APPROVAL');bdApprove($f,$case['approval_id']);
    bdDeny(fn()=>$a->pos->executeDiscountReview($f->actor('owner1'),['approval_id'=>$case['approval_id']]),'FORBIDDEN');
    $changed=$r;$changed['proof']['cardholder_name']='Changed beneficiary';$changed['review_approval_id']=$case['approval_id'];
    bdDeny(fn()=>$a->pos->discount($f->actor('lead'),$changed),'APPROVAL');bdEq($a->db->record('approval_requests',$case['approval_id'])['status'],'pending');
    $out=$a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]);bdEq($out['totals']['total_amount'],80000);
    $e=bdEvidence($f,$r['order_id']);bdEq($e['verification_status'],'independently_reviewed');bdEq($e['independent_review']['approval_id'],$case['approval_id']);bdEq((int)$e['independent_review']['decisions'][0]['signer_id'],$f->users['owner1']);
    bdEq($a->db->record('approval_requests',$case['approval_id'])['status'],'consumed');$counts=bdCounts($f);bdDeny(fn()=>$a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]));bdEq(bdCounts($f),$counts);
});
bdTest('The owner requester cannot approve their own identity-review proposal',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO second owner review.']);$case=$f->app->pos->requestDiscountReview($f->actor('owner1'),$r);
    bdDeny(fn()=>bdApprove($f,$case['approval_id'],'owner1'),'SELF_APPROVAL');bdApprove($f,$case['approval_id'],'owner2');
    bdEq($f->app->pos->executeDiscountReview($f->actor('owner1'),['approval_id'=>$case['approval_id']])['identity_status'],'independently_reviewed');
});
bdTest('A changed order cannot consume the old identity review',function(){
    [$f,$menu,,$pwd]=bdSetup();$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO stale-order case.']);$a=$f->app;$case=$a->pos->requestDiscountReview($f->actor('lead'),$r);bdApprove($f,$case['approval_id']);
    $a->pos->setBuyer($f->actor('lead'),['order_id'=>$r['order_id'],'version'=>1,'buyer'=>['name'=>'Different synthetic buyer']]);
    bdDeny(fn()=>$a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]),'STALE_RECORD');bdEq($a->db->record('approval_requests',$case['approval_id'])['status'],'pending');bdEq(bdCounts($f)['order_discounts'],0);
});
bdTest('Expired, rejected, or revoked-owner approval cannot apply a benefit',function(){
    foreach(['expired','rejected','revoked'] as $mode){
        [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO negative approval case.']);$case=$a->pos->requestDiscountReview($f->actor('lead'),$r);
        bdApprove($f,$case['approval_id'],'owner1',$mode==='rejected'?'reject':'approve');
        if($mode==='expired')$f->clock->advance(601);
        if($mode==='revoked')$a->db->update('staff',$f->users['owner1'],['access_version'=>2]);
        bdDeny(fn()=>$a->pos->executeDiscountReview($f->actor('lead'),['approval_id'=>$case['approval_id']]),'APPROVAL');bdEq(bdCounts($f)['order_discounts'],0);
    }
});
bdTest('Enrolled personal PIN staff can request and execute an approved case but cannot sign it',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$lead=$f->actor('lead');$ctx='defense-pin-setup';
    $r=$a->terminals->requestPin($lead,['current_password'=>'A reliable test passphrase 456!'],$ctx,'synthetic-ip');$g=$a->mail->verify($r['challenge_id'],$f->mailCode($r['challenge_id']),$ctx,'synthetic-ip');
    $a->terminals->completePin($lead,['proof'=>$g['proof'],'pin'=>'693827','confirmation'=>'693827'],$ctx);
    $terminal=$a->terminals->enroll(bdOwnerLogin($f),['label'=>'Synthetic identity-review tablet','confirm'=>true]);
    $session=$a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$f->users['lead'],'pin'=>'693827'],'defense-pin','synthetic-ip');
    $op=$a->identity->current($session['session_token'],'defense-pin',false,['pos'],$terminal['terminal_token']);
    $r=bdRequest($f,$menu,$pwd,'pwd',['authenticity_concern'=>'other','review_note'=>'DEMO PIN request.'],$op);$case=$a->pos->requestDiscountReview($op,$r);
    bdDeny(fn()=>$a->governance->decide($op,$case['approval_id'],'approve',[],'defense-pin'),'BACKOFFICE_REQUIRED');
    $list=$a->governance->list($op);bdCheck(in_array($case['approval_id'],array_map('intval',array_column($list['items'],'id')),true),'PIN requester cannot see own pending case.');
    bdApprove($f,$case['approval_id']);bdEq($a->pos->executeDiscountReview($op,['approval_id'=>$case['approval_id']])['identity_status'],'independently_reviewed');
});
bdTest('Defense PDF is downloadable, marked fictional, private by scope and financially read-only',function(){
    [$f,$menu,,$pwd]=bdSetup();$a=$f->app;$r=bdRequest($f,$menu,$pwd);$a->pos->discount($f->actor('lead'),$r);$i=bdPayInvoice($f,$r['order_id']);$before=bdCounts($f);
    $full=$a->pos->copy($f->actor('lead'),$i['invoice_id']);$public=$a->pos->copy(null,0,$i['qr_secret']);$html=InvoiceDocument::html($full);$publicHtml=InvoiceDocument::html($public);
    foreach(['Eclissi Cafe and Unlimited Wings','Roofdeck, Abanao Square Mall','Sample receipt · Not valid for tax','Tax registration not verified','SALES RECEIPT','No printer is required'] as $text)bdCheck(str_contains($html,$text),'Missing PDF content: '.$text);
    bdCheck(!str_contains($html,'VAT Registered TIN'),'Sample implies actual registration.');foreach(['DEMO-TIN-NOT-REGISTERED','DEMO-NO-BIR-PERMIT','DEFENSE SAMPLE ONLY'] as $placeholder)bdCheck(!str_contains($html,$placeholder),'Unverified registration placeholder leaked into receipt.');bdEq(substr_count($html,'Sample receipt · Not valid for tax'),1);bdCheck(!str_contains($publicHtml,'DEMO-ID-NOT-GOVERNMENT-001')&&!str_contains($publicHtml,'Fictional Defense Beneficiary'),'Public PDF identity leak.');
    $pdf=$a->pos->pdf($f->actor('lead'),$i['invoice_id']);$share=$a->pos->pdf(null,0,$i['qr_secret']);
    foreach([$pdf,$share] as $copy){bdCheck(str_starts_with($copy['bytes'],'%PDF-'),'Not a real PDF.');bdEq($copy['content_type'],'application/pdf');}
    bdEq(bdCounts($f),$before);$dir=dirname(__DIR__,3).'/revision51/qa';if(!is_dir($dir))mkdir($dir,0700,true);
    file_put_contents($dir.'/invoice-defense-full.pdf',$pdf['bytes']);file_put_contents($dir.'/invoice-defense-public.pdf',$share['bytes']);
});
bdTest('Changing to the defense profile preserves every existing issued snapshot byte and hash',function(){
    $f=new Fixture();$a=$f->app;$a->reports->open($f->actor('lead'),['opening_float'=>'0']);$menu=$a->db->insert('menu_items',['name'=>'Prior demonstration item','category'=>'Test','price'=>10000,'is_unli'=>0]);
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);$i=bdPayInvoice($f,$o['id']);$before=$a->db->record('invoice_snapshots',$i['invoice_id']);
    $a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);$copy=$a->pos->copy($f->actor('lead'),$i['invoice_id']);
    bdEq($copy['business_name'],'Eclissi Cafe - Test');bdEq($a->db->record('invoice_snapshots',$i['invoice_id']),$before);bdCheck(!isset($copy['billing_profile']['defense_sample'])||!$copy['billing_profile']['defense_sample'],'Old invoice was relabeled.');
});

$failed=count(array_filter($results,fn($r)=>$r['status']==='FAIL'));
$report=['suite'=>'v0.5.1 defense billing and identity review','executed_at'=>gmdate('c'),'php_version'=>PHP_VERSION,'passed'=>count($results)-$failed,'failed'=>$failed,'total'=>count($results),'tests'=>$results,
    'scope'=>'Actual BillingSettings, DiscountVerification, Pos, Governance, PIN access and pinned Dompdf on isolated SQLite. Government observations, buyer IDs and owner factor proofs are synthetic fixture assertions. No government API/real credential/SMTP/BIR registration/Android/device/physical printer tested.'];
file_put_contents(__DIR__.'/defense-billing-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo $report['passed'].'/'.$report['total']." passed\n";exit($failed?1:0);
