<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Eclissi\Modules\InvoiceDocument;

// Actual PHP receipt renderer with synthetic saved snapshots. No database is
// exercised. Set ECIPOMS_REQUIRE_RECEIPT_PDF=1 to require the actual locked
// Dompdf runtime and render PDFs; it must be installed rather than substituted.
$results=[];
$out=getenv('ECIPOMS_RECEIPT_QA_DIR')?:'';
if($out!==''&&!is_dir($out)&&!mkdir($out,0700,true))throw new RuntimeException('Cannot create QA directory.');
function prCheck(string $name,callable $check):void {
    global $results;
    try{$check();$results[]=['name'=>$name,'pass'=>true];}
    catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];}
}
function prRequire(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);}
function prSnapshot():array {
    return [
        'billing_mode'=>'demo','privacy_reduced'=>false,'legacy_profile'=>false,
        'business_name'=>'Eclissi Cafe and Unlimited Wings',
        'business_address'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600',
        'tin'=>'DEMO-TIN-NOT-REGISTERED','invoice_number'=>'DEMO-DEFENSE-00000001',
        'issued_at'=>'2026-11-18 13:30:00','transaction_at'=>'2026-11-18 13:29:00',
        'cashier'=>'Operator private name','method'=>'cash','total_due'=>103800,
        'withholding_tax'=>0,'tender'=>110000,'change'=>6200,
        'buyer'=>['name'=>'Private buyer <name>','tin'=>'PRIVATE-BUYER-TIN','address'=>'Private buyer address'],
        'billing_profile'=>[
            'trade_name'=>'Eclissi Cafe','vat_registered'=>1,'defense_sample'=>true,
            'branch_code'=>'DEMO','series_id'=>1,'invoice_prefix'=>'DEMO-DEFENSE','series_start'=>1,'series_end'=>99999999,
            'machine_id'=>'FICT-MACHINE-ID','machine_serial'=>'FICT-MACHINE-SERIAL',
            'permit_reference'=>'FICT-PERMIT','permit_date'=>'2026-11-18',
            'accreditation_reference'=>'FICT-ACCREDITATION','accreditation_date'=>'2026-11-18',
            'accreditation_valid_until'=>'2027-11-18','supplier_name'=>'FICT-SUPPLIER',
            'supplier_address'=>'FICT-SUPPLIER-ADDRESS','supplier_tin'=>'FICT-SUPPLIER-TIN',
        ],
        'items'=>[
            ['quantity'=>2,'name'=>'Unli Wings + Rice + Drinks','unit_price'=>44900,'line_total'=>89800,'options'=>['option_label'=>'Regular · Garlic Parmesan']],
            ['quantity'=>1,'name'=>'Cafe Latte <cold>','unit_price'=>14000,'line_total'=>14000,'options'=>[]],
        ],
        'discounts'=>[],
        'tax_totals'=>['subtotal'=>103800,'vat_removed'=>0,'discount_amount'=>0,'vatable_sales'=>92679,'vat_amount'=>11121,'vat_exempt_sales'=>0,'zero_rated_sales'=>0],
    ];
}
function prRender(string $name,array $snapshot):string {
    global $out;
    $html=InvoiceDocument::html($snapshot);
    if($out!=='')file_put_contents($out.'/receipt-'.$name.'.html',$html);
    return $html;
}

