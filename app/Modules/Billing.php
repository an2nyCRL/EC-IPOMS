<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Config,Database,Decimal,Problem};
/** Exact-integer billing engine. A reviewed deployment profile is mandatory for live billing. */
final class Billing{
    private const UNCONFIRMED_NOTE='Tax registration is unconfirmed. Presentation calculations use no VAT and apply 20% to the eligible Senior Citizen or PWD portion. Confirm the actual tax treatment before business use.';
    private const UNCONFIRMED_SOURCE='Business name, trade name and address supplied by the project team; tax registration not confirmed.';
    private const REGISTRATION_FIELDS=['tin','branch_code','permit_reference','permit_date','machine_id','machine_serial','accreditation_reference','accreditation_date','accreditation_valid_until','supplier_name','supplier_address','supplier_tin'];
    public function __construct(private Config $cfg,private ?Database $db=null){
    }
    public function profile():array {
        $saved=$this->db?->one('SELECT payload FROM billing_settings WHERE id=1');
        if($saved)return json_decode($saved['payload'],true,32,JSON_THROW_ON_ERROR);
        $p=['version'=>$this->cfg->get('BILLING_PROFILE_VERSION','demo-1'),'mode'=>$this->cfg->get('BILLING_MODE','demo'),
            'business_name'=>$this->cfg->get('BUSINESS_NAME'),'trade_name'=>$this->cfg->get('BUSINESS_TRADE_NAME'),
            'business_address'=>$this->cfg->get('BUSINESS_ADDRESS'),'tin'=>$this->cfg->get('TIN'),'branch_code'=>$this->cfg->get('BRANCH_CODE'),
            'currency'=>'PHP','vat_registered'=>$this->cfg->int('VAT_REGISTERED'),'vat_rate_bps'=>$this->cfg->int('VAT_RATE_BPS',1200),
            'invoice_prefix'=>$this->cfg->get('INVOICE_PREFIX','DEMO'),'series_id'=>null,'series_start'=>1,'series_end'=>99999999,'invoice_padding'=>8,
            'permit_reference'=>$this->cfg->get('BIR_PERMIT_REFERENCE'),'permit_date'=>$this->cfg->get('BIR_PERMIT_DATE'),
            'machine_id'=>$this->cfg->get('BIR_MACHINE_ID'),'machine_serial'=>$this->cfg->get('MACHINE_SERIAL'),
            'accreditation_reference'=>$this->cfg->get('BIR_ACCREDITATION_REFERENCE'),'accreditation_date'=>$this->cfg->get('BIR_ACCREDITATION_DATE'),
            'accreditation_valid_until'=>$this->cfg->get('BIR_ACCREDITATION_VALID_UNTIL'),
            'supplier_name'=>$this->cfg->get('INVOICE_SUPPLIER_NAME'),'supplier_address'=>$this->cfg->get('INVOICE_SUPPLIER_ADDRESS'),'supplier_tin'=>$this->cfg->get('INVOICE_SUPPLIER_TIN'),
            'registration_reviewed'=>false,'withholding_supported'=>false,'electronic_reporting_implemented'=>false,'configuration_issues'=>[]];
        // A legacy flag alone is not evidence that this installation has a registered POS.
        if($p['mode']!=='demo'){
            $p['configuration_issues']=self::missingRegistration($p);
            $p['configuration_issues'][]='owner-reviewed settings and registered serial range';
            $p['mode']='demo';
        }
        // Fresh presentation installs are ready to show a customer payment
        // summary. An existing saved profile is changed only by the explicit
        // upgrade/settings path; historical payment profiles are never read here.
        if($this->cfg->get('APP_ENV')==='development'&&$this->cfg->get('BILLING_MODE','demo')==='demo'&&$p['configuration_issues']===[]&&(int)$p['vat_registered']===0&&self::registrationFieldsEmpty($p)){
            $p=self::customerSummaryProfile($p,'summary-0.6.1');
            if(self::knownCafeIdentity($p))$p=self::customerSummaryProfile($p,'summary-0.6.1',true);
        }
        return $p;
    }
    public static function isCustomerSummary(array $profile):bool {
        return ($profile['document_kind']??'')==='customer_summary'&&($profile['mode']??'demo')==='demo';
    }
    public static function isNonVatCustomerSummary(array $p):bool {
        return self::isCustomerSummary($p)&&($p['tax_status']??'')==='non_vat'&&($p['tax_calculation']??'')==='non_vat_selling_price'&&(int)($p['vat_registered']??-1)===0&&(int)($p['vat_rate_bps']??-1)===0;
    }
    public static function taxRegistration(array $p):string {
        if(self::isCustomerSummary($p))return self::isNonVatCustomerSummary($p)?'NON-VAT':'UNCONFIRMED';
        return (int)($p['vat_registered']??0)===1?'VAT':'NON-VAT';
    }
    private static function knownCafeIdentity(array $p):bool {
        return ($p['business_name']??'')==='Eclissi Cafe and Unlimited Wings'&&($p['trade_name']??'')==='Eclissi Cafe'&&($p['business_address']??'')==='Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600';
    }
    private static function registrationFieldsEmpty(array $p):bool {
        foreach(self::REGISTRATION_FIELDS as $field)if(trim((string)($p[$field]??''))!=='')return false;
        return true;
    }
    /** Only the identified prior classroom profile may receive this reported business fact. */
    public static function canRecordCafeNonVatConfirmation(array $p):bool {
        if(!self::isCustomerSummary($p)||!self::knownCafeIdentity($p)||!self::registrationFieldsEmpty($p))return false;
        if(($p['customer_summary_version']??'')!=='simple-0.6.0'||($p['tax_status']??'')!=='unconfirmed'||($p['tax_calculation']??'')!=='unconfirmed_no_vat_assumption'||($p['tax_assumption_note']??'')!==self::UNCONFIRMED_NOTE||($p['business_details_source']??'')!==self::UNCONFIRMED_SOURCE)return false;
        if((int)($p['vat_registered']??-1)!==0||(int)($p['vat_rate_bps']??-1)!==0||($p['currency']??'')!=='PHP'||($p['configuration_issues']??null)!==[])return false;
        foreach(['registration_reviewed','defense_sample','withholding_supported','electronic_reporting_implemented']as $field)if(($p[$field]??null)!==false)return false;
        foreach(['defense_sample_version','sample_notice','reserved_invoice_number','tax_status_source','tax_status_reported_on','tax_status_reported_timezone','tax_registration_verified_by_system']as $field)if(array_key_exists($field,$p))return false;
        $known=['version','mode','business_name','trade_name','business_address','currency','vat_registered','vat_rate_bps','invoice_prefix','series_id','series_start','series_end','invoice_padding','registration_reviewed','defense_sample','withholding_supported','electronic_reporting_implemented','configuration_issues','document_kind','tax_status','tax_calculation','tax_assumption_note','customer_summary_version','business_details_source','footer_note',...self::REGISTRATION_FIELDS];
        if(array_diff(array_keys($p),$known)!==[])return false;
        return true;
    }
    /** Exact retired project fixture only. A real or altered VAT profile is never inferred to be non-VAT. */
    public static function isRetiredCafeDefenseProfile(array $p):bool {
        $expected=['mode'=>'demo','business_name'=>'Eclissi Cafe and Unlimited Wings','trade_name'=>'Eclissi Cafe','business_address'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600',
            'tin'=>'DEMO-TIN-NOT-REGISTERED','branch_code'=>'DEMO','currency'=>'PHP','vat_registered'=>1,'vat_rate_bps'=>1200,
            'invoice_prefix'=>'EC','series_start'=>1,'series_end'=>99999999,'invoice_padding'=>8,
            'permit_reference'=>'DEMO-NO-BIR-PERMIT','permit_date'=>'2026-11-18','machine_id'=>'DEMO-NO-REGISTERED-MIN','machine_serial'=>'DEMO-ECIPOMS-051',
            'accreditation_reference'=>'DEMO-NO-ACCREDITATION','accreditation_date'=>'2026-11-18','accreditation_valid_until'=>'2027-11-18',
            'supplier_name'=>'DEMO - EC-IPOMS student project','supplier_address'=>'DEMO - classroom software project, Baguio City','supplier_tin'=>'DEMO-NO-SUPPLIER-TIN',
            'registration_reviewed'=>false,'defense_sample'=>true,'withholding_supported'=>false,'electronic_reporting_implemented'=>false,
            'defense_sample_version'=>'defense-0.5.1','sample_notice'=>'DEFENSE SAMPLE ONLY - VAT status, tax identifiers, registration, dates and series are fictional and unverified. NOT VALID FOR TAX.',
            'business_details_source'=>'User-supplied business name, trade name and address, 18 November 2026; not independently registry-verified.','configuration_issues'=>[]];
        foreach($expected as $field=>$value)if(!array_key_exists($field,$p)||$p[$field]!==$value)return false;
        return (int)($p['series_id']??0)>0&&array_diff(array_keys($p),[...array_keys($expected),'version','series_id','footer_note'])===[];
    }
    public static function hasCafeNonVatConfirmation(array $p):bool {
        return self::isNonVatCustomerSummary($p)&&($p['customer_summary_version']??'')==='simple-0.6.1'&&($p['tax_status_source']??'')==='business_owner_via_project_user'&&($p['tax_status_reported_on']??'')==='2026-11-19'&&($p['tax_status_reported_timezone']??'')==='Asia/Manila'&&($p['tax_registration_verified_by_system']??null)===false&&($p['registration_reviewed']??null)===false&&self::registrationFieldsEmpty($p);
    }
    /** Future summary profile; owner confirmation does not register an invoicing system. */
    public static function customerSummaryProfile(array $base,string $version,bool $recordCafeNonVat=false):array {
        $confirmed=$recordCafeNonVat||self::hasCafeNonVatConfirmation($base);
        $p=$base;
        foreach(self::REGISTRATION_FIELDS as $field)$p[$field]='';
        unset($p['defense_sample_version'],$p['sample_notice'],$p['reserved_invoice_number']);
        if(trim((string)($p['business_name']??''))===''||in_array($p['business_name'],['Eclissi Cafe - Demonstration','Eclissi Cafe'],true))$p['business_name']='Eclissi Cafe and Unlimited Wings';
        if(trim((string)($p['trade_name']??''))==='')$p['trade_name']='Eclissi Cafe';
        if(trim((string)($p['business_address']??''))===''||($p['business_address']??'')==='Demonstration environment')$p['business_address']='Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600';
        $p=[...$p,'version'=>$version,'mode'=>'demo','document_kind'=>'customer_summary',
            'tax_status'=>'unconfirmed','tax_calculation'=>'unconfirmed_no_vat_assumption',
            'tax_assumption_note'=>self::UNCONFIRMED_NOTE,
            'customer_summary_version'=>'simple-0.6.0','currency'=>'PHP','vat_registered'=>0,'vat_rate_bps'=>0,
            'registration_reviewed'=>false,'defense_sample'=>false,'withholding_supported'=>false,'electronic_reporting_implemented'=>false,
            'invoice_prefix'=>$p['invoice_prefix']??'EC','configuration_issues'=>[],
            'business_details_source'=>self::UNCONFIRMED_SOURCE,
            'footer_note'=>$p['footer_note']??'Thank you for dining at Eclissi Cafe.'];
        if(!$confirmed)return $p;
        unset($p['tax_assumption_note']);
        return [...$p,'customer_summary_version'=>'simple-0.6.1','tax_status'=>'non_vat','tax_calculation'=>'non_vat_selling_price',
            'tax_status_source'=>'business_owner_via_project_user','tax_status_reported_on'=>'2026-11-19','tax_status_reported_timezone'=>'Asia/Manila','tax_registration_verified_by_system'=>false,
            'tax_status_note'=>'The business owner confirmed non-VAT status, relayed by the project user on 19 November 2026 (Asia/Manila). This is an owner-reported business fact, not government verification or POS/invoice registration.',
            'business_details_source'=>'Business name, trade name and address supplied by the project team; non-VAT status confirmed by the business owner and relayed by the project user on 19 November 2026.'];
    }
    public static function missingRegistration(array $p):array {
        $required=['business_name','business_address','tin','branch_code','permit_reference','permit_date','machine_id','machine_serial','accreditation_reference','accreditation_date','supplier_name','supplier_address','supplier_tin'];
        return array_values(array_filter($required,fn($key)=>trim((string)($p[$key]??''))===''));
    }
    /** Reserve once in the payment transaction; rollback also restores the counter. */
    public function reserveNumber(array $profile):array {
        if(empty($profile['series_id']))return $profile; // Preserved legacy/demo numbering uses invoice ID.
        Problem::require($this->db!==null&&$this->db->inTransaction(),'TRANSACTION','Invoice number reservation requires the payment transaction.',500);
        $series=$this->db->record('invoice_sequences',(int)$profile['series_id'],true);
        Problem::require($series['prefix']===$profile['invoice_prefix']&&$series['mode']===$profile['mode'],'INVOICE_SERIES','The saved invoice series does not match its profile.',409);
        $next=(int)$series['next_number'];
        Problem::require($next<=(int)$series['last_number'],'INVOICE_SERIES_EXHAUSTED','The approved invoice series is exhausted. Configure a new approved range before collecting payment.',409);
        $number=$series['prefix'].'-'.str_pad((string)$next,(int)$series['padding'],'0',STR_PAD_LEFT);
        Problem::require(!$this->db->one('SELECT id FROM sales_invoices WHERE invoice_number=?',[$number]),'INVOICE_SERIES_USED','This invoice serial was already issued. Review the configured series before payment.',409);
        $this->db->update('invoice_sequences',(int)$series['id'],['next_number'=>$next+1]);
        return [...$profile,'reserved_invoice_number'=>$number];
    }
    public function compute(array $lines,array $discounts=[],?array $profile=null):array{
        $profile??=$this->profile();
        $subtotal=array_sum(array_column($lines,'line_total'));
        Problem::require(is_int($subtotal)&&$subtotal>=0&&$subtotal<=1000000000000,'BILLING_RANGE','Order total exceeds the supported money range.');
        $special=0;
        $specialDiscount=0;
        $specialBase=0;
        $promo=0;
        $eligible=0;
        $vatRegistered=(int)$profile['vat_registered']===1;
        $rate=(int)$profile['vat_rate_bps'];
        Problem::require($rate>=0&&$rate<=10000,'BILLING_CONFIG','Invalid configured tax rate.',503);
        $summary=self::isCustomerSummary($profile);
        $nonVatSummary=self::isNonVatCustomerSummary($profile);
        if($summary)Problem::require(!$vatRegistered&&$rate===0&&($nonVatSummary||(($profile['tax_status']??'')==='unconfirmed'&&($profile['tax_calculation']??'')==='unconfirmed_no_vat_assumption')),'BILLING_CONFIG','A customer-summary profile must retain its recorded non-VAT status or its original unconfirmed calculation.',503);
        $unconfirmedSummary=$summary&&!$nonVatSummary;
        foreach($discounts as $d){
            $gross=(int)$d['eligible_amount'];
            Problem::require($gross>=0&&$gross<=$subtotal,'DISCOUNT','Invalid eligible amount.');
            $eligible+=$gross;
            if(in_array($d['kind'],['senior','pwd'],true)){
                $special+=$gross;
                $base=$vatRegistered?Decimal::divide($gross*10000,10000+$rate):$gross;
                $specialBase+=$base;
                $specialDiscount+=Decimal::divide($base*2000,10000);
            }
            else{
                $amount=(int)$d['applied_amount'];
                Problem::require($amount>=0&&$amount<=$gross,'DISCOUNT','The promotion must not exceed its eligible portion.');
                $promo+=$amount;
            }
        }
        Problem::require($eligible<=$subtotal,'DISCOUNT','Eligible portions overlap or exceed the sale.');
        $regular=max(0,$subtotal-$special-$promo);
        $base=$vatRegistered?Decimal::divide($regular*10000,10000+$rate):0;
        $vat=$vatRegistered?$regular-$base:0;
        $exempt=$vatRegistered?$specialBase-$specialDiscount:0;
        $nonVat=$vatRegistered?0:$regular+$specialBase-$specialDiscount;
        $total=$regular+$specialBase-$specialDiscount;
        return ['subtotal'=>$subtotal,'discount_amount'=>$specialDiscount+$promo,'statutory_discount'=>$specialDiscount,'promotion_discount'=>$promo,
            'eligible_discount_amount'=>$eligible,'vat_removed'=>$special-$specialBase,'vatable_sales'=>$base,'vat_amount'=>$vat,
            'vat_exempt_sales'=>$exempt,'vat_exempt_sales_before_discount'=>$vatRegistered?$specialBase:0,'non_vat_sales'=>$unconfirmedSummary?0:$nonVat,
            'sales_before_statutory_discount_ex_vat'=>($vatRegistered?$base:$regular)+$specialBase,
            'zero_rated_sales'=>0,'withholding_tax'=>0,'total_amount'=>$total,'billing_version'=>$profile['version'],
            'tax_registration'=>self::taxRegistration($profile),'prices_include_vat'=>$vatRegistered,
            'document_kind'=>$summary?'customer_summary':'invoice','tax_status'=>$summary?$profile['tax_status']:($profile['tax_status']??'configured'),
            'tax_calculation'=>$summary?$profile['tax_calculation']:'configured','unclassified_sales'=>$unconfirmedSummary?$total:0];
    }
}
