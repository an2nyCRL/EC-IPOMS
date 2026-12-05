<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Audit,Clock,Config,Crypto,Database,Input,Problem};
use Eclissi\Security\{Gate,DemoOwner};

/** Local business facts are owner supplied. Saving them does not register a POS with BIR. */
final class BillingSettings {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Gate $gate,private Audit $audit) {}

    public function view(array $actor):array {
        $u=$this->gate->check($actor,['owner','lead'],false,false,true);
        $saved=$this->db->one('SELECT * FROM billing_settings WHERE id=1');
        $profile=(new Billing($this->cfg,$this->db))->profile();
        $series=empty($profile['series_id'])?null:$this->db->record('invoice_sequences',(int)$profile['series_id']);
        return ['version'=>(int)($saved['record_version']??0),'profile'=>$profile,'series'=>$series,'can_edit'=>(int)$u['is_owner']===1,
            'summary_mode'=>Billing::isCustomerSummary($profile),'document_kind'=>$profile['document_kind']??'invoice',
            'can_load_defense_sample'=>(int)$u['is_owner']===1&&!$this->cfg->production()&&($profile['mode']??'demo')==='demo'&&!Billing::isCustomerSummary($profile),
            'registration_verified_by_system'=>false,'electronic_reporting_implemented'=>false];
    }

    /** Idempotent CLI upgrade. No payment, invoice, series counter or buyer row is rewritten. */
    public function initializeCustomerSummary():array {
        Problem::require(PHP_SAPI==='cli','FORBIDDEN','Presentation setup is a local installation operation.',403);
        return $this->db->transaction(function(){
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $old=$this->db->one('SELECT * FROM billing_settings WHERE id=1');
            $current=(new Billing($this->cfg,$this->db))->profile();
            if($this->cfg->get('APP_ENV')!=='development'||($current['mode']??'demo')!=='demo')return ['applied'=>false,'skipped'=>true,'review_needed'=>true,'reason'=>'The existing environment or registered profile is preserved.'];
            if($old&&Billing::hasCafeNonVatConfirmation($current))return ['applied'=>false,'replayed'=>true,'version'=>(int)$old['record_version'],'profile'=>$current];
            $recognizedOld=$old&&($current['version']??'')==='billing-'.(int)$old['record_version']&&(Billing::canRecordCafeNonVatConfirmation($current)||Billing::isRetiredCafeDefenseProfile($current));
            if(($old&&!$recognizedOld)||(!$old&&!Billing::hasCafeNonVatConfirmation($current)))return ['applied'=>false,'skipped'=>true,'review_needed'=>true,'reason'=>'The saved business or tax details differ from the known Eclissi classroom profile. They are preserved for owner review.'];
            $owner=$this->db->one("SELECT id FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND security_ready_at IS NOT NULL ORDER BY id LIMIT 1");
            Problem::require($owner!==null,'OWNER_SETUP','Create the intended presentation owner before configuring customer summaries.',409);
            $version=(int)($old['record_version']??0)+1;
            $profile=Billing::customerSummaryProfile($current,'billing-'.$version,true);
            $values=['payload'=>Crypto::canonical($profile),'record_version'=>$version,'updated_by'=>(int)$owner['id'],'updated_at'=>$this->clock->now()];
            if($old)$this->db->update('billing_settings',1,$values);else $this->db->insert('billing_settings',['id'=>1,...$values]);
            $pending=(int)$this->db->one("SELECT COUNT(*) AS n FROM customer_orders WHERE status='pending'")['n'];
            $this->audit->record(null,'billing.non_vat_confirmation_recorded','billing:1',['version'=>$version,'tax_status'=>'non_vat','calculation'=>'non_vat_selling_price','source'=>'business_owner_via_project_user','reported_on'=>'2026-11-19','reported_timezone'=>'Asia/Manila','government_verified'=>false,'previous_tax_status'=>$current['tax_status']??'retired_defense_sample','existing_numbers_preserved'=>true,'pending_orders_needing_review'=>$pending]);
            return ['applied'=>true,'version'=>$version,'profile'=>$profile,'pending_orders_needing_review'=>$pending,'message'=>'The owner-reported non-VAT status is recorded for future customer summaries. Existing paid records and receipt numbers are retained. Review any unpaid order before collection.'];
        });
    }

    /** The everyday settings form contains only café identity and a closing note. */
    public function saveCustomerSummary(array $actor,array $data):array {
        $this->gate->owner($actor,true);
        Input::exactKeys($data,['version','business_name','trade_name','business_address','footer_note']);
        Problem::require($this->cfg->get('APP_ENV')==='development','BILLING_DEMO_BOUNDARY','Customer-summary settings are available only in the presentation installation.',403);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->owner($actor,true,true);
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $old=$this->db->one('SELECT * FROM billing_settings WHERE id=1');
            $version=Input::integer($data['version']??0,0);
            Problem::require((int)($old['record_version']??0)===$version,'STALE_RECORD','Receipt settings changed. Reload before saving.',409);
            $current=(new Billing($this->cfg,$this->db))->profile();
            Problem::require(($current['mode']??'demo')==='demo','BILLING_DEMO_BOUNDARY','An existing registered invoice profile cannot be replaced with a customer summary.',403);
            $unconfirmed=($current['tax_status']??'')==='unconfirmed'&&($current['tax_calculation']??'')==='unconfirmed_no_vat_assumption'&&(int)($current['vat_registered']??-1)===0&&(int)($current['vat_rate_bps']??-1)===0;
            Problem::require(Billing::isCustomerSummary($current)&&($unconfirmed||Billing::hasCafeNonVatConfirmation($current)),'BILLING_PROFILE_REVIEW','Preserved tax settings need owner review before using the simple summary form.',409);
            // This form edits display details, never tax status or its provenance.
            $profile=[...$current,'version'=>'billing-'.($version+1)];
            $profile['business_name']=Input::text($data['business_name']??$profile['business_name'],150);
            $profile['trade_name']=Input::text($data['trade_name']??$profile['trade_name'],150,false);
            $profile['business_address']=Input::text($data['business_address']??$profile['business_address'],500);
            $profile['footer_note']=Input::text($data['footer_note']??$profile['footer_note']??'',200,false);
            $values=['payload'=>Crypto::canonical($profile),'record_version'=>$version+1,'updated_by'=>(int)$actor['id'],'updated_at'=>$this->clock->now()];
            if($old)$this->db->update('billing_settings',1,$values);else $this->db->insert('billing_settings',['id'=>1,...$values]);
            $this->audit->record((int)$actor['id'],'billing.customer_summary_updated','billing:1',['version'=>$version+1,'tax_status'=>$profile['tax_status'],'tax_status_source'=>$profile['tax_status_source']??'unconfirmed','existing_numbers_preserved'=>true]);
            return ['version'=>$version+1,'profile'=>$profile,'message'=>'Receipt details saved for future transactions. Saved payment summaries are unchanged.'];
        });
    }

    /** Explicit, repeat-safe classroom settings. No government registration or credential is created. */
    public function loadDefense(array $actor,array $data):array {
        $this->gate->check($actor,['owner'],true);
        Problem::require(!$this->cfg->production(),'BILLING_DEMO_BOUNDARY','Defense settings are available only in a non-production installation.',403);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['owner'],true,true);
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $old=$this->db->one('SELECT * FROM billing_settings WHERE id=1');
            $version=Input::integer($data['version']??0,0);
            Problem::require((int)($old['record_version']??0)===$version,'STALE_RECORD','Billing settings changed. Reload before selecting the defense sample.',409);
            $current=(new Billing($this->cfg,$this->db))->profile();
            Problem::require(($current['mode']??'demo')==='demo','BILLING_DEMO_BOUNDARY','A registered profile cannot be replaced by defense sample settings.',403);
            Problem::require(!$old||!Billing::isCustomerSummary($current),'SUMMARY_MODE','Use the customer-summary settings. The earlier fictional tax profile is retired for this installation.',409);
            if(($current['defense_sample_version']??'')==='defense-0.5.1')return ['version'=>$version,'profile'=>$current,'replayed'=>true,'message'=>'The sample profile is already active; its receipt counter was retained.'];
            return $this->save($actor,['version'=>$version,'mode'=>'demo','defense_sample'=>true,
                'business_name'=>'Eclissi Cafe and Unlimited Wings','trade_name'=>'Eclissi Cafe',
                'business_address'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600',
                'tin'=>'DEMO-TIN-NOT-REGISTERED','branch_code'=>'DEMO','vat_registered'=>true,
                'invoice_prefix'=>'EC','series_start'=>1,'series_end'=>99999999,'invoice_padding'=>8,
                'permit_reference'=>'DEMO-NO-BIR-PERMIT','permit_date'=>'2026-11-18',
                'machine_id'=>'DEMO-NO-REGISTERED-MIN','machine_serial'=>'DEMO-ECIPOMS-051',
                'accreditation_reference'=>'DEMO-NO-ACCREDITATION','accreditation_date'=>'2026-11-18','accreditation_valid_until'=>'2027-11-18',
                'supplier_name'=>'DEMO - EC-IPOMS student project','supplier_address'=>'DEMO - classroom software project, Baguio City',
                'supplier_tin'=>'DEMO-NO-SUPPLIER-TIN','registration_reviewed'=>false]);
        });
    }

    public function verificationGuide(array $actor):array {
        $this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        return DiscountVerification::guide();
    }

    public function save(array $actor,array $data):array {
        $owner=$this->gate->check($actor,['owner'],true);
        $saved=$this->db->one('SELECT payload FROM billing_settings WHERE id=1');
        if($saved&&Billing::isCustomerSummary(json_decode($saved['payload'],true,32,JSON_THROW_ON_ERROR)))Problem::require(in_array($data['mode']??'demo',['verified','live'],true),'SUMMARY_MODE','Use the simplified customer-summary settings for this presentation installation.',409);
        $version=Input::integer($data['version']??0,0);
        $mode=Input::choice($data['mode']??'demo',['demo','verified','live']);
        if($mode==='live')$mode='verified';
        $p=['mode'=>$mode,'business_name'=>Input::text($data['business_name']??'',150,false),
            'trade_name'=>Input::text($data['trade_name']??'',150,false),'business_address'=>Input::text($data['business_address']??'',500,false),
            'tin'=>Input::text($data['tin']??'',32,false),'branch_code'=>Input::text($data['branch_code']??'',5,false),
            'currency'=>'PHP','vat_registered'=>($data['vat_registered']??false)===true?1:0,'vat_rate_bps'=>1200,
            'invoice_prefix'=>strtoupper(Input::text($data['invoice_prefix']??'DEMO',24)),
            'series_start'=>Input::integer($data['series_start']??1,1,9999999999),
            'series_end'=>Input::integer($data['series_end']??99999999,1,9999999999),
            'invoice_padding'=>Input::integer($data['invoice_padding']??8,1,10),
            'permit_reference'=>Input::text($data['permit_reference']??'',100,false),
            'permit_date'=>Input::text($data['permit_date']??'',10,false),
            'machine_id'=>Input::text($data['machine_id']??'',100,false),
            'machine_serial'=>Input::text($data['machine_serial']??'',100,false),
            'accreditation_reference'=>Input::text($data['accreditation_reference']??'',100,false),
            'accreditation_date'=>Input::text($data['accreditation_date']??'',10,false),
            'accreditation_valid_until'=>Input::text($data['accreditation_valid_until']??'',10,false),
            'supplier_name'=>Input::text($data['supplier_name']??'',150,false),
            'supplier_address'=>Input::text($data['supplier_address']??'',500,false),
            'supplier_tin'=>Input::text($data['supplier_tin']??'',32,false),
            'registration_reviewed'=>($data['registration_reviewed']??false)===true,
            'defense_sample'=>($data['defense_sample']??false)===true,
            'withholding_supported'=>false,'electronic_reporting_implemented'=>false];
        Problem::require(preg_match('/^[A-Z0-9][A-Z0-9-]{0,23}$/D',$p['invoice_prefix'])===1,'INVOICE_SERIES','Use letters, numbers and hyphens for the invoice prefix.');
        Problem::require($p['series_end']>=$p['series_start'],'INVOICE_SERIES','The last serial must not precede the first.');
        if($p['tin']!==''&&!($mode==='demo'&&str_starts_with($p['tin'],'DEMO-')))Problem::require(preg_match('/^\d{3}-?\d{3}-?\d{3}$/D',$p['tin'])===1,'BILLING_TIN','Enter the nine-digit TIN separately from the branch code; DEMO placeholders are valid only in demonstration mode.');
        if($p['branch_code']!==''&&!($mode==='demo'&&$p['branch_code']==='DEMO'))Problem::require(preg_match('/^\d{5}$/D',$p['branch_code'])===1,'BILLING_BRANCH','Use the five-digit registered branch code.');
        foreach(['permit_date','accreditation_date','accreditation_valid_until'] as $field)if($p[$field]!=='')Input::date($p[$field]);
        if($p['defense_sample']){
            Problem::require($mode==='demo'&&!$this->cfg->production(),'BILLING_DEMO_BOUNDARY','Fictional defense settings cannot become a registered or production profile.',403);
            $p['defense_sample_version']='defense-0.5.1';
            $p['sample_notice']='DEFENSE SAMPLE ONLY - VAT status, tax identifiers, registration, dates and series are fictional and unverified. NOT VALID FOR TAX.';
            $p['business_details_source']='User-supplied business name, trade name and address, 18 November 2026; not independently registry-verified.';
            $p['registration_reviewed']=false;
        }
        if($mode==='verified'){
            Problem::require(!DemoOwner::synthetic($owner)&&$this->cfg->get('DEMO_OWNER_SHOWCASE')!=='1'&&$this->cfg->production(),
                'BILLING_DEMO_BOUNDARY','A registered billing profile requires a production installation and a real authenticated owner with demonstration access disabled.',403);
            Problem::require(str_starts_with($this->cfg->get('APP_ORIGIN'),'https://')&&$this->cfg->get('REQUIRE_HTTPS')==='1',
                'BILLING_DEPLOYMENT','Enable the reviewed HTTPS production origin before activating a registered billing profile.',409);
            $missing=Billing::missingRegistration($p);
            Problem::require($missing===[],'BILLING_INCOMPLETE','Complete the registered business and POS details: '.implode(', ',$missing).'.',422);
            Problem::require($p['registration_reviewed'],'BILLING_ACKNOWLEDGEMENT','The owner must confirm the real registration, approved invoice layout and serial range for this installation.');
            Problem::require(!str_starts_with($p['invoice_prefix'],'DEMO'),'INVOICE_SERIES','Use the actual approved series for the registered profile.');
            foreach(['tin','branch_code','permit_reference','machine_id','machine_serial','accreditation_reference','supplier_name','supplier_address','supplier_tin'] as $field)
                Problem::require(!preg_match('/\bDEMO\b|NOT[ -]REGISTERED|NO[ -]BIR[ -]PERMIT/i',$p[$field]),'BILLING_DEMO_BOUNDARY','Replace every defense placeholder with the actual reviewed registration detail before activation.',403);
        }
        return $this->db->transaction(function()use($actor,$p,$version){
            $this->gate->check($actor,['owner'],true,true);
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $old=$this->db->one('SELECT * FROM billing_settings WHERE id=1');
            Problem::require((int)($old['record_version']??0)===$version,'STALE_RECORD','Billing settings changed. Reload before saving.',409);
            $series=$this->db->lock('SELECT * FROM invoice_sequences WHERE prefix=?',[$p['invoice_prefix']]);
            if($series){
                Problem::require($series['mode']===$p['mode']&&(int)$series['first_number']===$p['series_start']&&(int)$series['last_number']===$p['series_end']&&(int)$series['padding']===$p['invoice_padding'],
                    'INVOICE_SERIES_IMMUTABLE','An existing series cannot be reset or redefined. Select a new approved prefix/range.',409);
                $seriesId=(int)$series['id'];
            }else{
                foreach($this->db->rows('SELECT p.billing_profile FROM payments p LEFT JOIN sales_invoices i ON i.payment_id=p.id WHERE i.id IS NULL') as $payment){
                    $prior=json_decode($payment['billing_profile'],true,32,JSON_THROW_ON_ERROR);
                    Problem::require(($prior['invoice_prefix']??'')!==$p['invoice_prefix']||!empty($prior['reserved_invoice_number']),
                        'INVOICE_PENDING','Issue the preserved paid transactions in this prefix before configuring a new serial range.',409);
                }
                $used=$this->db->rows('SELECT invoice_number FROM sales_invoices WHERE invoice_number LIKE ?',[$p['invoice_prefix'].'-%']);
                $highest=0;
                foreach($used as $invoice){$suffix=substr($invoice['invoice_number'],strlen($p['invoice_prefix'])+1);if(ctype_digit($suffix))$highest=max($highest,(int)$suffix);}
                Problem::require($p['series_start']>$highest,'INVOICE_SERIES_USED','The first serial must be above every existing invoice in this prefix.',409);
                $seriesId=$this->db->insert('invoice_sequences',['prefix'=>$p['invoice_prefix'],'mode'=>$p['mode'],'first_number'=>$p['series_start'],'next_number'=>$p['series_start'],'last_number'=>$p['series_end'],'padding'=>$p['invoice_padding'],'created_by'=>$actor['id'],'created_at'=>$this->clock->now()]);
            }
            $profile=[...$p,'series_id'=>$seriesId,'version'=>'billing-'.($version+1),'configuration_issues'=>[]];
            $values=['payload'=>Crypto::canonical($profile),'record_version'=>$version+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()];
            if($old)$this->db->update('billing_settings',1,$values);else $this->db->insert('billing_settings',['id'=>1,...$values]);
            $this->audit->record((int)$actor['id'],'billing.settings_updated','billing:1',['version'=>$version+1,'mode'=>$p['mode'],'series_id'=>$seriesId]);
            return ['version'=>$version+1,'profile'=>$profile,'message'=>'Billing settings saved for future transactions. Issued invoices retain their original details.'];
        });
    }
}
