<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Decimal,Problem};

/** Renders only a validated stored snapshot. No external URLs, scripts, tracking, or business writes. */
final class InvoiceDocument {
    private static function h(mixed $value):string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function money(mixed $value):string {return 'PHP '.Decimal::format((int)$value);}
    private static function localDate(string $value):string {
        try{return (new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('d M Y, h:i A').' PHT';}
        catch(\Throwable){return $value;}
    }
    public static function html(array $invoice):string {
        if(Billing::isCustomerSummary($invoice['billing_profile']??[]))return self::summaryHtml($invoice);
        return self::invoiceHtml($invoice);
    }
    /** Customer payment summary: transaction facts only, never fictional tax identity. */
    private static function summaryHtml(array $invoice):string {
        $h=self::h(...);$m=self::money(...);
        $p=$invoice['billing_profile']??[];$t=$invoice['tax_totals']??[];
        $private=!($invoice['privacy_reduced']??false);
        $name=(string)($p['trade_name']??'');
        if($name==='')$name=(string)($invoice['business_name']??'Eclissi Cafe');
        $business=(string)($invoice['business_name']??'');
        $address=(string)($invoice['business_address']??'');
        $penalty=!empty($invoice['penalty_id']);
        $rows='';
        foreach($invoice['items']??[]as $line){
            $option=(string)($line['options']['option_label']??'');
            $description=$h($line['name']).($option!==''?'<br><span class="muted">'.$h($option).'</span>':'');
            $rows.='<tr><td class="qty">'.$h($line['quantity']).'</td><td>'.$description.'</td><td class="money">'.$m($line['unit_price']).'</td><td class="money">'.$m($line['line_total']).'</td></tr>';
        }
        $discountRows='';
        foreach($invoice['discounts']??[]as $d){
            $label=match($d['kind']??''){'senior'=>'Senior Citizen','pwd'=>'PWD',default=>(string)($d['name']??'Discount')};
            $discountRows.='<tr><td>'.$h($label).'</td><td class="money">'.$m($d['eligible_amount']??0).'</td><td class="money">'.$m($d['applied_amount']??0).'</td></tr>';
        }
        $discounts=$discountRows===''?'':'<h2>Applied discounts</h2><table class="discounts"><thead><tr><th>Benefit</th><th class="money">Eligible amount</th><th class="money">Discount</th></tr></thead><tbody>'.$discountRows.'</tbody></table>';
        $buyer=$private?($invoice['buyer']??[]):[];
        $customer=trim((string)($buyer['name']??''));
        $cashier=$private?trim((string)($invoice['cashier']??'')):'';
        $cashier=match($cashier){'DEMO Business Owner (simulation)'=>'Business Owner','Employee1 Demonstration'=>'Employee 1','Employee2 Demonstration'=>'Employee 2',default=>$cashier};
        $method=(string)($invoice['method']??'');
        $methodName=match($method){'cash'=>'Cash','gcash'=>'GCash','card'=>'Card',default=>strtoupper($method)};
        $subtotal=(int)($t['subtotal']??array_sum(array_column($invoice['items']??[],'line_total')));
        $discount=(int)($t['discount_amount']??array_sum(array_column($invoice['discounts']??[],'applied_amount')));
        $summary='<tr><td>'.($penalty?'Assessment amount':'Subtotal').'</td><td>'.$m($subtotal).'</td></tr>';
        if($discount>0)$summary.='<tr><td>Discounts</td><td>-'.$m($discount).'</td></tr>';
        $summary.='<tr class="total"><td>Total paid</td><td>'.$m($invoice['total_due']??0).'</td></tr><tr><td>Payment method</td><td>'.$h($methodName).'</td></tr>';
        if($method==='cash')$summary.='<tr><td>Cash received</td><td>'.$m($invoice['tender']??0).'</td></tr><tr><td>Change</td><td>'.$m($invoice['change']??0).'</td></tr>';
        $footer=trim((string)($p['footer_note']??''));
        return '<!doctype html><html><head><meta charset="utf-8"><style>
            @page{margin:34px 40px}body{font-family:"DejaVu Sans",sans-serif;color:#252522;font-size:11px;line-height:1.4}.header{text-align:center;margin-bottom:20px}.brand{color:#8a3028;font-size:23px;font-weight:bold;margin-bottom:3px}.legal{font-size:10px;color:#62615b}.address{font-size:10px;max-width:470px;margin:5px auto}h1{font-size:17px;letter-spacing:1px;margin:15px 0 5px}h2{font-size:12px;margin:18px 0 5px}.muted{font-size:9px;color:#62615b}.meta{font-size:10px;margin:0 0 14px;line-height:1.6}table{width:100%;border-collapse:collapse;table-layout:fixed}thead{display:table-header-group}th{background:#f4f2ec;text-align:left;border-bottom:1px solid #b9b6ac;padding:7px 6px;font-size:10px}td{border-bottom:1px solid #d8d5cc;padding:8px 6px;vertical-align:top;word-wrap:break-word}tr{page-break-inside:avoid}.qty{width:8%;text-align:center}.money{text-align:right;width:23%}.summary{width:65%;margin:19px 0 0 auto}.summary td:last-child{text-align:right;width:40%}.summary .total td{font-size:15px;font-weight:bold;padding-top:11px;padding-bottom:11px;background:#f4f2ec}.note{font-size:10px;margin-top:15px;color:#62615b}.footer{text-align:center;margin-top:24px;padding-top:12px;border-top:1px solid #d8d5cc;font-size:10px}.document-status{font-size:9px;color:#62615b;margin-top:6px}
            </style></head><body class="customer-summary" data-document-kind="customer_summary"><header class="header"><div class="brand">'.$h($name).'</div>'.($business!==''&&$business!==$name?'<div class="legal">'.$h($business).'</div>':'').'<div class="address">'.$h($address).'</div><h1>PAYMENT SUMMARY</h1></header>'
            .'<div class="meta"><strong>Reference: '.$h($invoice['invoice_number']??'').'</strong><br>Date: '.$h(self::localDate($invoice['transaction_at']??$invoice['issued_at']??'')).($private&&$cashier!==''?'<br>Served by: '.$h($cashier):'').($customer!==''?'<br>Customer: '.$h($customer):'').'</div>'
            .'<table><thead><tr><th class="qty">Qty</th><th>Item</th><th class="money">Price</th><th class="money">Amount</th></tr></thead><tbody>'.$rows.'</tbody></table>'.$discounts
            .'<table class="summary"><tbody>'.$summary.'</tbody></table>'.($penalty?'<p class="note">Leftover assessment payment, recorded separately from food sales.</p>':'')
            .'<footer class="footer">'.($footer!==''?$h($footer).'<br>':'').'<div class="document-status">Customer payment summary · Not a tax invoice</div></footer></body></html>';
    }
    /** Preserve the earlier invoice layout for already frozen tax profiles. */
    private static function invoiceHtml(array $invoice):string {
        $h=self::h(...);$m=self::money(...);
        $profile=$invoice['billing_profile']??[];
        $tax=$invoice['tax_totals']??[];
        $demo=!in_array($invoice['billing_mode']??'demo',['verified','live'],true);
        $legacy=(bool)($invoice['legacy_profile']??false);
        $vat=(int)($profile['vat_registered']??0)===1;
        $private=!($invoice['privacy_reduced']??false);
        $penalty=!empty($invoice['penalty_id']);
        $name=$invoice['business_name']?:'Business name not configured';
        $address=(string)($invoice['business_address']??'');
        $cashier=(string)($invoice['cashier']??'');
        if($demo){
            // Exact legacy seed labels only: never normalize customer-entered names
            // or write these presentation aliases back into a historical snapshot.
            if($name==='Eclissi Cafe - Demonstration')$name='Eclissi Cafe';
            if($address==='Demonstration environment')$address='';
            $cashier=match($cashier){
                'DEMO Business Owner (simulation)'=>'Business Owner',
                'Employee1 Demonstration'=>'Employee 1',
                'Employee2 Demonstration'=>'Employee 2',
                default=>$cashier,
            };
        }
        $title=$penalty?'PAYMENT ACKNOWLEDGMENT':($demo?'SALES RECEIPT':($vat?'VAT INVOICE':'NON-VAT INVOICE'));
        $rows='';
        foreach($invoice['items']??[] as $line){
            $option=(string)($line['options']['option_label']??'');
            $description=$h($line['name']).($option===''?'':'<br><span class="muted">'.$h($option).'</span>');
            $rows.='<tr><td class="qty">'.$h($line['quantity']).'</td><td>'.$description.'</td><td class="money">'.$m($line['unit_price']).'</td><td class="money">'.$m($line['line_total']).'</td></tr>';
        }
        $discountRows='';$signatures='';
        foreach($invoice['discounts']??[] as $discount){
            $discountRows.='<tr><td>'.$h($discount['name']).'</td><td>'.$m($discount['eligible_amount']).'</td><td>'.$m($discount['vat_removed']??0).'</td><td>'.$m($discount['applied_amount']).'</td></tr>';
            if(in_array($discount['kind'],['senior','pwd'],true)){
                $identity=$discount['identity']??[];
                if(is_string($identity))$identity=json_decode($identity,true)?:[];
                $signatures.='<div class="beneficiary"><strong>'.$h(strtoupper($discount['kind'])).' beneficiary</strong><br>';
                if($private){
                    $signatures.='Name: '.$h($identity['cardholder_name']??'Preserved record').'<br>ID: '.$h($identity['id_number']??'').'<br>';
                    if(!empty($identity['tin']))$signatures.='TIN: '.$h($identity['tin']).'<br>';
                    $signatures.='Signature: ____________________________________';
                    if(!empty($identity['signature_collected']))$signatures.='<br><span class="muted">Operator recorded collection of the signature; no signature image is stored.</span>';
                }else $signatures.='Identity and signature details withheld in this public copy.';
                $signatures.='</div>';
            }
        }
        $buyer=$private?($invoice['buyer']??[]):[];
        $buyerBlock=$private?'<div class="buyer"><strong>'.($penalty?'Received from':'Sold to').'</strong><br>Name: '.$h($buyer['name']??'________________________________').'<br>TIN: '.$h($buyer['tin']??'________________________________').'<br>Address: '.$h($buyer['address']??'________________________________').'</div>'
            :'<div class="buyer muted">Buyer details withheld in this privacy-reduced customer copy. Request the full invoice from the café.</div>';
        $discountBlock=$discountRows===''?'':'<h2>Discount breakdown</h2><table class="discounts"><thead><tr><th>Benefit</th><th>Eligible gross</th><th>VAT removed</th><th>Discount</th></tr></thead><tbody>'.$discountRows.'</tbody></table>';
        $taxRows=$vat?'<tr><td>VATable sales</td><td>'.$m($tax['vatable_sales']??0).'</td></tr><tr><td>VAT amount (included)</td><td>'.$m($tax['vat_amount']??0).'</td></tr><tr><td>VAT-exempt sales, net of discount</td><td>'.$m($tax['vat_exempt_sales']??0).'</td></tr><tr><td>Zero-rated sales</td><td>'.$m($tax['zero_rated_sales']??0).'</td></tr>'
            :'<tr><td>Non-VAT sales</td><td>'.$m($tax['non_vat_sales']??$invoice['total_due']).'</td></tr>';
        $registration='';$registrationParts=[];
        $labels=['machine_id'=>'Machine identification number','machine_serial'=>'Machine / software serial','permit_reference'=>'Permit / registration reference','permit_date'=>'Permit date','accreditation_reference'=>'Accreditation reference','accreditation_date'=>'Accreditation date','accreditation_valid_until'=>'Accreditation valid until','supplier_name'=>'Software supplier','supplier_address'=>'Supplier address','supplier_tin'=>'Supplier TIN'];
        // Unverified registration values remain in the saved snapshot. They are
        // not presented as official TIN, permit or supplier credentials on a receipt.
        if(!$demo){
            foreach($labels as $key=>$label)if(!empty($profile[$key]))$registrationParts[]=$h($label).': '.$h($profile[$key]);
            if(!empty($profile['series_id']))$registrationParts[]='Configured serial range: '.$h($profile['invoice_prefix']).' '.$h($profile['series_start']).' to '.$h($profile['series_end']);
        }
        foreach(array_chunk($registrationParts,2) as $pair)$registration.='<tr><td>'.$pair[0].'</td><td>'.($pair[1]??'').'</td></tr>';
        if($registration!=='')$registration='<table class="registration-grid"><tbody>'.$registration.'</tbody></table>';
        $notice=$demo?'<p class="document-status">Sample receipt · Not valid for tax</p>':($legacy?'<div class="buyer muted">Historical invoice copy. Registration status is reproduced from the original record and has not been reverified.</div>':'');
        $taxNotice=!$vat&&!$penalty?'<p class="tax-notice">THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.</p>':'';
        $classification=$penalty?'<p class="muted">Leftover assessment payment. Recorded separately from food sales.</p>':(empty($tax['classification'])?'':'<p class="muted">'.$h($tax['classification']).'</p>');
        $tin=$h($invoice['tin']??'');if(!empty($profile['branch_code']))$tin.='-'.$h($profile['branch_code']);
        $registrationStatus=$demo?'Tax registration not verified':($vat?'VAT Registered':'Non-VAT Registered').' TIN: '.($tin?:'Not configured');
        $summaryRows=$penalty?'<tr><td>Assessment amount</td><td>'.$m($invoice['total_due']).'</td></tr><tr class="total"><td>Amount paid</td><td>'.$m($invoice['total_due']).'</td></tr>'
            :'<tr><td>Gross amount</td><td>'.$m($tax['subtotal']??$invoice['total_due']).'</td></tr><tr><td>Less: VAT exemption</td><td>'.$m($tax['vat_removed']??0).'</td></tr><tr><td>Less: Discounts</td><td>'.$m($tax['discount_amount']??0).'</td></tr><tr><td>Amount of sale</td><td>'.$m($invoice['total_due']).'</td></tr><tr><td>Less: Withholding Tax</td><td>'.$m($invoice['withholding_tax']??0).'</td></tr><tr class="total"><td>Total amount due</td><td>'.$m($invoice['total_due']).'</td></tr>'.$taxRows;
        return '<!doctype html><html><head><meta charset="utf-8"><style>
            @page{margin:28px 34px}body{font-family:"DejaVu Sans",sans-serif;color:#252522;font-size:10px;line-height:1.3}h1{font-size:22px;letter-spacing:1px;margin:7px 0 1px}h2{font-size:12px;margin:10px 0 4px}p{margin:5px 0}.header{text-align:center}.business{color:#8a3028;font-size:17px;font-weight:bold}.muted{color:#62615b;font-size:9px}.document-status{color:#62615b;text-align:center;font-size:10px;font-weight:normal;margin:4px 0 8px}.copy{font-size:11px;font-weight:bold;letter-spacing:1px}.meta{margin:0}.details{margin:9px 0}.details>tbody>tr>td{border:0;padding:0 0 0 12px;width:50%}.details>tbody>tr>td:first-child{padding-left:0}.details .buyer{margin:0}.buyer{border:1px solid #d8d5cc;padding:6px;margin:8px 0;word-wrap:break-word}table{border-collapse:collapse;width:100%;table-layout:fixed}th{text-align:left;background:#f4f2ec;border-bottom:1px solid #b9b6ac;padding:5px 5px}td{padding:4px 5px;border-bottom:1px solid #d8d5cc;vertical-align:top;word-wrap:break-word}thead{display:table-header-group}tr{page-break-inside:avoid}.qty{width:9%;text-align:center}.money{text-align:right;width:22%}.summary{width:70%;margin:10px 0 0 auto}.summary td:last-child{text-align:right;width:32%}.total{font-weight:bold;font-size:13px}.beneficiary{margin:9px 0;padding:6px;border:1px solid #d8d5cc;page-break-inside:avoid}.tax-notice{font-weight:bold;font-size:9px}.registration{border-top:1px solid #d8d5cc;margin-top:8px;padding-top:4px;font-size:8px;word-wrap:break-word;page-break-inside:avoid}.registration-grid td{border:0;padding:2px 5px 2px 0;width:50%;font-size:8px;line-height:1.2}.foot{text-align:center;font-size:8px;margin-top:8px}
            </style></head><body><div class="header"><div class="business">'.$h($name).'</div>'.(!empty($profile['trade_name'])&&$profile['trade_name']!==$name?'<div>'.$h($profile['trade_name']).'</div>':'').'<div>'.$h($address).'</div><div>'.$registrationStatus.'</div><h1>'.$title.'</h1><div class="copy">REPRINT · DIGITAL COPY</div></div>'.$notice
            .'<table class="details"><tbody><tr><td><div class="meta"><strong>'.($penalty?'Document no. ':($demo?'Receipt no. ':'Invoice no. ')).$h($invoice['invoice_number']).'</strong><br>Transaction: '.$h(self::localDate($invoice['transaction_at']??$invoice['issued_at'])).'<br>Issued: '.$h(self::localDate($invoice['issued_at'])).($private?'<br>Cashier: '.$h($cashier):'').'</div></td><td>'.$buyerBlock.'</td></tr></tbody></table>'
            .'<table><thead><tr><th class="qty">Qty</th><th>Description</th><th class="money">Unit price</th><th class="money">Amount</th></tr></thead><tbody>'.$rows.'</tbody></table>'.$discountBlock
            .'<table class="summary"><tbody>'.$summaryRows.'<tr><td>Payment method</td><td>'.$h(strtoupper($invoice['method']??'')).'</td></tr><tr><td>Tendered</td><td>'.$m($invoice['tender']).'</td></tr><tr><td>Change</td><td>'.$m($invoice['change']).'</td></tr></tbody></table>'
            .$classification.$signatures.$taxNotice.'<div class="registration">'.($penalty?'':$registration).'</div><div class="foot">Digital customer copy. Download and keep this document for your records. No printer is required.</div></body></html>';
    }
    public static function pdf(array $invoice):string {
        Problem::require(class_exists(\Dompdf\Dompdf::class),'PDF_UNAVAILABLE','The PDF renderer is not installed. The paid transaction and invoice remain saved; install the locked dependencies and retry the download.',503);
        $options=new \Dompdf\Options();
        $options->setIsRemoteEnabled(false);$options->setIsPhpEnabled(false);$options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot(dirname(__DIR__,2).'/vendor/dompdf');
        $pdf=new \Dompdf\Dompdf($options);$pdf->loadHtml(self::html($invoice),'UTF-8');$pdf->setPaper('A4');$pdf->render();
        return $pdf->output();
    }
}