$sample=prSnapshot();$before=serialize($sample);$sampleHtml=prRender('sample-private',$sample);
prCheck('Sample copy uses normal sales receipt heading and one compact tax disclosure',function()use($sampleHtml){
    prRequire(str_contains($sampleHtml,'<h1>SALES RECEIPT</h1>'),'Receipt heading missing.');
    prRequire(substr_count($sampleHtml,'Sample receipt · Not valid for tax')===1,'Disclosure must appear once.');
    prRequire(str_contains($sampleHtml,'Tax registration not verified'),'Unverified status missing.');
    foreach(['DEFENSE SAMPLE ONLY','DEMONSTRATION —','border:2px solid #8f2d2d'] as $old)prRequire(!str_contains($sampleHtml,$old),'Old banner remained.');
});
prCheck('Unverified registration identifiers are omitted without rewriting the saved serial',function()use($sampleHtml){
    foreach(['DEMO-TIN-NOT-REGISTERED','FICT-MACHINE-ID','FICT-MACHINE-SERIAL','FICT-PERMIT','FICT-ACCREDITATION','FICT-SUPPLIER','Configured serial range:','VAT Registered'] as $value)prRequire(!str_contains($sampleHtml,$value),'Unverified registration displayed: '.$value);
    prRequire(str_contains($sampleHtml,'Receipt no. DEMO-DEFENSE-00000001'),'Stored receipt number changed.');
});
prCheck('Business identity, precise amounts, time, options and HTML escaping are preserved',function()use($sampleHtml){
    foreach(['Eclissi Cafe and Unlimited Wings','Roofdeck, Abanao Square Mall','PHP 1038.00','PHP 1100.00','PHP 62.00','PHP 926.79','PHP 111.21','18 Nov 2026, 09:30 PM PHT','Regular · Garlic Parmesan','Cafe Latte &lt;cold&gt;','Private buyer &lt;name&gt;'] as $value)prRequire(str_contains($sampleHtml,$value),'Missing preserved field: '.$value);
    prRequire(!str_contains($sampleHtml,'Cafe Latte <cold>'),'Unescaped name.');
});
prCheck('Rendering leaves the snapshot byte-equivalent',function()use($sample,$before){prRequire(serialize($sample)===$before,'Input snapshot was changed.');});

$public=$sample;$public['privacy_reduced']=true;
$public['discounts']=[['name'=>'Senior Citizen','kind'=>'senior','eligible_amount'=>10000,'vat_removed'=>1071,'applied_amount'=>1786,'identity'=>['cardholder_name'=>'PRIVATE-BENEFICIARY-NAME','id_number'=>'PRIVATE-ID-ONLY','tin'=>'PRIVATE-BENEFICIARY-TIN','signature_collected'=>true]]];
$public['total_due']=100943;$public['change']=9057;
$public['tax_totals']=['subtotal'=>103800,'vat_removed'=>1071,'discount_amount'=>1786,'vatable_sales'=>83750,'vat_amount'=>10050,'vat_exempt_sales'=>7143,'zero_rated_sales'=>0];
$publicHtml=prRender('sample-public',$public);
prCheck('Customer copies still redact buyer, staff and beneficiary details',function()use($publicHtml){
    foreach(['Private buyer','PRIVATE-BUYER-TIN','Operator private name','PRIVATE-BENEFICIARY-NAME','PRIVATE-ID-ONLY','PRIVATE-BENEFICIARY-TIN','Signature: ____'] as $value)prRequire(!str_contains($publicHtml,$value),'Private detail leaked: '.$value);
    prRequire(str_contains($publicHtml,'Identity and signature details withheld'),'Privacy explanation missing.');
    prRequire(substr_count($publicHtml,'Sample receipt · Not valid for tax')===1,'Customer notice missing/duplicated.');
});
$full=$public;$full['privacy_reduced']=false;$fullHtml=prRender('sample-discount-private',$full);
prCheck('Private beneficiary records and signature collection remain available',function()use($fullHtml){
    foreach(['PRIVATE-BENEFICIARY-NAME','PRIVATE-ID-ONLY','PRIVATE-BENEFICIARY-TIN','Signature: ____','Operator recorded collection of the signature'] as $value)prRequire(str_contains($fullHtml,$value),'Private evidence missing.');
});

$nonVat=$sample;$nonVat['billing_profile']['vat_registered']=0;$nonVat['tax_totals']['non_vat_sales']=103800;
$nonVatHtml=prRender('sample-non-vat',$nonVat);
prCheck('Non-VAT input-tax restriction and non-VAT calculation remain',function()use($nonVatHtml){
    prRequire(str_contains($nonVatHtml,'THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.'),'Non-VAT restriction missing.');
    prRequire(str_contains($nonVatHtml,'Non-VAT sales'),'Non-VAT amount label missing.');
});

