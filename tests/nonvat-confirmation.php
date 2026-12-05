<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Decimal,Problem};
use Eclissi\Modules\{Billing,BillingSettings,InvoiceDocument};
use EclissiTests\{Fixture,TestFactors};

$results=[];$output=getenv('ECIPOMS_NONVAT_QA_DIR')?:sys_get_temp_dir().'/ec-ipoms-nonvat-qa';
if(!is_dir($output))mkdir($output,0700,true);
function nvTest(string $name,callable $test):void {global $results;try{$test();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}}
function nvEq(mixed $actual,mixed $expected,string $why=''):void {if($actual!==$expected)throw new RuntimeException($why.' expected '.json_encode($expected).' got '.json_encode($actual));}
function nvCheck(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function nvDeny(callable $f,string $type):void {try{$f();}catch(Problem $e){nvEq($e->type,$type);return;}throw new RuntimeException('Expected '.$type);}
function nvFixture(bool $initialize=false,array $config=[]):Fixture {
    $f=new Fixture();$old=$f->app;$cfg=new Config([...$old->config->all(),'APP_ENV'=>'development','BUSINESS_NAME'=>'Eclissi Cafe and Unlimited Wings','BUSINESS_TRADE_NAME'=>'Eclissi Cafe','BUSINESS_ADDRESS'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','INVOICE_PREFIX'=>'EC',...$config]);
    $f->app=new Application($cfg,$old->db,$f->clock,new TestFactors());
    if($initialize)$f->app->billingSettings->initializeCustomerSummary();
    return $f;
}
/** Explicit historical fixture: the production API has no summary downgrade operation. */
function nvOldProfile(Fixture $f):array {
    $a=$f->app;$old=$a->db->one('SELECT * FROM billing_settings WHERE id=1');$p=$a->billing->profile();
    foreach(['tax_status_source','tax_status_reported_on','tax_status_reported_timezone','tax_registration_verified_by_system','tax_status_note']as $field)unset($p[$field]);
    $p['tax_status']='unconfirmed';$p['tax_calculation']='unconfirmed_no_vat_assumption';$version=(int)($old['record_version']??0)+1;
    $p=Billing::customerSummaryProfile($p,'billing-'.$version);$values=['payload'=>Crypto::canonical($p),'record_version'=>$version,'updated_by'=>$f->users['owner1'],'updated_at'=>$f->clock->now()];
    if($old)$a->db->update('billing_settings',1,$values);else $a->db->insert('billing_settings',['id'=>1,...$values]);
    return $p;
}
function nvSale(Fixture $f,int $price=44900,int $quantity=1,?string $discount=null):array {
    $a=$f->app;if(!$a->db->one('SELECT id FROM business_days WHERE active_slot=1'))$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic confirmation meal','category'=>'Test','price'=>$price,'is_unli'=>0,'stock_tracked'=>0]);
    $order=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>$quantity]],'submission_key'=>Crypto::token()]);
    if($discount!==null){
        $name=$discount==='senior'?'Senior Citizen':'PWD';$existing=$a->db->one('SELECT id FROM discounts WHERE name=?',[$name]);
        $id=$existing?(int)$existing['id']:$a->db->insert('discounts',['name'=>$name,'kind'=>$discount,'value'=>2000,'requires_validation'=>1]);
        $line=$a->db->one('SELECT id FROM order_items WHERE order_id=?',[$order['id']]);
        $a->pos->discount($f->actor('lead'),['order_id'=>$order['id'],'version'=>1,'discount_id'=>$id,'allocations'=>[['order_item_id'=>$line['id'],'quantity'=>'1.0000']],
            'proof'=>['checklist_version'=>2,'cardholder_name'=>'Synthetic private person','id_number'=>'SYNTHETIC-NOT-VALID-ID','beneficiary_type'=>$discount,'issuing_office'=>'Synthetic test only','document_type'=>$discount==='senior'?'osca_id':'pwd_id','physically_verified'=>true,'holder_matches_document'=>true,'document_details_checked'=>true,'registry_check'=>'not_checked','registry_source'=>'none','authenticity_concern'=>'none','review_note'=>'']]);
    }
    return ['order_id'=>(int)$order['id'],'menu_id'=>$menu];
}
function nvPay(Fixture $f,int $order):array {
    $a=$f->app;$o=$a->db->record('customer_orders',$order);
    $p=$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$order,'version'=>$o['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'submission_key'=>Crypto::token()]);
    return [...$p,...$a->pos->invoice($f->actor('lead'),$p['payment_id'])];
}
function nvRows(Fixture $f,array $tables):array {$out=[];foreach($tables as $table)$out[$table]=$f->app->db->rows('SELECT * FROM '.$table.' ORDER BY id');return $out;}

nvTest('Known fresh café records owner-reported non-VAT provenance without claiming invoice readiness',function(){
    $f=nvFixture();$p=$f->app->billing->profile();
    nvEq($p['tax_status'],'non_vat');nvEq($p['tax_calculation'],'non_vat_selling_price');nvEq($p['tax_status_source'],'business_owner_via_project_user');nvEq($p['tax_status_reported_on'],'2026-11-19');nvEq($p['tax_status_reported_timezone'],'Asia/Manila');nvEq($p['tax_registration_verified_by_system'],false);
    nvEq($p['mode'],'demo');nvEq($p['document_kind'],'customer_summary');nvEq($p['registration_reviewed'],false);nvEq($p['vat_registered'],0);nvEq($p['vat_rate_bps'],0);
    foreach(['tin','branch_code','permit_reference','machine_id','supplier_tin']as $field)nvEq($p[$field],'');
    nvCheck(Billing::missingRegistration($p)!==[],'The summary was represented as a registered invoice.');
});
nvTest('The business assertion is not assigned to an unrelated fresh café or conflicting configuration',function(){
    $f=nvFixture(false,['BUSINESS_NAME'=>'Different café']);nvEq($f->app->billing->profile()['tax_status'],'unconfirmed');$before=nvRows($f,['billing_settings','audit_events']);$r=$f->app->billingSettings->initializeCustomerSummary();nvEq($r['review_needed'],true);nvEq(nvRows($f,['billing_settings','audit_events']),$before);
    foreach([['VAT_REGISTERED'=>'1'],['TIN'=>'123456789'],['BILLING_MODE'=>'verified']]as $config){$x=nvFixture(false,$config);nvCheck(!Billing::isCustomerSummary($x->app->billing->profile()),'Conflicting fresh configuration was overwritten.');nvEq($x->app->billingSettings->initializeCustomerSummary()['review_needed'],true);}
});
nvTest('Exact unconfirmed summary upgrades once while preserving keys, paid snapshots and counters',function(){
    $f=nvFixture();$a=$f->app;nvOldProfile($f);$s=nvSale($f,44900,1,'senior');$paid=nvPay($f,$s['order_id']);
    $copy=$a->pos->copy($f->actor('lead'),$paid['invoice_id']);$before=nvRows($f,['staff','authenticators','customer_orders','order_items','order_discounts','discount_allocations','payments','financial_entries','sales_invoices','invoice_snapshots','invoice_sequences']);$config=$a->config->all();
    $r=$a->billingSettings->initializeCustomerSummary();nvEq($r['applied'],true);nvEq($r['version'],2);nvEq($r['profile']['tax_status'],'non_vat');nvEq(nvRows($f,array_keys($before)),$before);nvEq($a->config->all(),$config);nvEq($a->pos->copy($f->actor('lead'),$paid['invoice_id']),$copy);
    $after=nvRows($f,['billing_settings','audit_events','invoice_sequences']);nvEq($a->billingSettings->initializeCustomerSummary()['replayed'],true);nvEq(nvRows($f,array_keys($after)),$after);nvCheck($a->audit->verify()['events']>0,'Audit verification failed.');
});
nvTest('Exact retired fictional defense profile converts while retaining its issued VAT document and serial',function(){
    $f=nvFixture();$a=$f->app;$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);$s=nvSale($f,112000,1,'senior');$paid=nvPay($f,$s['order_id']);
    $oldCopy=$a->pos->copy($f->actor('lead'),$paid['invoice_id']);$before=nvRows($f,['customer_orders','payments','invoice_snapshots','sales_invoices','invoice_sequences']);$oldHtml=InvoiceDocument::html($oldCopy);
    nvEq($oldCopy['tax_totals']['total_amount'],80000);nvEq($a->billingSettings->initializeCustomerSummary()['applied'],true);nvEq(nvRows($f,array_keys($before)),$before);nvEq(InvoiceDocument::html($a->pos->copy($f->actor('lead'),$paid['invoice_id'])),$oldHtml);
    $p=$a->billing->profile();nvEq($p['tax_status'],'non_vat');nvEq($p['tin'],'');nvCheck(!isset($p['defense_sample_version']),'Retired fixture marker survived.');
    $new=nvSale($f,112000,1,'senior');$next=nvPay($f,$new['order_id']);nvEq((int)$a->db->record('payments',$next['payment_id'])['settled_amount'],89600);nvEq($next['invoice_number'],'EC-00000002');
});
nvTest('Changed fictional VAT or registered profiles are preserved for review',function(){
    foreach(['machine_id'=>'ACTUAL-OR-CHANGED','vat_registered'=>0,'permit_reference'=>'different','mode'=>'verified','invoice_prefix'=>'CUSTOM']as $field=>$value){
        $f=nvFixture();$a=$f->app;$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);$p=$a->billing->profile();$p[$field]=$value;$a->db->update('billing_settings',1,['payload'=>Crypto::canonical($p)]);$before=nvRows($f,['billing_settings','invoice_sequences','audit_events']);
        $r=$a->billingSettings->initializeCustomerSummary();nvEq($r['review_needed'],true);nvEq($r['skipped'],true);nvEq(nvRows($f,array_keys($before)),$before,$field);
    }
});
nvTest('Conflicting unconfirmed summary metadata is never silently normalized by the upgrade',function(){
    foreach(['business_name'=>'Different café','business_address'=>'Changed address','tax_assumption_note'=>'Custom tax instructions','business_details_source'=>'Custom source','tax_status'=>'non_vat','tax_calculation'=>'custom','tin'=>'123456789','vat_registered'=>1,'registration_reviewed'=>true,'custom_tax_rule'=>true]as $field=>$value){
        $f=nvFixture();$a=$f->app;$p=nvOldProfile($f);$p[$field]=$value;$a->db->update('billing_settings',1,['payload'=>Crypto::canonical($p)]);$before=nvRows($f,['billing_settings','audit_events']);
        $r=$a->billingSettings->initializeCustomerSummary();nvEq($r['review_needed'],true);nvEq(nvRows($f,array_keys($before)),$before,$field);
    }
});
nvTest('Changing a summary footer retains the reported status and exact provenance',function(){
    $f=nvFixture(true);$a=$f->app;$before=$a->billing->profile();$r=$a->billingSettings->saveCustomerSummary($f->actor('owner1'),['version'=>1,'footer_note'=>'Thank you for visiting.']);
    foreach(['tax_status','tax_calculation','tax_status_source','tax_status_reported_on','tax_status_reported_timezone','tax_registration_verified_by_system','tax_status_note','business_details_source']as $field)nvEq($r['profile'][$field],$before[$field],$field);
    nvEq($r['profile']['footer_note'],'Thank you for visiting.');nvEq($r['version'],2);nvEq($a->billingSettings->initializeCustomerSummary()['replayed'],true);
    nvDeny(fn()=>$a->billingSettings->saveCustomerSummary($f->actor('owner1'),['version'=>1,'footer_note'=>'stale']),'STALE_RECORD');nvDeny(fn()=>$a->billingSettings->saveCustomerSummary($f->actor('lead'),['version'=>2]),'FORBIDDEN');
});
nvTest('Editing preserved unconfirmed display details does not fabricate tax confirmation',function(){
    $f=nvFixture();$a=$f->app;$p=nvOldProfile($f);$p['business_details_source']='Preserved custom provenance';$a->db->update('billing_settings',1,['payload'=>Crypto::canonical($p)]);
    $r=$a->billingSettings->saveCustomerSummary($f->actor('owner1'),['version'=>1,'footer_note'=>'New display note']);nvEq($r['profile']['tax_status'],'unconfirmed');nvEq($r['profile']['business_details_source'],'Preserved custom provenance');nvCheck(!isset($r['profile']['tax_status_reported_on']),'An owner confirmation was invented.');
});
nvTest('Both statutory benefits use twenty percent of a non-VAT selling price',function(){
    foreach(['senior','pwd']as $kind){$f=nvFixture(true);$s=nvSale($f,44900,1,$kind);$t=json_decode($f->app->db->record('customer_orders',$s['order_id'])['tax_json'],true);
        nvEq($t['statutory_discount'],8980);nvEq($t['total_amount'],35920);nvEq($t['non_vat_sales'],35920);nvEq($t['unclassified_sales'],0);nvEq($t['tax_registration'],'NON-VAT');nvEq($t['vat_removed'],0);nvEq($t['vat_amount'],0);nvEq($t['vat_exempt_sales'],0);
    }
});
nvTest('Mixed portions retain the other diner price and no discount overlap is accepted',function(){
    $f=nvFixture(true);$s=nvSale($f,44900,2,'pwd');$t=json_decode($f->app->db->record('customer_orders',$s['order_id'])['tax_json'],true);nvEq($t['eligible_discount_amount'],44900);nvEq($t['statutory_discount'],8980);nvEq($t['total_amount'],80820);
    nvDeny(fn()=>$f->app->billing->compute([['line_total'=>44900]],[['kind'=>'senior','eligible_amount'=>44900],['kind'=>'pwd','eligible_amount'=>44900]]),'DISCOUNT');
});
nvTest('Centavo rounding uses the eligible selling price without dividing it by 1.12',function(){
    $f=nvFixture(true);foreach([1=>0,3=>1,44901=>8980,44903=>8981]as $gross=>$discount){$t=$f->app->billing->compute([['line_total'=>$gross]],[['kind'=>'pwd','eligible_amount'=>$gross]]);nvEq($t['statutory_discount'],$discount);nvEq($t['total_amount'],$gross-$discount);nvEq($t['vat_removed'],0);}
});
nvTest('Old unconfirmed totals retain their classification when recomputed with their saved profile',function(){
    $f=nvFixture();$old=nvOldProfile($f);$a=$f->app;$before=$a->billing->compute([['line_total'=>44900]],[['kind'=>'senior','eligible_amount'=>44900]],$old);$a->billingSettings->initializeCustomerSummary();
    nvEq($a->billing->compute([['line_total'=>44900]],[['kind'=>'senior','eligible_amount'=>44900]],$old),$before);nvEq($before['tax_registration'],'UNCONFIRMED');nvEq($before['non_vat_sales'],0);nvEq($before['unclassified_sales'],35920);
});
nvTest('One mixed sales report preserves historical VAT and unconfirmed buckets without counting twice',function(){
    $f=nvFixture();$a=$f->app;$a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);$vat=nvSale($f,112000);nvPay($f,$vat['order_id']);
    nvOldProfile($f);$old=nvSale($f,44900,1,'senior');nvPay($f,$old['order_id']);$before=nvRows($f,['payments','invoice_snapshots','financial_entries']);$a->billingSettings->initializeCustomerSummary();nvEq(nvRows($f,array_keys($before)),$before);
    $current=nvSale($f,44900,1,'pwd');nvPay($f,$current['order_id']);$r=$a->reports->report($f->actor('lead'),['type'=>'sales']);$t=$r['summary'];
    nvEq($t['sale_transaction_count'],3);nvEq($t['food_collections'],183840);nvEq($t['net_receipts'],183840);nvEq($t['gross_food_amount'],201800);nvEq($t['statutory_discounts'],17960);nvEq($t['vatable_sales'],100000);nvEq($t['vat_amount'],12000);nvEq($t['non_vat_sales'],35920);nvEq($t['customer_summary_sales'],35920);nvEq($t['vat_exempt_sales'],0);nvEq($t['vat_removed'],0);
    nvEq($t['vatable_sales']+$t['vat_amount']+$t['non_vat_sales']+$t['customer_summary_sales'],$t['food_collections']);$ledger=nvRows($f,['payments','financial_entries']);nvEq($a->reports->report($f->actor('owner1'),['type'=>'sales'])['summary'],$t);nvEq(nvRows($f,array_keys($ledger)),$ledger);
});
nvTest('An unpaid order keeps its old profile until an explicit versioned refresh',function(){
    $f=nvFixture();$a=$f->app;nvOldProfile($f);$s=nvSale($f,44900,2);$before=$a->db->record('customer_orders',$s['order_id']);$lines=nvRows($f,['order_items','order_item_profiles']);$r=$a->billingSettings->initializeCustomerSummary();nvEq($r['pending_orders_needing_review'],1);nvEq($a->db->record('customer_orders',$s['order_id']),$before);
    nvEq($a->pos->detail($f->actor('lead'),$s['order_id'])['billing_profile_changed'],true);nvDeny(fn()=>nvPay($f,$s['order_id']),'BILLING_PROFILE_CHANGED');nvEq((int)$a->db->one('SELECT COUNT(*) AS n FROM payments')['n'],0);$a->db->update('menu_items',$s['menu_id'],['price'=>99900]);$totals=$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>1])['totals'];
    nvEq($totals['total_amount'],89800);nvEq($totals['tax_registration'],'NON-VAT');nvEq(nvRows($f,array_keys($lines)),$lines);nvDeny(fn()=>$a->pos->repricePending($f->actor('lead'),['id'=>$s['order_id'],'version'=>1]),'STALE_RECORD');
});
nvTest('Invalid summary tax combinations fail rather than silently applying a new tax interpretation',function(){
    $f=nvFixture(true);$p=$f->app->billing->profile();foreach([['tax_status'=>'VAT'],['vat_registered'=>1],['vat_rate_bps'=>1200],['tax_calculation'=>'unconfirmed_no_vat_assumption']]as $change)nvDeny(fn()=>$f->app->billing->compute([['line_total'=>44900]],[],[...$p,...$change]),'BILLING_CONFIG');
});
nvTest('New downloadable summary stays a private-safe payment document rather than a tax invoice',function(){
    global $output;$f=nvFixture(true);$a=$f->app;$s=nvSale($f,44900,1,'pwd');$paid=nvPay($f,$s['order_id']);$copy=$a->pos->copy(null,0,$paid['qr_secret']);nvEq($copy['billing_profile']['tax_status'],'non_vat');nvEq($copy['items'][0]['tax_registration'],'NON-VAT');
    $html=InvoiceDocument::html($copy);nvEq(substr_count($html,'Customer payment summary · Not a tax invoice'),1);foreach(['SYNTHETIC-NOT-VALID-ID','Synthetic private person','TIN:','VAT amount','DEMO-TIN']as $text)nvCheck(!str_contains($html,$text),'Public summary leaked '.$text);
    nvCheck(str_contains($html,'PHP 359.20'),'Net amount missing.');$before=nvRows($f,['invoice_snapshots','payments']);$pdf=$a->pos->pdf(null,0,$paid['qr_secret']);nvCheck(str_starts_with($pdf['bytes'],'%PDF-'),'Actual PDF was not generated.');file_put_contents($output.'/nonvat-pwd-customer-summary.pdf',$pdf['bytes']);file_put_contents($output.'/nonvat-pwd-customer-summary.html',$html);nvEq(nvRows($f,array_keys($before)),$before);
});

$failed=count(array_filter($results,fn($r)=>!$r['pass']));
$report=['suite'=>'v0.6.1 owner-reported non-VAT confirmation','php'=>PHP_VERSION,'database'=>'native PDO SQLite synthetic fixtures','dompdf'=>class_exists(Composer\InstalledVersions::class)?Composer\InstalledVersions::getPrettyVersion('dompdf/dompdf'):null,'passed'=>count($results)-$failed,'failed'=>$failed,'tests'=>$results,
    'scope'=>'Actual Billing, BillingSettings, Pos, Reports, audit and locked PDF rendering. Confirmation provenance is the owner assertion relayed by the project user on 19 November 2026 Asia/Manila; not government verification. TestFactors and private synthetic identity data are used. No actual government-ID lookup, real owner hardware, MySQL concurrency, Docker host, Gmail delivery or device network test.' ];
file_put_contents($output.'/nonvat-confirmation-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo "\n{$report['passed']}/".count($results)." passed.\n";exit($failed?1:0);
