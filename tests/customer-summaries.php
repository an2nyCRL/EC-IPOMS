<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Decimal,Problem};
use Eclissi\Modules\{Billing,BillingSettings,InvoiceDocument};
use EclissiTests\{Fixture,TestFactors};

$results=[];$output=getenv('ECIPOMS_SUMMARY_QA_DIR')?:sys_get_temp_dir().'/ec-ipoms-summary-qa';
if(!is_dir($output))mkdir($output,0700,true);
function csTest(string $name,callable $test):void {global $results;try{$test();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}}
function csEq(mixed $a,mixed $b,string $why=''):void {if($a!==$b)throw new RuntimeException($why.' expected '.json_encode($b).' got '.json_encode($a));}
function csCheck(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function csDeny(callable $f,string $type):void {try{$f();}catch(Problem $e){csEq($e->type,$type);return;}throw new RuntimeException('Expected '.$type);}
function csFixture(bool $initialize=true):Fixture {
    $f=new Fixture();$a=$f->app;$cfg=new Config([...$a->config->all(),'APP_ENV'=>'development','BUSINESS_NAME'=>'Eclissi Cafe and Unlimited Wings','BUSINESS_TRADE_NAME'=>'Eclissi Cafe','BUSINESS_ADDRESS'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','INVOICE_PREFIX'=>'EC']);
    $f->app=new Application($cfg,$a->db,$f->clock,new TestFactors());
    if($initialize)$f->app->billingSettings->initializeCustomerSummary();
    return $f;
}
/** Explicit synthetic pre-upgrade settings fixture; no production downgrade route. */
function csStoreUnconfirmed(Fixture $f):array {
    $a=$f->app;$old=$a->db->one('SELECT * FROM billing_settings WHERE id=1');$p=$a->billing->profile();
    foreach(['tax_status_source','tax_status_reported_on','tax_status_reported_timezone','tax_registration_verified_by_system','tax_status_note']as $field)unset($p[$field]);
    $p['tax_status']='unconfirmed';$p['tax_calculation']='unconfirmed_no_vat_assumption';
    $version=(int)($old['record_version']??0)+1;$p=Billing::customerSummaryProfile($p,'billing-'.$version);
    $values=['payload'=>Crypto::canonical($p),'record_version'=>$version,'updated_by'=>$f->users['owner1'],'updated_at'=>$f->clock->now()];
    if($old)$a->db->update('billing_settings',1,$values);else $a->db->insert('billing_settings',['id'=>1,...$values]);
    return $p;
}
function csSale(Fixture $f,int $price=44900,int $quantity=1):array {
    $a=$f->app;if(!$a->db->one("SELECT id FROM business_days WHERE active_slot=1"))$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic meal <safe>','category'=>'Test','price'=>$price,'is_unli'=>0,'stock_tracked'=>0]);
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>$quantity]],'submission_key'=>Crypto::token()]);
    return ['order_id'=>$o['id'],'menu_id'=>$menu];
}
function csDiscount(Fixture $f,int $order,string $kind='senior',int $qty=1):void {
    $a=$f->app;$discount=$a->db->insert('discounts',['name'=>$kind==='senior'?'Senior Citizen':'PWD','kind'=>$kind,'value'=>2000,'requires_validation'=>1]);
    $line=$a->db->one('SELECT id FROM order_items WHERE order_id=?',[$order]);$o=$a->db->record('customer_orders',$order);
    $a->pos->discount($f->actor('lead'),['order_id'=>$order,'version'=>$o['record_version'],'discount_id'=>$discount,'allocations'=>[['order_item_id'=>$line['id'],'quantity'=>$qty.'.0000']],
        'proof'=>['checklist_version'=>2,'cardholder_name'=>'Synthetic beneficiary private name','id_number'=>'TEST-PRIVATE-ID-0099','beneficiary_type'=>$kind,'issuing_office'=>'Synthetic evidence only','document_type'=>$kind==='senior'?'osca_id':'pwd_id','physically_verified'=>true,'holder_matches_document'=>true,'document_details_checked'=>true,'registry_check'=>'not_checked','registry_source'=>'none','authenticity_concern'=>'none','review_note'=>'']]);
}
function csPay(Fixture $f,int $order,string $method='cash',?int $amount=null):array {
    $a=$f->app;$o=$a->db->record('customer_orders',$order);$due=(int)$o['total_amount'];
    $p=$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$order,'version'=>$o['record_version'],'method'=>$method,'amount'=>Decimal::format($amount??$due),'submission_key'=>Crypto::token(),'merchant_verified'=>true,'merchant_reference'=>$method==='cash'?'':'SYNTHETIC-'.Crypto::token(8)]);
    return [...$p,...$a->pos->invoice($f->actor('lead'),$p['payment_id'])];
}
function csLegacyRefund(Fixture $f,int $payment,string $status):int {
    $a=$f->app;$p=$a->db->record('payments',$payment);$payload=Crypto::canonical(['amount'=>Decimal::format((int)$p['settled_amount'])]);
    // Explicit synthetic pre-upgrade record, not a production approval bypass.
    $approval=$a->db->insert('approval_requests',['requested_by'=>$f->users['owner1'],'action'=>'payment.refund','target_id'=>$payment,'target_version'=>1,'payload'=>$payload,'payload_hash'=>hash('sha256',$payload),'reason'=>'Synthetic pre-upgrade refund record','quorum'=>2,'owner_only'=>1,'status'=>'executed','not_before'=>$f->clock->now(),'expires_at'=>$f->clock->after(3600),'created_at'=>$f->clock->now(),'consumed_at'=>$f->clock->now()]);
    $id=$a->db->insert('financial_adjustments',['payment_id'=>$payment,'approval_id'=>$approval,'kind'=>'full_refund','status'=>$status,'amount'=>$p['settled_amount'],'from_method'=>$p['method'],'recorded_by'=>$f->users['owner1'],'business_day_id'=>$p['business_day_id'],'reason'=>'Synthetic pre-upgrade reservation','created_at'=>$f->clock->now()]);
    $a->db->update('payments',$payment,['refund_guard'=>1]);$a->db->update('customer_orders',(int)$p['order_id'],['service_hold'=>1]);
    return $id;
}

