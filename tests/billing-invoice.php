<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\{Config,Crypto,Decimal,Problem};
use Eclissi\Modules\{Billing,BillingSettings,InvoiceDocument,MenuOptions};
use EclissiTests\Fixture;

$results=[];
function biTest(string $name,callable $test):void {
    global $results;
    try{$test();$results[]=['name'=>$name,'status'=>'PASS'];echo "PASS $name\n";}
    catch(Throwable $e){$results[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()} at ".basename($e->getFile()).':'.$e->getLine()."\n";}
}
function biEq(mixed $actual,mixed $expected,string $message=''):void {if($actual!==$expected)throw new RuntimeException($message.' expected '.json_encode($expected).' got '.json_encode($actual));}
function biCheck(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function biDeny(callable $test,?string $type=null):void {try{$test();}catch(Problem $e){if($type!==null)biEq($e->type,$type);return;}throw new RuntimeException('Expected rejection.');}
function biSettings(Fixture $f,array $overrides=[]):array {
    $version=$f->app->billingSettings->view($f->actor('owner1'))['version'];
    return $f->app->billingSettings->save($f->actor('owner1'),['version'=>$version,'mode'=>'demo','business_name'=>'Synthetic cafe invoice tests','business_address'=>'Synthetic test environment only','vat_registered'=>false,'invoice_prefix'=>'BILL-TEST','series_start'=>1,'series_end'=>999999,'invoice_padding'=>6,...$overrides]);
}
function biSetup(bool $vat=false):array {
    $f=new Fixture();biSettings($f,['vat_registered'=>$vat]);$a=$f->app;
    $day=$a->reports->open($f->actor('lead'),['opening_float'=>'100.00']);
    $menu=$a->db->insert('menu_items',['name'=>'Synthetic food <safe>','category'=>'Test','price'=>112000,'is_unli'=>0,'stock_tracked'=>0]);
    $senior=$a->db->insert('discounts',['name'=>'Synthetic senior benefit','kind'=>'senior','value'=>2000,'requires_validation'=>1]);
    $pwd=$a->db->insert('discounts',['name'=>'Synthetic PWD benefit','kind'=>'pwd','value'=>2000,'requires_validation'=>1]);
    return [$f,$menu,$senior,$pwd,(int)$day['id']];
}
function biOrder(Fixture $f,int $menu,int $quantity=1,array $options=[]):array {
    return $f->app->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>$quantity,'options'=>$options]],'submission_key'=>Crypto::token()]);
}
function biPay(Fixture $f,int $order,array $extra=[]):array {
    $o=$f->app->db->record('customer_orders',$order);
    return $f->app->pos->pay($f->actor('lead'),['id'=>$order,'version'=>(int)$o['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$o['total_amount']),'submission_key'=>Crypto::token(),...$extra]);
}
function biDiscount(Fixture $f,int $order,int $discount,string $type='senior',string $quantity='1.0000',array $proof=[],?int $line=null):array {
    $o=$f->app->db->record('customer_orders',$order);
    $line??=(int)$f->app->db->one('SELECT id FROM order_items WHERE order_id=? ORDER BY id',[$order])['id'];
    return $f->app->pos->discount($f->actor('lead'),['order_id'=>$order,'version'=>(int)$o['record_version'],'discount_id'=>$discount,
        'allocations'=>[['order_item_id'=>$line,'quantity'=>$quantity]],'proof'=>['cardholder_name'=>'Synthetic Beneficiary','id_number'=>'TEST-ID-ONLY-01','beneficiary_type'=>$type,'issuing_office'=>'Synthetic fixture office','physically_verified'=>true,'signature_collected'=>true,...$proof]]);
}
function biStudent(Fixture $f,int $studentPrice=39900,int $regularPrice=44900):array {
    $db=$f->app->db;$cat=$db->insert('menu_categories',['code'=>'test-unli','name'=>'Synthetic Unli']);
    $regular=$db->insert('menu_items',['name'=>'Synthetic Regular Unli','category'=>'Test','price'=>$regularPrice,'is_unli'=>1]);
    $student=$db->insert('menu_items',['name'=>'Synthetic Student Unli','category'=>'Test','price'=>$studentPrice,'is_unli'=>1]);
    foreach([$regular,$student] as $id)$db->insert('menu_item_profiles',['menu_item_id'=>$id,'category_id'=>$cat,'student_rate'=>$id===$student?1:0,'regular_menu_item_id'=>$id===$student?$regular:null,'includes_rice'=>1,'includes_drinks'=>1,'recipe_status'=>'pending']);
    $db->insert('dining_tables',['table_number'=>1]);
    return [$student,$regular];
}
function biCounts(Fixture $f):array {
    $out=[];foreach(['payments','financial_entries','sales_invoices','invoice_snapshots','inventory_transactions'] as $t)$out[$t]=(int)$f->app->db->one('SELECT COUNT(*) AS n FROM '.$t)['n'];return $out;
}

biTest('Unconfigured and incomplete legacy registered flags remain explicit demonstration profiles',function(){
    $b=new Billing(new Config(['BILLING_MODE'=>'verified','BUSINESS_NAME'=>'Synthetic']));$p=$b->profile();
    biEq($p['mode'],'demo');biEq($p['tin'],'');biCheck(count($p['configuration_issues'])>0,'Missing registration was hidden.');
});
biTest('Only a fresh canonical owner can update settings; stale writes do not replace them',function(){
    $f=new Fixture();$a=$f->app;
    biDeny(fn()=>$a->billingSettings->save([...$f->actor('lead'),'is_owner'=>1,'role'=>'owner'],['version'=>0]),'FORBIDDEN');
    biDeny(fn()=>$a->billingSettings->save([...$f->actor('owner1'),'factor_at'=>$f->clock->after(-301)],['version'=>0]),'REAUTH_REQUIRED');
    $saved=biSettings($f);biEq($saved['version'],1);biEq($a->billingSettings->view($f->actor('lead'))['can_edit'],false);
    biDeny(fn()=>$a->billingSettings->save($f->actor('owner1'),['version'=>0]),'STALE_RECORD');
    biEq($a->billing->profile()['business_name'],'Synthetic cafe invoice tests');
});
biTest('Development and synthetic-owner environments cannot activate a registered billing profile',function(){
    $f=new Fixture();biDeny(fn()=>biSettings($f,['mode'=>'verified']),'BILLING_DEMO_BOUNDARY');
    $id=$f->users['owner1'];$f->app->db->update('staff',$id,['username'=>'demoowner','email_key'=>'demoowner@example.test']);
    $cfg=new Config([...$f->app->config->all(),'APP_ENV'=>'production','APP_ORIGIN'=>'https://cafe.example.test','REQUIRE_HTTPS'=>'1']);
    $settings=new BillingSettings($f->app->db,$cfg,$f->clock,$f->app->gate,$f->app->audit);
    biDeny(fn()=>$settings->save($f->actor('owner1'),['version'=>0,'mode'=>'verified']),'BILLING_DEMO_BOUNDARY');
});
biTest('VAT statutory example removes applicable VAT before the twenty-percent benefit',function(){
    [$f,$menu,$senior]=biSetup(true);$o=biOrder($f,$menu);$r=biDiscount($f,$o['id'],$senior);
    biEq($r['totals']['total_amount'],80000);biEq($r['totals']['vat_removed'],12000);biEq($r['totals']['statutory_discount'],20000);biEq($r['totals']['vat_exempt_sales'],80000);biEq($r['totals']['vat_amount'],0);
});
biTest('Non-VAT statutory sales have no fictitious VAT exemption or output VAT',function(){
    [$f,$menu,,$pwd]=biSetup();$o=biOrder($f,$menu);$t=biDiscount($f,$o['id'],$pwd,'pwd')['totals'];
    biEq($t['total_amount'],89600);biEq($t['vat_removed'],0);biEq($t['vat_exempt_sales'],0);biEq($t['non_vat_sales'],89600);biEq($t['vat_amount'],0);
});
biTest('Mixed sale discounts only the selected person portion and preserves regular VAT',function(){
    [$f,$menu,$senior]=biSetup(true);$o=biOrder($f,$menu,2);$t=biDiscount($f,$o['id'],$senior)['totals'];
    biEq($t['total_amount'],192000);biEq($t['vat_amount'],12000);biEq($t['vatable_sales'],100000);biEq($t['vat_exempt_sales'],80000);
});
biTest('Manual identity evidence is required even if a statutory catalog flag was corrupted',function(){
    [$f,$menu,$senior]=biSetup();$f->app->db->update('discounts',$senior,['requires_validation'=>0]);$o=biOrder($f,$menu);
    biDeny(fn()=>biDiscount($f,$o['id'],$senior,'senior','1.0000',['physically_verified'=>false]),'DISCOUNT');
    biEq((int)$f->app->db->one('SELECT COUNT(*) AS n FROM order_discounts')['n'],0);
});
biTest('Digital and unified IDs retain manual verification with optional operator-reported registry evidence',function(){
    foreach([['senior','digital_senior_id','ncsc','operator_matched'],['pwd','unified_pwd_id','doh_prpwd','no_match'],['pwd','pwd_id','issuing_office','unavailable']] as [$type,$document,$source,$result]){
        [$f,$menu,$senior,$pwd]=biSetup();$o=biOrder($f,$menu);
        biDiscount($f,$o['id'],$type==='senior'?$senior:$pwd,$type,'1.0000',['document_type'=>$document,'registry_check'=>$result,'registry_source'=>$source]);
        $row=$f->app->db->one('SELECT proof_ciphertext FROM order_discounts WHERE order_id=?',[$o['id']]);
        $proof=json_decode($f->app->crypto->decrypt($row['proof_ciphertext'],'discount:'.$o['id']),true);
        biEq($proof['document_type'],$document);biEq($proof['registry_check']['result'],$result);biEq($proof['registry_check']['system_validated'],false);
        biEq($proof['verified_by'],$f->users['lead']);
    }
    [$f,$menu,$senior]=biSetup();$o=biOrder($f,$menu);
    biDeny(fn()=>biDiscount($f,$o['id'],$senior,'senior','1.0000',['document_type'=>'digital_senior_id','registry_check'=>'operator_matched']),'DISCOUNT');
    biDeny(fn()=>biDiscount($f,$o['id'],$senior,'senior','1.0000',['document_type'=>'digital_senior_id','physically_verified'=>false]),'DISCOUNT');
});
biTest('Document punctuation cannot evade duplicate-beneficiary checks and overlapping quantities roll back',function(){
    [$f,$menu,$senior,$pwd]=biSetup();$o=biOrder($f,$menu,3);biDiscount($f,$o['id'],$senior);
    biDeny(fn()=>biDiscount($f,$o['id'],$pwd,'pwd','1.0000',['id_number'=>'test id only 01']),'DISCOUNT');
    biDeny(fn()=>biDiscount($f,$o['id'],$pwd,'pwd','3.0000',['id_number'=>'OTHER-TEST-ID']),'DISCOUNT');
    biEq((int)$f->app->db->one('SELECT COUNT(*) AS n FROM order_discounts')['n'],1);
});
biTest('Student eligibility is required and one beneficiary cannot claim multiple Unli covers',function(){
    [$f,,$senior]=biSetup();[$student,$regular]=biStudent($f);
    $regularOrder=biOrder($f,$regular);biDeny(fn()=>biDiscount($f,$regularOrder['id'],$senior,'senior','0.5000'),'DISCOUNT_PORTION');
    biDeny(fn()=>biOrder($f,$student),'STUDENT_VERIFICATION');
    $o=biOrder($f,$student,2,['student_verified'=>true]);
    biDeny(fn()=>biDiscount($f,$o['id'],$senior,'senior','2.0000'),'DISCOUNT_BENEFICIARY');
    biEq((int)$f->app->db->record('customer_orders',$o['id'])['total_amount'],79800);
});
biTest('Partial student statutory pricing uses regular rate and preserves other student participants',function(){
    [$f,,$senior]=biSetup();[$student,$regular]=biStudent($f);$o=biOrder($f,$student,2,['student_verified'=>true]);
    $r=biDiscount($f,$o['id'],$senior);biEq($r['totals']['total_amount'],75820);biEq($r['totals']['discount_amount'],8980);
    $lines=$f->app->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY id',[$o['id']]);biEq(count($lines),2);
    biEq((int)$lines[0]['quantity'],1);biEq((int)$lines[0]['unit_price'],39900);biEq((int)$lines[1]['menu_item_id'],$regular);biEq((int)$lines[1]['unit_price'],44900);
    biEq(MenuOptions::snapshot($f->app->db,(int)$lines[1]['id'])['student_rate'],0);
    biPay($f,$o['id'],['table_id'=>1]);biEq((int)$f->app->db->one('SELECT SUM(participants) AS n FROM session_entitlements')['n'],2);
});
biTest('VAT student alternative uses frozen regular reference and never twenty-percent off promo price',function(){
    [$f,,$senior]=biSetup(true);[$student,$regular]=biStudent($f);$o=biOrder($f,$student,2,['student_verified'=>true]);
    $f->app->db->update('menu_items',$regular,['price'=>99900]);
    $r=biDiscount($f,$o['id'],$senior);biEq($r['totals']['total_amount'],71971);biEq($r['totals']['statutory_discount'],8018);biEq($r['totals']['vat_removed'],4811);
});
biTest('Student fractional covers and a worse statutory alternative cannot mutate the promotion',function(){
    [$f,,$senior]=biSetup();[$student]=biStudent($f,10000,44900);$o=biOrder($f,$student,1,['student_verified'=>true]);
    $before=$f->app->db->record('customer_orders',$o['id']);
    biDeny(fn()=>biDiscount($f,$o['id'],$senior,'senior','0.5000'),'DISCOUNT_PORTION');
    biDeny(fn()=>biDiscount($f,$o['id'],$senior),'PROMO_BETTER');biEq($f->app->db->record('customer_orders',$o['id']),$before);
});
biTest('Paid buyer details are encrypted, required for business purchases and frozen before invoice',function(){
    [$f,$menu]=biSetup();$o=biOrder($f,$menu);$a=$f->app;
    biDeny(fn()=>$a->pos->setBuyer($f->actor('lead'),['order_id'=>$o['id'],'version'=>1,'buyer'=>['business_purchase'=>true]]),'INPUT');
    $r=$a->pos->setBuyer($f->actor('lead'),['order_id'=>$o['id'],'version'=>1,'buyer'=>['name'=>'Synthetic Private Buyer','address'=>'Private test address','business_purchase'=>false]]);
    biEq($r['version'],2);$raw=$a->db->one('SELECT buyer_ciphertext FROM invoice_buyers WHERE order_id=?',[$o['id']]);biCheck(!str_contains($raw['buyer_ciphertext'],'Synthetic Private Buyer'),'Buyer leaked in storage.');
    $p=biPay($f,$o['id']);biDeny(fn()=>$a->pos->setBuyer($f->actor('lead'),['order_id'=>$o['id'],'version'=>3,'buyer'=>['name'=>'Replacement']]),'INVOICE_LOCKED');
    $i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);biEq($a->pos->copy($f->actor('lead'),$i['invoice_id'])['buyer']['name'],'Synthetic Private Buyer');
});
biTest('Declared buyer withholding is rejected instead of silently reducing sale revenue',function(){
    [$f,$menu]=biSetup();$o=biOrder($f,$menu);
    biDeny(fn()=>$f->app->pos->setBuyer($f->actor('lead'),['order_id'=>$o['id'],'version'=>1,'buyer'=>['withholding_agent'=>true,'withholding_tax'=>'10.00']]),'WITHHOLDING_UNSUPPORTED');
    biEq((int)$f->app->db->record('customer_orders',$o['id'])['total_amount'],112000);biEq(biCounts($f)['payments'],0);
});
biTest('Invoice failure and later profile changes preserve reserved serial and invoice-only retry',function(){
    [$f,$menu]=biSetup();$a=$f->app;$o=biOrder($f,$menu);$p=biPay($f,$o['id']);
    $profile=json_decode($a->db->record('payments',$p['payment_id'])['billing_profile'],true);biEq($profile['reserved_invoice_number'],'BILL-TEST-000001');
    $a->db->run("CREATE TRIGGER bi_fail BEFORE INSERT ON invoice_snapshots BEGIN SELECT RAISE(ABORT,'synthetic invoice failure'); END");
    try{$a->pos->invoice($f->actor('lead'),$p['payment_id']);throw new RuntimeException('Missing failure.');}catch(Throwable $e){if($e->getMessage()==='Missing failure.')throw $e;}finally{$a->db->run('DROP TRIGGER bi_fail');}
    biEq(biCounts($f),['payments'=>1,'financial_entries'=>1,'sales_invoices'=>0,'invoice_snapshots'=>0,'inventory_transactions'=>0]);
    biSettings($f,['business_name'=>'Changed synthetic business','invoice_prefix'=>'NEXT-TEST']);
    $i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);$copy=$a->pos->copy($f->actor('lead'),$i['invoice_id']);
    biEq($copy['business_name'],'Synthetic cafe invoice tests');biEq($copy['invoice_number'],'BILL-TEST-000001');
    $before=biCounts($f);biEq($a->pos->invoice($f->actor('lead'),$p['payment_id'])['replayed'],true);biEq(biCounts($f),$before);
});
biTest('Independently approved pre-invoice payment edit transfers tender once and locks after invoice',function(){
    [$f,$menu,,, $day]=biSetup(true);$a=$f->app;$db=$a->db;$op=$f->actor('lead');$owner=$f->actor('owner1');
    $o=biOrder($f,$menu);$p=biPay($f,$o['id'],['amount'=>'1200.00']);$id=$p['payment_id'];
    $original=$db->record('payments',$id);$order=$db->record('customer_orders',$o['id']);$before=biCounts($f);
    biEq((int)$original['settled_amount'],112000);biEq((int)$original['change_amount'],8000);
    $payload=['method'=>'gcash','amount'=>'1120.00','merchant_reference'=>'SYNTHETIC-CORRECTION-01'];
    $approval=$f->approve('owner1','payment.edit',$id,(int)$original['record_version'],$payload,['owner2']);
    $request=['id'=>$id,'version'=>(int)$original['record_version'],'approval_id'=>$approval['id'],...$payload,'merchant_verified'=>true];
    $a->pos->paymentEdit($owner,$request);
    $edited=$db->record('payments',$id);biEq($edited['method'],'gcash');biEq((int)$edited['amount_paid'],112000);biEq((int)$edited['change_amount'],0);biEq((int)$edited['settled_amount'],112000);biEq((int)$edited['record_version'],2);
    biEq($edited['billing_profile'],$original['billing_profile']);biEq($db->record('customer_orders',$o['id']),$order);
    $after=biCounts($f);biEq($after['payments'],$before['payments']);biEq($after['inventory_transactions'],$before['inventory_transactions']);biEq($after['financial_entries'],$before['financial_entries']+2);biEq($after['sales_invoices'],0);
    $entries=$db->rows('SELECT type,method,amount FROM financial_entries WHERE payment_id=? ORDER BY id',[$id]);
    biEq(array_map(fn($r)=>[$r['type'],$r['method'],(int)$r['amount']],$entries),[['sale','cash',112000],['tender_out','cash',-112000],['tender_in','gcash',112000]]);
    $log=$db->one('SELECT * FROM payment_adjustment_logs WHERE payment_id=?',[$id]);biEq((int)$log['approval_id'],(int)$approval['id']);biEq((int)$log['adjusted_by'],$f->users['owner1']);
    biEq(json_decode($log['old_values'],true)['method'],'cash');biEq(json_decode($log['new_values'],true)['method'],'gcash');
    biEq($db->record('approval_requests',$approval['id'])['status'],'consumed');
    biEq((int)$db->one("SELECT COUNT(*) AS n FROM audit_events WHERE action='payment.corrected' AND target=?",['payment:'.$id])['n'],1);
    biDeny(fn()=>$a->pos->paymentEdit($owner,$request),'APPROVAL');biEq(biCounts($f),$after);
    $r=$a->reports->report($op,['type'=>'sales']);biEq($r['summary']['food_collections'],112000);biEq($r['summary']['net_receipts'],112000);biEq($r['summary']['by_method']['cash'],0);biEq($r['summary']['by_method']['gcash'],112000);biEq($a->reports->previewClose($op,$day)['expected_cash'],10000);
    $invoice=$a->pos->invoice($op,$id);$copy=$a->pos->copy($op,$invoice['invoice_id']);biEq($copy['method'],'gcash');biEq($copy['tender'],112000);biEq($copy['change'],0);biEq($copy['total_due'],112000);biEq($copy['invoice_number'],'BILL-TEST-000001');
    $next=['method'=>'cash','amount'=>'1120.00','merchant_reference'=>''];$locked=$f->approve('owner1','payment.edit',$id,2,$next,['owner2']);$frozen=$db->record('invoice_snapshots',$invoice['invoice_id']);$counts=biCounts($f);
    biDeny(fn()=>$a->pos->paymentEdit($f->actor('owner1'),['id'=>$id,'version'=>2,'approval_id'=>$locked['id'],...$next]),'PAYMENT_LOCKED');
    biEq($db->record('payments',$id),$edited);biEq($db->record('invoice_snapshots',$invoice['invoice_id']),$frozen);biEq(biCounts($f),$counts);biEq($db->record('approval_requests',$locked['id'])['status'],'pending');
    biEq((int)$db->one('SELECT COUNT(*) AS n FROM payment_adjustment_logs WHERE payment_id=?',[$id])['n'],1);biCheck($a->audit->verify()['events']>0,'Audit chain failed.');
});
biTest('Serial exhaustion rejects a new payment while replay preserves the original reservation',function(){
    $f=new Fixture();biSettings($f,['series_end'=>1]);$a=$f->app;$a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $menu=$a->db->insert('menu_items',['name'=>'One serial test','category'=>'Test','price'=>1000,'is_unli'=>0]);$o=biOrder($f,$menu);$key=Crypto::token();$p=biPay($f,$o['id'],['submission_key'=>$key]);
    biEq($a->pos->pay($f->actor('lead'),['id'=>$o['id'],'version'=>1,'target'=>'order','method'=>'cash','amount'=>'10.00','submission_key'=>$key])['replayed'],true);
    $next=biOrder($f,$menu);biDeny(fn()=>biPay($f,$next['id']),'INVOICE_SERIES_EXHAUSTED');biEq(biCounts($f)['payments'],1);
    biEq($a->db->record('customer_orders',$next['id'])['status'],'pending');$a->pos->invoice($f->actor('lead'),$p['payment_id']);
});
biTest('Zero ingredient balance cannot block a manually available sale or its invoice reservation',function(){
    [$f,$menu]=biSetup();$a=$f->app;$cat=$a->db->insert('inventory_categories',['name'=>'Empty test stock']);
    $stock=$a->db->insert('inventory_items',['category_id'=>$cat,'name'=>'Empty stock','unit'=>'piece','current_stock'=>0,'created_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    $a->db->update('menu_items',$menu,['stock_tracked'=>1]);$a->db->insert('stock_mappings',['menu_item_id'=>$menu,'inventory_id'=>$stock,'quantity_per_unit'=>10000]);$o=biOrder($f,$menu);
    $before=$a->db->rows('SELECT * FROM stock_mappings');$p=biPay($f,$o['id']);biEq(biCounts($f)['payments'],1);biEq((int)$a->db->one('SELECT next_number FROM invoice_sequences')['next_number'],2);biEq((int)$a->db->record('inventory_items',$stock)['current_stock'],0);biEq($a->db->rows('SELECT * FROM stock_mappings'),$before);biEq((int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_transactions')['n'],0);
});
biTest('Existing serial ranges cannot be reset, renamed in place or reused below issued numbers',function(){
    [$f,$menu]=biSetup();$o=biOrder($f,$menu);$p=biPay($f,$o['id']);$f->app->pos->invoice($f->actor('lead'),$p['payment_id']);
    biDeny(fn()=>biSettings($f,['series_start'=>2]),'INVOICE_SERIES_IMMUTABLE');
    biDeny(fn()=>biSettings($f,['invoice_padding'=>8]),'INVOICE_SERIES_IMMUTABLE');
    biEq((int)$f->app->db->one('SELECT next_number FROM invoice_sequences')['next_number'],2);
});
biTest('Public token copies redact identity and buyer data even with an accidental actor argument',function(){
    [$f,$menu,$senior]=biSetup();$a=$f->app;$o=biOrder($f,$menu);biDiscount($f,$o['id'],$senior);
    $a->pos->setBuyer($f->actor('lead'),['order_id'=>$o['id'],'version'=>2,'buyer'=>['name'=>'Private Buyer Test']]);$p=biPay($f,$o['id']);$i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);
    $private=$a->pos->copy($f->actor('lead'),$i['invoice_id']);biEq($private['discounts'][0]['identity']['id_number'],'TEST-ID-ONLY-01');
    $public=$a->pos->copy($f->actor('lead'),0,$i['qr_secret']);$json=json_encode($public);
    foreach(['TEST-ID-ONLY-01','Private Buyer Test','Synthetic Beneficiary','proof_ciphertext','buyer_ciphertext'] as $secret)biCheck(!str_contains($json,$secret),'Public copy leaked '.$secret);
    biEq($public['privacy_reduced'],true);biDeny(fn()=>$a->pos->copy(null,$i['invoice_id']),'LOGIN_REQUIRED');
});
biTest('Real Dompdf generates escaped full and redacted PDFs without creating another financial event',function(){
    [$f,$menu,$senior]=biSetup(true);$a=$f->app;$o=biOrder($f,$menu);biDiscount($f,$o['id'],$senior);$p=biPay($f,$o['id']);$i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);
    $before=biCounts($f);$full=$a->pos->pdf($f->actor('lead'),$i['invoice_id']);$public=$a->pos->pdf(null,0,$i['qr_secret']);
    foreach([$full,$public] as $pdf){biCheck(str_starts_with($pdf['bytes'],'%PDF-'),'Not a PDF.');biCheck(strlen($pdf['bytes'])>1000,'PDF unexpectedly empty.');biEq($pdf['content_type'],'application/pdf');}
    biEq(biCounts($f),$before);$html=InvoiceDocument::html($a->pos->copy($f->actor('lead'),$i['invoice_id']));
    biCheck(str_contains($html,'&lt;safe&gt;'),'Unescaped item.');biCheck(str_contains($html,'Less: Withholding Tax'),'CWT display missing.');biCheck(str_contains($html,'Signature:'),'Beneficiary signature space missing.');
    $dir=dirname(__DIR__,3).'/revision_work/qa';if(is_dir(dirname($dir))){if(!is_dir($dir))mkdir($dir,0700,true);file_put_contents($dir.'/invoice-full-demo.pdf',$full['bytes']);file_put_contents($dir.'/invoice-public-demo.pdf',$public['bytes']);}
});
biTest('Penalty PDF is a payment acknowledgment and does not add food sales or tax rows',function(){
    [$f]=biSetup(true);$a=$f->app;[, $regular]=biStudent($f);$a->catalog->table($f->actor('owner1'),['id'=>1,'version'=>1,'table_number'=>42]);$op=$f->actor('lead');$o=biOrder($f,$regular);$food=biPay($f,$o['id'],['table_id'=>1]);$a->pos->invoice($op,$food['payment_id']);
    $sid=(int)$a->db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$o['id']])['id'];$f->registerDiners($sid);
    $cat=$a->inventory->category($f->actor('owner1'),['name'=>'Synthetic penalty test stock']);$stock=$a->inventory->create($f->actor('owner1'),['category_id'=>$cat['id'],'name'=>'Synthetic wing pieces','unit'=>'piece','reorder_level'=>'1.0000']);
    $a->inventory->receive($op,['inventory_id'=>$stock['id'],'quantity'=>'20.0000','reference'=>'SYNTHETIC-PENALTY-RECEIPT','submission_key'=>Crypto::token()]);
    $flavor=$a->catalog->flavor($f->actor('owner1'),['name'=>'Synthetic penalty flavor','spice_level'=>0]);$a->db->insert('stock_mappings',['flavor_id'=>$flavor['id'],'inventory_id'=>$stock['id'],'quantity_per_unit'=>10000]);
    $b=$a->db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$a->sessions->setInitialFlavors($op,['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>6]]]);
    foreach(['in_progress','ready','served'] as $status){$b=$a->db->record('initial_batches',$b['id']);$a->sessions->updateInitial($op,['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status,'handoff_confirmed'=>true]);}
    $assessment=$a->penalties->assess($op,['session_id'=>$sid,'pieces'=>2,'violation_details'=>'Synthetic two observed pieces','confirmed'=>true,'submission_key'=>Crypto::token()]);
    $pay=$a->pos->pay($op,['target'=>'penalty','id'=>$assessment['id'],'version'=>1,'method'=>'cash','amount'=>'50.00','submission_key'=>Crypto::token()]);$i=$a->pos->invoice($op,$pay['payment_id']);$copy=$a->pos->copy($op,$i['invoice_id']);$html=InvoiceDocument::html($copy);
    biCheck(str_contains($html,'PAYMENT ACKNOWLEDGMENT'),'Penalty title is misleading.');biCheck(!str_contains($html,'VATable sales'),'Penalty rendered as VAT food sale.');biCheck(!str_contains($html,'Less: Withholding Tax'),'Penalty rendered with food-tax fields.');
    $before=biCounts($f);$pdf=$a->pos->pdf($op,$i['invoice_id']);biCheck(str_starts_with($pdf['bytes'],'%PDF-'),'Missing penalty PDF.');biEq(biCounts($f),$before);
    $report=$a->reports->report($op,['type'=>'sales']);biEq($report['summary']['food_collections'],44900);biEq($report['summary']['penalty_collections'],5000);
    $sessions=$a->reports->report($op,['type'=>'session']);biEq((int)$sessions['rows'][0]['table_number'],42);biEq($sessions['columns'][1]['key'],'table_number');
    biCheck(str_contains($a->reports->report($op,['type'=>'flavor_demand'])['scope'],'fries side portions'),'Flavor scope omits side portions.');
    $dir=dirname(__DIR__,3).'/revision_work/qa';if(is_dir($dir))file_put_contents($dir.'/penalty-acknowledgment-demo.pdf',$pdf['bytes']);
});
biTest('Legacy schema-one VAT and non-VAT copies use original payment profile without rewriting invoice bytes',function(){
    foreach([true,false] as $vat){
        [$f,$menu,$senior]=biSetup($vat);$a=$f->app;$o=biOrder($f,$menu);biDiscount($f,$o['id'],$senior);$p=biPay($f,$o['id']);$i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);
        $row=$a->db->record('invoice_snapshots',$i['invoice_id']);$legacy=json_decode($row['payload'],true);$legacy['schema_version']=1;$legacy['billing_mode']='live';
        unset($legacy['billing_profile'],$legacy['transaction_at'],$legacy['buyer_ciphertext'],$legacy['withholding_tax']);
        foreach($legacy['discounts'] as &$d)unset($d['vat_removed'],$d['discount_base'],$d['allocations']);unset($d);
        $json=Crypto::canonical($legacy);$a->db->update('invoice_snapshots',$i['invoice_id'],['payload'=>$json,'payload_hash'=>hash('sha256',$json)]);
        $before=$a->db->record('invoice_snapshots',$i['invoice_id']);$counts=biCounts($f);
        biSettings($f,['vat_registered'=>!$vat,'business_name'=>'Different current business']);
        $copy=$a->pos->copy($f->actor('lead'),$i['invoice_id']);biEq((int)$copy['billing_profile']['vat_registered'],$vat?1:0);biEq($copy['legacy_profile'],true);biEq($copy['billing_mode'],'live');
        biEq($copy['registration_status'],'legacy_record_not_reverified');biEq($copy['discounts'][0]['vat_removed'],$vat?12000:0);
        $html=InvoiceDocument::html($copy);biCheck(str_contains($html,'Historical invoice copy'),'Legacy registration boundary missing.');
        biCheck(str_contains($html,$vat?'VAT INVOICE':'NON-VAT INVOICE'),'Tax classification changed.');
        biEq(str_contains($html,'THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.'),!$vat);
        biCheck(str_starts_with($a->pos->pdf($f->actor('lead'),$i['invoice_id'])['bytes'],'%PDF-'),'Missing legacy PDF.');
        $public=$a->pos->copy(null,0,$i['qr_secret']);biEq((int)$public['billing_profile']['vat_registered'],$vat?1:0);biCheck(!str_contains(json_encode($public),'TEST-ID-ONLY-01'),'Legacy public ID leak.');
        biEq($a->db->record('invoice_snapshots',$i['invoice_id']),$before);biEq(biCounts($f),$counts);
    }
});
biTest('Corrupted snapshot and expired public token are rejected before PDF rendering',function(){
    [$f,$menu]=biSetup();$a=$f->app;$o=biOrder($f,$menu);$p=biPay($f,$o['id']);$i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);
    $s=$a->db->record('invoice_snapshots',$i['invoice_id']);$a->db->update('invoice_snapshots',$i['invoice_id'],['payload'=>'{}']);
    biDeny(fn()=>$a->pos->pdf($f->actor('lead'),$i['invoice_id']),'INVOICE_INTEGRITY');$a->db->update('invoice_snapshots',$i['invoice_id'],['payload'=>$s['payload']]);
    $f->clock->advance(86401);biDeny(fn()=>$a->pos->pdf(null,0,$i['qr_secret']),'RECEIPT_UNAVAILABLE');
});
biTest('Sales report does not multiply multi-line multi-beneficiary orders or invoice replays',function(){
    [$f,$menu,$senior,$pwd]=biSetup(true);$a=$f->app;$menu2=$a->db->insert('menu_items',['name'=>'Second synthetic food','category'=>'Test','price'=>112000,'is_unli'=>0]);
    $o=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>1],['menu_item_id'=>$menu2,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $lines=$a->db->rows('SELECT id FROM order_items WHERE order_id=? ORDER BY id',[$o['id']]);biDiscount($f,$o['id'],$senior,'senior','1.0000',[],(int)$lines[0]['id']);
    biDiscount($f,$o['id'],$pwd,'pwd','1.0000',['id_number'=>'TEST-OTHER-BENEFICIARY'],(int)$lines[1]['id']);$p=biPay($f,$o['id']);$a->pos->invoice($f->actor('lead'),$p['payment_id']);$a->pos->invoice($f->actor('lead'),$p['payment_id']);
    $before=biCounts($f);$r=$a->reports->report($f->actor('lead'),['type'=>'sales']);$again=$a->reports->report($f->actor('lead'),['type'=>'sales']);
    biEq($r['summary']['sale_transaction_count'],1);biEq($r['summary']['food_collections'],160000);biEq($r['summary']['gross_food_amount'],224000);biEq($r['summary']['statutory_discounts'],40000);biEq($r['summary']['vat_removed'],24000);biEq($r['summary']['food_sales_before_statutory_discount_ex_vat'],200000);
    biEq($r['rows'],$again['rows']);biEq($r['summary'],$again['summary']);biEq(biCounts($f),$before);
});
biTest('Legacy sale tax summaries recover stored discounts without changing invoice bytes',function(){
    [$f,$menu,$senior]=biSetup();$a=$f->app;$o=biOrder($f,$menu);biDiscount($f,$o['id'],$senior);$p=biPay($f,$o['id']);$i=$a->pos->invoice($f->actor('lead'),$p['payment_id']);$before=$a->db->record('invoice_snapshots',$i['invoice_id']);
    $row=$a->db->record('customer_orders',$o['id']);$tax=json_decode($row['tax_json'],true);unset($tax['statutory_discount'],$tax['promotion_discount'],$tax['sales_before_statutory_discount_ex_vat'],$tax['non_vat_sales']);$tax['vat_exempt_sales']=$tax['total_amount'];$a->db->update('customer_orders',$o['id'],['tax_json'=>Crypto::canonical($tax)]);
    $r=$a->reports->report($f->actor('lead'),['type'=>'sales']);biEq($r['summary']['statutory_discounts'],22400);biEq($r['summary']['non_vat_sales'],89600);biEq($r['summary']['food_sales_before_statutory_discount_ex_vat'],112000);biEq($a->db->record('invoice_snapshots',$i['invoice_id']),$before);
});
biTest('Tender transfers and refunds reconcile cash without becoming additional food sales',function(){
    [$f,$menu,,, $day]=biSetup();$a=$f->app;$o=biOrder($f,$menu);$p=biPay($f,$o['id']);$a->pos->invoice($f->actor('lead'),$p['payment_id']);
    $a->db->transaction(function()use($a,$day,$p){$a->pos->entry($day,$p['payment_id'],null,'tender_out','cash',-112000,'test:out');$a->pos->entry($day,$p['payment_id'],null,'tender_in','gcash',112000,'test:in');$a->pos->entry($day,$p['payment_id'],null,'refund','gcash',-112000,'test:refund');});
    $r=$a->reports->report($f->actor('lead'),['type'=>'sales']);biEq($r['summary']['food_collections'],112000);biEq($r['summary']['refunds'],-112000);biEq($r['summary']['net_receipts'],0);biEq($r['summary']['by_method']['cash'],0);biEq($r['summary']['by_method']['gcash'],0);
    biEq($a->reports->previewClose($f->actor('lead'),$day)['expected_cash'],10000);
});

$failed=count(array_filter($results,fn($r)=>$r['status']==='FAIL'));
$report=['generated_at'=>gmdate(DATE_ATOM),'php'=>PHP_VERSION,'database'=>'native PDO SQLite with synthetic records','passed'=>count($results)-$failed,'failed'=>$failed,'tests'=>$results,
    'scope'=>'Real billing/settings/Pos/report services and pinned Dompdf PDF generation; manual identity and noncash merchant checks represented by synthetic fixture attestations; owner approval uses the explicit TestFactors provider. No genuine identity documents, real payment-provider settlement, BIR registration, tax return acceptance, EIS/PTI, real owner hardware, production records, SMTP or physical printer were tested. MySQL concurrency is a separate suite.'];
file_put_contents(__DIR__.'/billing-invoice-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo "\n{$report['passed']}/".count($results)." passed.\n";exit($failed?1:0);
