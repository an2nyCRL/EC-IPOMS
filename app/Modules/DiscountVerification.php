<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Input,Problem};

/** Staff evidence, never an assertion that EC-IPOMS authenticated a government credential. */
final class DiscountVerification {
    public static function guide():array {
        return ['version'=>'id-check-0.5.1','system_validated'=>false,'government_api_connected'=>false,
            'summary'=>'Inspect the accepted document and its holder. Use an official verifier when needed, then record what you observed. EC-IPOMS cannot certify that an ID is genuine.',
            'checklist'=>[
                'Match the presented name/photo and eligible person; a non-apparent disability is not a reason to refuse an accepted PWD ID.',
                'Check document type, issuer, readable details and applicable validity. Senior eligibility requires the qualifying Filipino senior and age evidence.',
                'Use the appropriate official source below; a National ID check authenticates that National ID, not PWD status.',
                'A registry miss or outage is inconclusive. Check format and contact the issuing PDAO/OSCA when needed; do not automatically deny the benefit.',
                'An actual mismatch or suspected alteration stays pending for independent owner review. Do not label a customer fraudulent based on a failed search.',
                'Record only the required evidence. Do not upload ID photographs, diagnoses, registry passwords, or unnecessary personal information.'
            ],
            'sources'=>[
                ['id'=>'baguio_pdao','name'=>'Baguio PDAO ID verification','url'=>'https://paradigm.baguio.gov.ph/','benefits'=>['pwd'],'scope'=>'Baguio-issued PWD IDs only. Published local data coverage begins September 2019; this is not a nationwide database.'],
                ['id'=>'doh_prpwd','name'=>'DOH PWD registry','url'=>'https://pwd.doh.gov.ph/home.php','benefits'=>['pwd'],'scope'=>'Use its ID Verification function. A missing record needs issuing-PDAO follow-up; coverage and availability can vary.'],
                ['id'=>'ncsc','name'=>'NCSC digital Senior Citizen ID guidance','url'=>'https://www.ncsc.gov.ph/ncsid','benefits'=>['senior'],'scope'=>'Official instructions for the eGovPH Digital NSCID. This information page is not an ID-number verification database. Inspect the presented credential; an accepted screenshot is not automatically invalid.'],
                ['id'=>'psa_national_id','name'=>'PSA National ID Check','url'=>'https://everify.gov.ph/check','benefits'=>['senior'],'scope'=>'Checks an eligible National ID QR code and returned identity details. Check the holder and age; this does not verify PWD status or every Senior Citizen card.'],
                ['id'=>'issuing_office','name'=>'Issuing PDAO / OSCA / government office','url'=>null,'benefits'=>['pwd','senior'],'scope'=>'Contact the actual issuing office through independently checked official contact details. Record the observation and reference without extra sensitive data.'],
                ['id'=>'other_official','name'=>'Another applicable official government source','url'=>null,'benefits'=>['pwd','senior'],'scope'=>'Use an independently verified official source appropriate to the presented document. EC-IPOMS does not open or trust arbitrary QR-code destinations.']
            ],
            'registry_results'=>['not_checked','operator_matched','no_match','unavailable','mismatch'],
            'concerns'=>['none','details_mismatch','unreadable','suspected_alteration','other'],
            'review_rule'=>'A reported mismatch/concern requires the existing independent owner approval workflow. The original requester executes the unchanged encrypted proposal; payment totals are not changed while review is pending.',
            'references'=>[
                'https://caro.doh.gov.ph/mahalagang-paalala-para-sa-mga-pwd-id-holders/',
                'https://ncda.gov.ph/2026/09/09/institutionalization-and-implementation-of-a-unified-persons-with-disabilities-identification-system-administrative-order-no-001-series-of-2026/',
                'https://bir-cdn.bir.gov.ph/BIR/pdf/RMC%20No.%2063-2026.pdf',
                'https://psa.gov.ph/content/public-advisory-37'
            ]];
    }