$penalty=$sample;$penalty['penalty_id']=24;$penalty['total_due']=5000;$penalty['tender']=5000;$penalty['change']=0;$penalty['items']=[['quantity'=>2,'name'=>'Leftover wing assessment','unit_price'=>2500,'line_total'=>5000,'options'=>[]]];
$penaltyHtml=prRender('sample-penalty',$penalty);
prCheck('Penalty keeps its separate acknowledgment classification and no food-sales tax rows',function()use($penaltyHtml){
    prRequire(str_contains($penaltyHtml,'<h1>PAYMENT ACKNOWLEDGMENT</h1>'),'Penalty heading changed.');
    prRequire(str_contains($penaltyHtml,'Recorded separately from food sales'),'Classification missing.');
    prRequire(!str_contains($penaltyHtml,'VATable sales'),'Penalty got food-sales tax rows.');
    prRequire(substr_count($penaltyHtml,'Sample receipt · Not valid for tax')===1,'Penalty notice missing.');
});

$verified=$sample;$verified['billing_mode']='verified';$verified['billing_profile']['defense_sample']=false;
$verified['invoice_number']='EC-00000001';$verified['tin']='123-456-789';$verified['billing_profile']['branch_code']='00001';
$verified['billing_profile']['invoice_prefix']='EC';
$verifiedHtml=prRender('verified-fixture',$verified);
prCheck('Verified rendering retains VAT heading, full registered fields and serial range',function()use($verifiedHtml){
    foreach(['<h1>VAT INVOICE</h1>','VAT Registered TIN: 123-456-789-00001','Machine identification number: FICT-MACHINE-ID','Permit / registration reference: FICT-PERMIT','Accreditation reference: FICT-ACCREDITATION','Supplier TIN: FICT-SUPPLIER-TIN','Configured serial range: EC 1 to 99999999','Invoice no. EC-00000001'] as $value)prRequire(str_contains($verifiedHtml,$value),'Verified field lost: '.$value);
    prRequire(!str_contains($verifiedHtml,'Sample receipt ·'),'Registered fixture incorrectly marked as sample.');
});
$verifiedNonVat=$verified;$verifiedNonVat['billing_profile']['vat_registered']=0;
$verifiedNonVatHtml=prRender('verified-non-vat-fixture',$verifiedNonVat);
prCheck('Verified non-VAT heading and input-tax restriction are preserved',function()use($verifiedNonVatHtml){
    prRequire(str_contains($verifiedNonVatHtml,'<h1>NON-VAT INVOICE</h1>'),'Non-VAT heading lost.');
    prRequire(str_contains($verifiedNonVatHtml,'THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.'),'Input tax restriction lost.');
});
$legacy=$verified;$legacy['billing_mode']='live';$legacy['legacy_profile']=true;
$legacyHtml=prRender('legacy-fixture',$legacy);
prCheck('Historical registered copies keep saved fields and their historical-review notice',function()use($legacyHtml){
    prRequire(str_contains($legacyHtml,'Historical invoice copy. Registration status is reproduced'),'Legacy review status missing.');
    prRequire(str_contains($legacyHtml,'123-456-789-00001'),'Legacy TIN lost.');
});
$legacyLabels=$sample;$legacyLabels['business_name']='Eclissi Cafe - Demonstration';$legacyLabels['business_address']='Demonstration environment';$legacyLabels['cashier']='DEMO Business Owner (simulation)';
$legacyLabelsBefore=serialize($legacyLabels);$legacyLabelsHtml=prRender('legacy-seed-labels',$legacyLabels);
prCheck('Only exact legacy seed display names are cleaned and snapshots remain unchanged',function()use($legacyLabels,$legacyLabelsBefore,$legacyLabelsHtml){
    prRequire(str_contains($legacyLabelsHtml,'<div class="business">Eclissi Cafe</div>'),'Legacy display name not cleaned.');
    prRequire(str_contains($legacyLabelsHtml,'Cashier: Business Owner'),'Legacy cashier label not cleaned.');
    prRequire(!str_contains($legacyLabelsHtml,'Demonstration environment'),'Legacy placeholder address remained.');
    prRequire(serialize($legacyLabels)===$legacyLabelsBefore,'Legacy snapshot rewritten.');
    $named=$legacyLabels;$named['business_name']='Demonstration Foods';$named['business_address']='Demonstration Road';$named['cashier']='Demosthenes';
    $html=InvoiceDocument::html($named);
    foreach(['Demonstration Foods','Demonstration Road','Demosthenes'] as $value)prRequire(str_contains($html,$value),'Customer-entered name was normalized.');
    $registered=$legacyLabels;$registered['billing_mode']='verified';$html=InvoiceDocument::html($registered);
    foreach(['Eclissi Cafe - Demonstration','Demonstration environment','DEMO Business Owner (simulation)'] as $value)prRequire(str_contains($html,$value),'Registered snapshot name was normalized.');
});
$unknown=$sample;$unknown['billing_mode']='unrecognized';$unknownHtml=prRender('unrecognized-mode',$unknown);
prCheck('Unrecognized billing modes remain explicitly unverified',function()use($unknownHtml){
    prRequire(str_contains($unknownHtml,'Sample receipt · Not valid for tax'),'Unknown mode lost boundary.');
    prRequire(!str_contains($unknownHtml,'DEMO-TIN-NOT-REGISTERED'),'Unknown mode exposed tax identifier.');
});