csTest('Fresh presentation profile retains the reported non-VAT café identity without invoice registration',function(){
    $f=csFixture(false);$p=$f->app->billing->profile();
    csCheck(Billing::isCustomerSummary($p),'Summary default missing.');csEq($p['tax_status'],'non_vat');csEq($p['tax_status_source'],'business_owner_via_project_user');csEq($p['tax_registration_verified_by_system'],false);csEq($p['vat_registered'],0);csEq($p['vat_rate_bps'],0);
    csEq($p['business_name'],'Eclissi Cafe and Unlimited Wings');csEq($p['trade_name'],'Eclissi Cafe');csCheck(str_contains($p['business_address'],'Abanao Street'),'Address missing.');
    foreach(['tin','branch_code','permit_reference','machine_id','supplier_tin']as $field)csEq($p[$field],'');
});
csTest('CLI initialization and replay retain original invoice sequence counters',function(){
    $f=csFixture(false);$a=$f->app;
    $a->billingSettings->save($f->actor('owner1'),['version'=>0,'mode'=>'demo','business_name'=>'Eclissi Cafe and Unlimited Wings','business_address'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','vat_registered'=>true,'invoice_prefix'=>'OLD-EC','series_start'=>100,'series_end'=>999999,'invoice_padding'=>6]);
    $s=csSale($f,112000);csPay($f,$s['order_id']);$before=$a->db->rows('SELECT * FROM invoice_sequences');$snapshots=$a->db->rows('SELECT * FROM invoice_snapshots');$payments=$a->db->rows('SELECT * FROM payments');
    $oldProfile=csStoreUnconfirmed($f);csEq($oldProfile['tax_status'],'unconfirmed');$out=$a->billingSettings->initializeCustomerSummary();csEq($out['applied'],true);csEq($a->db->rows('SELECT * FROM invoice_sequences'),$before);csEq($a->db->rows('SELECT * FROM invoice_snapshots'),$snapshots);csEq($a->db->rows('SELECT * FROM payments'),$payments);
    $again=$a->billingSettings->initializeCustomerSummary();csEq($again['replayed'],true);csEq($again['version'],$out['version']);csEq($a->db->rows('SELECT * FROM invoice_sequences'),$before);
});
csTest('Initializer preserves registered settings and rejects production summary saves',function(){
    $f=csFixture();$a=$f->app;$p=$a->billing->profile();$p['mode']='verified';$p['vat_registered']=1;$p['vat_rate_bps']=1200;$a->db->update('billing_settings',1,['payload'=>Crypto::canonical($p)]);$before=$a->db->record('billing_settings',1);
    csEq($a->billingSettings->initializeCustomerSummary()['skipped'],true);csEq($a->db->record('billing_settings',1),$before);
    $prod=new BillingSettings($a->db,new Config([...$a->config->all(),'APP_ENV'=>'production']),$f->clock,$a->gate,$a->audit);
    csDeny(fn()=>$prod->saveCustomerSummary($f->actor('owner1'),['version'=>1]),'BILLING_DEMO_BOUNDARY');
});
csTest('Only the current canonical owner may change simple settings and stale saves fail',function(){
    $f=csFixture();$a=$f->app;
    csDeny(fn()=>$a->billingSettings->saveCustomerSummary([...$f->actor('lead'),'is_owner'=>1],['version'=>1]),'FORBIDDEN');
    csDeny(fn()=>$a->billingSettings->saveCustomerSummary($f->actor('owner1'),['version'=>0]),'STALE_RECORD');
    $saved=$a->billingSettings->saveCustomerSummary($f->actor('owner1'),['version'=>1,'footer_note'=>'Thank you <script>private</script>']);csEq($saved['version'],2);csEq($saved['profile']['tin'],'');csEq($saved['profile']['tax_status'],'non_vat');csEq($saved['profile']['tax_status_reported_on'],'2026-11-19');
    csEq($a->billingSettings->initializeCustomerSummary()['version'],2);csEq($a->billingSettings->view($f->actor('lead'))['can_edit'],false);csEq($a->billingSettings->view($f->actor('lead'))['summary_mode'],true);
});
csTest('Earlier fictional tax profile actions cannot replace an enabled summary',function(){
    $f=csFixture();$a=$f->app;$before=$a->db->record('billing_settings',1);
    csDeny(fn()=>$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>1]),'SUMMARY_MODE');
    csDeny(fn()=>$a->billingSettings->save($f->actor('owner1'),['version'=>1,'mode'=>'demo','vat_registered'=>true]),'SUMMARY_MODE');
    csEq($a->db->record('billing_settings',1),$before);
});
csTest('Senior and PWD summaries apply twenty percent only to the selected eligible portion',function(){
    foreach(['senior','pwd']as $kind){$f=csFixture();$s=csSale($f,44900,2);csDiscount($f,$s['order_id'],$kind);$o=$f->app->db->record('customer_orders',$s['order_id']);$t=json_decode($o['tax_json'],true);
        csEq((int)$o['total_amount'],80820);csEq($t['statutory_discount'],8980);csEq($t['vat_removed'],0);csEq($t['vat_amount'],0);csEq($t['non_vat_sales'],80820);csEq($t['unclassified_sales'],0);csEq($t['tax_registration'],'NON-VAT');}
});
csTest('Checkout requires no fabricated buyer identity and generates a frozen summary',function(){
    $f=csFixture();$s=csSale($f);$paid=csPay($f,$s['order_id'],'cash',50000);$copy=$f->app->pos->copy($f->actor('lead'),$paid['invoice_id']);
    csEq($copy['document_kind'],'customer_summary');csEq($copy['total_due'],44900);csEq($copy['change'],5100);csEq((int)$f->app->db->one('SELECT COUNT(*) AS n FROM invoice_buyers')['n'],0);
    csEq($copy['items'][0]['tax_registration'],'NON-VAT');csCheck(!isset($copy['buyer']),'Buyer identity was invented.');
});
csTest('Summary HTML has one compact notice, exact transaction amounts and no tax or buyer form fields',function(){
    $f=csFixture();$s=csSale($f);csDiscount($f,$s['order_id'],'senior');$paid=csPay($f,$s['order_id'],'cash',40000);$copy=$f->app->pos->copy($f->actor('lead'),$paid['invoice_id']);$before=serialize($copy);$html=InvoiceDocument::html($copy);
    foreach(['PAYMENT SUMMARY','Senior Citizen','PHP 449.00','PHP 89.80','PHP 359.20','PHP 40.80','Synthetic meal &lt;safe&gt;']as $value)csCheck(str_contains($html,$value),'Missing '.$value);
    foreach(['VAT','TIN:','Buyer details','Sold to','Signature:','TEST-PRIVATE-ID-0099','Synthetic beneficiary private name','DEMONSTRATION','Sample receipt']as $value)csCheck(!str_contains($html,$value),'Unexpected '.$value);
    csEq(substr_count($html,'Customer payment summary · Not a tax invoice'),1);csEq(serialize($copy),$before);
});
csTest('Private customer name is optional, escaped, and never exposed by a customer QR',function(){
    $f=csFixture();$a=$f->app;$s=csSale($f);$a->pos->setBuyer($f->actor('lead'),['order_id'=>$s['order_id'],'version'=>1,'buyer'=>['name'=>'Private <buyer>']]);$paid=csPay($f,$s['order_id']);
    $private=$a->pos->copy($f->actor('lead'),$paid['invoice_id']);csCheck(str_contains(InvoiceDocument::html($private),'Private &lt;buyer&gt;'),'Optional name missing/unsafe.');
    $public=$a->pos->copy($f->actor('owner1'),0,$paid['qr_secret']);csCheck(!isset($public['buyer'])&&!isset($public['cashier']),'Public identity leak.');csCheck(!str_contains(InvoiceDocument::html($public),'Private'),'Public name rendered.');
});
csTest('Authenticated history copies need no code while anonymous sequential-number access fails',function(){
    $f=csFixture();$s=csSale($f);$paid=csPay($f,$s['order_id']);$a=$f->app;
    csEq($a->pos->copy($f->actor('lead'),$paid['invoice_id'])['invoice_id'],$paid['invoice_id']);
    csDeny(fn()=>$a->pos->copy(null,$paid['invoice_id']),'LOGIN_REQUIRED');
    csDeny(fn()=>$a->pos->copy(null,0,'invented-customer-token'),'RECEIPT_UNAVAILABLE');
    $f->clock->advance(86401);csDeny(fn()=>$a->pos->copy(null,0,$paid['qr_secret']),'RECEIPT_UNAVAILABLE');
});
csTest('Existing VAT invoice remains byte-equivalent and renders its original tax breakdown after upgrade',function(){
    $f=csFixture(false);$a=$f->app;$a->billingSettings->save($f->actor('owner1'),['version'=>0,'mode'=>'demo','business_name'=>'Historic tax fixture','business_address'=>'Synthetic historical address','vat_registered'=>true,'invoice_prefix'=>'VAT-HISTORY','series_start'=>1,'series_end'=>9999,'invoice_padding'=>4]);
    $s=csSale($f,112000);$paid=csPay($f,$s['order_id']);$before=$a->db->record('invoice_snapshots',$paid['invoice_id']);$html=InvoiceDocument::html($a->pos->copy($f->actor('lead'),$paid['invoice_id']));
    $a->billingSettings->initializeCustomerSummary();csEq($a->db->record('invoice_snapshots',$paid['invoice_id']),$before);csEq(InvoiceDocument::html($a->pos->copy($f->actor('lead'),$paid['invoice_id'])),$html);csCheck(str_contains($html,'VAT amount (included)'),'Historical VAT missing.');
});
csTest('Explicit unpaid refresh preserves saved item prices, quantities and option rows',function(){
    $f=csFixture(false);$a=$f->app;csStoreUnconfirmed($f);
    $s=csSale($f,112000,2);$lines=$a->db->rows('SELECT * FROM order_items');$options=$a->db->rows('SELECT * FROM order_item_profiles');$a->billingSettings->initializeCustomerSummary();$a->db->update('menu_items',$s['menu_id'],['price'=>99900]);
    $detail=$a->pos->detail($f->actor('lead'),$s['order_id']);csEq($detail['billing_profile_changed'],true);csEq($detail['can_refresh_totals'],true);
    $r=$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>1]);csEq($r['totals']['total_amount'],224000);csEq($a->db->rows('SELECT * FROM order_items'),$lines);csEq($a->db->rows('SELECT * FROM order_item_profiles'),$options);csEq($a->pos->detail($f->actor('lead'),$s['order_id'])['billing_profile_changed'],false);
    csDeny(fn()=>$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>1]),'STALE_RECORD');csEq($a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>2])['replayed'],true);
});
csTest('Refresh never clears beneficiary evidence or changes a paid order',function(){
    $f=csFixture();$a=$f->app;$s=csSale($f);csDiscount($f,$s['order_id']);$before=$a->db->rows('SELECT * FROM order_discounts');$o=$a->db->record('customer_orders',$s['order_id']);
    csDeny(fn()=>$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>$o['record_version']]),'DISCOUNTS_REVIEW_REQUIRED');csEq($a->db->rows('SELECT * FROM order_discounts'),$before);
    csPay($f,$s['order_id']);$o=$a->db->record('customer_orders',$s['order_id']);csDeny(fn()=>$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>$o['record_version']]),'ORDER_STATE');
});
csTest('New refund reservations are blocked without changing payment or approval history',function(){
    $f=csFixture();$s=csSale($f);$p=csPay($f,$s['order_id']);$a=$f->app;$before=$a->db->record('payments',$p['payment_id']);
    csDeny(fn()=>$a->finance->reserve($f->actor('owner1'),['payment_id'=>$p['payment_id'],'version'=>1,'kind'=>'full_refund','amount'=>'449.00','approval_id'=>123]),'REFUNDS_DEFERRED');
    csEq($a->db->record('payments',$p['payment_id']),$before);csEq((int)$a->db->one('SELECT COUNT(*) AS n FROM financial_adjustments')['n'],0);
});
csTest('Legacy unstarted refund can be released but cannot begin settlement',function(){
    $f=csFixture();$s=csSale($f);$p=csPay($f,$s['order_id']);$a=$f->app;$id=csLegacyRefund($f,$p['payment_id'],'reserved');
    csDeny(fn()=>$a->finance->transition($f->actor('owner1'),['id'=>$id,'version'=>1,'status'=>'settling']),'REFUNDS_DEFERRED');
    csDeny(fn()=>$a->finance->transition($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'failed','verified'=>true,'settlement_reference'=>'NEVER-STARTED']),'FORBIDDEN');
    $a->finance->transition($f->actor('owner1'),['id'=>$id,'version'=>1,'status'=>'failed','verified'=>true,'settlement_reference'=>'SYNTHETIC-NO-RETURN']);
    csEq((int)$a->db->record('payments',$p['payment_id'])['refund_guard'],0);csEq((int)$a->db->record('customer_orders',$s['order_id'])['service_hold'],0);csEq((int)$a->db->one("SELECT COUNT(*) AS n FROM financial_entries WHERE type='refund'")['n'],0);
});
csTest('Already uncertain legacy refund keeps owner reconciliation and immutable original document',function(){
    $f=csFixture();$s=csSale($f);$p=csPay($f,$s['order_id']);$a=$f->app;$id=csLegacyRefund($f,$p['payment_id'],'reconciliation_required');$snapshot=$a->db->record('invoice_snapshots',$p['invoice_id']);
    csDeny(fn()=>$a->finance->transition($f->actor('owner1'),['id'=>$id,'version'=>1,'status'=>'settled','verified'=>false,'settlement_reference'=>'SYNTHETIC-RETURN']),'SETTLEMENT');
    $a->finance->transition($f->actor('owner1'),['id'=>$id,'version'=>1,'status'=>'settled','verified'=>true,'settlement_reference'=>'SYNTHETIC-RETURN']);
    csEq((int)$a->db->one("SELECT amount FROM financial_entries WHERE adjustment_id=? AND type='refund'",[$id])['amount'],-44900);csEq($a->db->record('invoice_snapshots',$p['invoice_id']),$snapshot);
});
csTest('Actual locked Dompdf creates cash and PWD customer summary PDFs with retained privacy',function(){
    global $output;
    csCheck(class_exists(Dompdf\Dompdf::class),'Install the real locked Dompdf runtime for this test.');
    foreach(['cash','pwd-public']as $kind){$f=csFixture();$s=csSale($f,44900,2);if($kind==='pwd-public')csDiscount($f,$s['order_id'],'pwd');$p=csPay($f,$s['order_id'],'cash',100000);$a=$f->app;$before=$a->db->record('invoice_snapshots',$p['invoice_id']);
        $doc=$kind==='cash'?$a->pos->pdf($f->actor('lead'),$p['invoice_id']):$a->pos->pdf(null,0,$p['qr_secret']);csCheck(str_starts_with($doc['bytes'],'%PDF-'),'Not a PDF.');csCheck(str_starts_with($doc['filename'],'Payment-Summary-'),'Wrong filename.');file_put_contents($output.'/summary-'.$kind.'.pdf',$doc['bytes']);
        csEq($a->db->record('invoice_snapshots',$p['invoice_id']),$before);}
});

$failed=count(array_filter($results,fn($r)=>!$r['pass']));
$report=['suite'=>'v0.6.1 customer summaries and deferred refunds','php'=>PHP_VERSION,'database'=>'native PDO SQLite synthetic fixtures','dompdf'=>class_exists(Composer\InstalledVersions::class)?Composer\InstalledVersions::getPrettyVersion('dompdf/dompdf'):null,'passed'=>count($results)-$failed,'failed'=>$failed,'tests'=>$results,
    'scope'=>'Actual billing, settings, Pos, Finance and locked PDF rendering with synthetic data. Owner-factor assertions use TestFactors; legacy refunds are explicitly seeded pre-upgrade fixtures. No actual tax registration, government ID, owner hardware, external refund, Gmail, Docker host or phone is asserted.' ];
file_put_contents($output.'/customer-summary-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo "\n{$report['passed']}/".count($results)." passed.\n";exit($failed?1:0);