    /** Stable normalized input is encrypted in an approval and bound to that exact order/version. */
    public static function normalize(array $p,string $kind,bool $allowUnresolved=false):array {
        $type=Input::choice($p['beneficiary_type']??'',['senior','pwd']);
        Problem::require($type===$kind,'DISCOUNT','Beneficiary and discount types do not match.');
        $version=Input::integer($p['checklist_version']??1,1,2);
        Problem::require(($p['physically_verified']??false)===true,'DISCOUNT','Inspect the presented identity evidence before applying the benefit.');
        // Version one is the explicit v0.5 physical-inspection assertion. Version two has separate required checks.
        $holder=$p['holder_matches_document']??($version===1);
        $details=$p['document_details_checked']??($version===1);
        Problem::require(is_bool($holder)&&is_bool($details),'DISCOUNT_CHECKLIST','Record both document checks.');
        if(!$allowUnresolved)Problem::require($holder===true&&$details===true,'DISCOUNT_CHECKLIST','Confirm the document/holder match and required details, or keep the benefit pending for independent review.');
        $document=Input::choice($p['document_type']??($type==='senior'?'osca_id':'pwd_id'),$type==='senior'?['osca_id','digital_senior_id','philippine_passport','government_id']:['pwd_id','unified_pwd_id','ncda_id','philippine_passport']);
        $result=Input::choice($p['registry_check']??'not_checked',['not_checked','operator_matched','no_match','unavailable','mismatch']);
        $source=Input::choice($p['registry_source']??'none',['none','ncsc','doh_prpwd','baguio_pdao','psa_national_id','issuing_office','other_official']);
        Problem::require($result==='not_checked'||$source!=='none','DISCOUNT','Name the official source consulted for the recorded check.');
        if($version===2&&$source!=='none'){
            $allowed=$type==='pwd'?['doh_prpwd','baguio_pdao','issuing_office','other_official']:['ncsc','psa_national_id','issuing_office','other_official'];
            Problem::require(in_array($source,$allowed,true),'DISCOUNT_SOURCE','Use a verification source appropriate to this benefit.');
            Problem::require(!($source==='ncsc'&&in_array($result,['operator_matched','no_match','mismatch'],true)),
                'DISCOUNT_SOURCE','The NCSC guidance page is not a searchable ID registry. Record inspection of the presented Digital NSCID or the actual issuing-office check.');
            Problem::require($source!=='psa_national_id'||$document==='government_id','DISCOUNT_SOURCE','PSA National ID Check authenticates a National ID, not another Senior Citizen document.');
        }
        $concern=Input::choice($p['authenticity_concern']??'none',['none','details_mismatch','unreadable','suspected_alteration','other']);
        if($result==='mismatch'&&$concern==='none')$concern='details_mismatch';
        if(!$holder&&$concern==='none')$concern='details_mismatch';
        if(!$details&&$concern==='none')$concern='unreadable';
        $note=Input::text($p['review_note']??'',300,false);
        Problem::require($concern==='none'||$note!=='','DISCOUNT_REVIEW_NOTE','Briefly record the concern for the independent reviewer; omit diagnoses and unnecessary personal details.');
        $number=Input::text($p['id_number']??'',100);
        Problem::require(preg_replace('/[^a-z0-9]/','',strtolower($number))!=='','DISCOUNT','Record the presented identity document number.');
        return ['checklist_version'=>$version,'cardholder_name'=>Input::text($p['cardholder_name']??'',100),
            'id_number'=>$number,'beneficiary_type'=>$type,'issuing_office'=>Input::text($p['issuing_office']??'',100),
            'document_type'=>$document,'physically_verified'=>true,'holder_matches_document'=>$holder,'document_details_checked'=>$details,
            'registry_check'=>$result,'registry_source'=>$source,'registry_reference'=>Input::text($p['registry_reference']??'',120,false),
            'authenticity_concern'=>$concern,'review_note'=>$note,
            'signature_collected'=>($p['signature_collected']??false)===true,'tin'=>Input::text($p['tin']??'',32,false)];
    }

    public static function needsReview(array $p):bool {return $p['authenticity_concern']!=='none'||$p['registry_check']==='mismatch';}

    public static function evidence(array $p,int $actor,string $at,?array $review=null):array {
        $sources=array_column(self::guide()['sources'],null,'id');
        $inconclusive=in_array($p['registry_check'],['no_match','unavailable'],true);
        return ['cardholder_name'=>$p['cardholder_name'],'id_number'=>$p['id_number'],'type'=>$p['beneficiary_type'],
            'issuing_office'=>$p['issuing_office'],'document_type'=>$p['document_type'],'checklist_version'=>$p['checklist_version'],
            'holder_matches_document'=>$p['holder_matches_document'],'document_details_checked'=>$p['document_details_checked'],
            'registry_check'=>['result'=>$p['registry_check'],'source'=>$p['registry_source'],'reference'=>$p['registry_reference'],
                'source_url'=>$sources[$p['registry_source']]['url']??null,'operator_assertion'=>true,'system_validated'=>false,'checked_by'=>$actor,'checked_at'=>$at],
            'verification_method'=>'staff_inspected_presented_document','verification_status'=>$review!==null?'independently_reviewed':($inconclusive?'manual_evidence_registry_inconclusive':($p['registry_check']==='operator_matched'?'operator_reported_official_match':'staff_inspected')),
            'follow_up_recommended'=>$inconclusive,'authenticity_concern'=>$p['authenticity_concern'],'review_note'=>$p['review_note'],
            'independent_review'=>$review,'verified_by'=>$actor,'verified_at'=>$at,
            'signature_collected'=>$p['signature_collected'],'tin'=>$p['tin']];
    }
}