$pdfArtifacts=[];
$requirePdf=getenv('ECIPOMS_REQUIRE_RECEIPT_PDF')==='1';
if($requirePdf){
    foreach(['sample-private'=>$sample,'sample-public'=>$public,'sample-non-vat'=>$nonVat,'sample-penalty'=>$penalty,'verified-fixture'=>$verified,'verified-non-vat-fixture'=>$verifiedNonVat,'legacy-fixture'=>$legacy] as $name=>$snapshot){
        prCheck('Actual Dompdf generates '.$name.' from the unchanged receipt snapshot',function()use($name,$snapshot,$out,&$pdfArtifacts){
            prRequire(class_exists(\Dompdf\Dompdf::class),'Install the locked Dompdf dependency before claiming PDF verification.');
            $before=serialize($snapshot);$bytes=InvoiceDocument::pdf($snapshot);
            prRequire(str_starts_with($bytes,'%PDF-')&&strlen($bytes)>1000,'Invalid or empty PDF.');
            prRequire(serialize($snapshot)===$before,'PDF rendering changed the input.');
            if($out!=='')file_put_contents($out.'/receipt-'.$name.'-dompdf.pdf',$bytes);
            $pdfArtifacts[]=['fixture'=>$name,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
        });
    }
}

$failed=count(array_filter($results,static fn($r)=>!$r['pass']));
$report=['suite'=>'Presentation receipt rendering','runtime'=>PHP_VERSION,'passed'=>count($results)-$failed,'failed'=>$failed,'scope'=>'Actual InvoiceDocument::html on synthetic saved snapshots. '.($requirePdf?'Actual InvoiceDocument::pdf with the installed locked Dompdf dependency is required. ':'Dompdf execution is not exercised. ').'No database, physical printer, tax-registration verification or email. Verified/live fixtures exercise display branches and do not claim real registration.','actual_pdf_required'=>$requirePdf,'dompdf_version'=>$requirePdf&&class_exists(\Composer\InstalledVersions::class)?\Composer\InstalledVersions::getPrettyVersion('dompdf/dompdf'):null,'pdf_artifacts'=>$pdfArtifacts,'cases'=>$results];
if($out!=='')file_put_contents($out.'/presentation-receipt-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
exit($failed?1:0);
