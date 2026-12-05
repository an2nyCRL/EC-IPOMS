<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Application;
use Eclissi\Core\{Crypto,Decimal,Input,Problem};
use Eclissi\Security\DemoOwner;

/** Versioned classroom fixture; existing stock, identities and transactions are never rewritten. */
final class ClassroomInventory {
    public const SOURCE_KEY='classroom-inventory-v079-v1';

    public static function run(Application $app,array $options):array {
        Problem::require(PHP_SAPI==='cli','CLASSROOM_ONLY','Use the local console to load classroom inventory.',403);
        Input::exactKeys($options,['owner-username','confirm-demo']);
        self::environment($app);
        Problem::require(($options['confirm-demo']??'')==='1','CLASSROOM_CONFIRMATION','Add --confirm-demo=1 to confirm that fictional stock, receipts and purchase orders will be added to this demonstration installation.',409);
        Problem::require(is_string($options['owner-username']??null)&&trim($options['owner-username'])!=='','CLASSROOM_OWNER','Provide --owner-username for an existing active, verified Business Owner. This command does not create an account.',403);
        $username=Input::username($options['owner-username']);
        return self::load($app,$username,null,'local-console');
    }

    /** Normal classroom install/upgrade step; never creates an owner to obtain permissions. */
    public static function prepare(Application $app):array {
        Problem::require(PHP_SAPI==='cli','CLASSROOM_ONLY','Classroom installation preparation runs through the local console.',403);
        if(!self::automaticAllowed($app))return ['applied'=>false,'status'=>'not_applicable'];
        return self::load($app,null,null,'automatic-classroom-setup');
    }

    /** Called only after a successful owner password login has committed. No GET performs setup. */
    public static function afterOwnerLogin(Application $app,array $actor):array {
        if(!self::automaticAllowed($app))return ['applied'=>false,'status'=>'not_applicable'];
        Problem::require(!$app->db->inTransaction(),'CLASSROOM_TRANSACTION','Complete sign-in before preparing classroom records.',500);
        return self::load($app,null,$actor,'automatic-owner-sign-in');
    }

    private static function automaticAllowed(Application $app):bool {
        return $app->config->get('APP_ENV')==='development'
            &&$app->config->get('BILLING_MODE')==='demo'
            &&($app->billing->profile()['mode']??'')==='demo';
    }

    private static function load(Application $app,?string $username,?array $ownerActor,string $via):array {
        return $app->db->transaction(function()use($app,$username,$ownerActor,$via){
            $db=$app->db;
            Problem::require($db->lock('SELECT id FROM system_state WHERE id=1')!==null,'CLASSROOM_STATE','Complete the installation before loading sample inventory.',409);
            // Billing settings and other setup tools share this installation lock.
            // Recheck the effective saved billing profile inside the transaction.
            self::environment($app);
            if($ownerActor!==null)$actor=$ownerActor;
            else{
                if($username!==null){
                    $owner=$db->one('SELECT id,username,access_version FROM staff WHERE username=?',[$username]);
                    Problem::require($owner!==null,'CLASSROOM_OWNER','That owner username does not exist. Complete owner registration first; no account has been created.',403);
                }else{
                    $owner=null;
                    foreach($db->rows("SELECT * FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND security_ready_at IS NOT NULL AND (quarantine_until IS NULL OR quarantine_until<=?) ORDER BY id",[$app->clock->now()])as $candidate){
                        // A disabled legacy demonstration identity is not a usable owner.
                        if(DemoOwner::synthetic($candidate)&&!DemoOwner::account($app->config,$candidate))continue;
                        $owner=$candidate;break;
                    }
                    if($owner===null)return ['applied'=>false,'status'=>'owner_setup_pending','message'=>'Classroom stock will be prepared automatically after the first Business Owner signs in.'];
                }
                // Local setup attribution is explicit in the manifest and final audit.
                // No login session, password freshness or verification record is fabricated.
                $actor=['id'=>(int)$owner['id'],'access_version'=>(int)$owner['access_version'],'scope'=>'normal'];
            }
            $user=$app->gate->check($actor,['owner'],false,true);

            $done=$db->one('SELECT summary_json FROM catalog_setup_runs WHERE source_key=?',[self::SOURCE_KEY]);
            if($done){
                $manifest=json_decode($done['summary_json'],true,128,JSON_THROW_ON_ERROR);
                Problem::require(is_array($manifest)&&($manifest['source_key']??'')===self::SOURCE_KEY&&($manifest['schema_version']??null)===1,'CLASSROOM_STATE','The saved classroom manifest needs review. No sample records were changed.',409);
                return ['applied'=>false,'replayed'=>true,'status'=>'ready','manifest'=>$manifest,'message'=>'Classroom inventory was already loaded. The original manifest is shown; all later edits, usage, waste, dates and purchase progress are preserved.'];
            }

            [$source,$hash]=self::source();
            self::collisionCheck($app,$source);
            $businessDate=$app->clock->date();
            $date=new \DateTimeImmutable($businessDate,new \DateTimeZone('Asia/Manila'));
            $manifest=[
                'schema_version'=>1,'source_key'=>self::SOURCE_KEY,'fictional'=>true,
                'notice'=>$source['notice'],'business_date'=>$businessDate,'loaded_at'=>$app->clock->now(),
                'timezone'=>'Asia/Manila','executed_via'=>$via,'automatic'=>$via!=='local-console',
                'attribution_note'=>$via==='local-console'?'Explicit local-console sample loading attributed to the selected owner.':'Automatically generated classroom samples under an existing owner identity; this is not a manual stock entry by that person.',
                'recorded_by'=>['id'=>(int)$user['id'],'username'=>$user['username'],'full_name'=>$user['full_name']],
                'category'=>[],'suppliers'=>[],'items'=>[],'batches'=>[],'receipts'=>[],
                'purchase_orders'=>[],'opening_count'=>[],'submission_keys'=>[]
            ];
            $category=$app->inventory->category($actor,$source['category']);
            $manifest['category']=['id'=>(int)$category['id'],'name'=>$source['category']['name']];

            foreach($source['suppliers']as $code=>$definition){
                $supplier=$app->inventory->supplier($actor,$definition);
                // A concurrent normal supplier creation must not cause the sample
                // loader to borrow or modify a supplier it did not create.
                Problem::require(!($supplier['reused']??false),'CLASSROOM_COLLISION','A sample supplier name is already in use. Existing records were preserved.',409);
                $manifest['suppliers'][$code]=['id'=>(int)$supplier['id'],'name'=>$definition['name']];
            }

            foreach($source['items']as $code=>$definition){
                $supplierId=$manifest['suppliers'][$definition['supplier']]['id'];
                $item=$app->inventory->create($actor,[
                    'name'=>$definition['name'],'category_id'=>$category['id'],'unit'=>$definition['unit'],
                    'expiry_mode'=>$definition['expiry_mode'],'reorder_level'=>$definition['reorder_level'],
                    'target_stock'=>$definition['target_stock'],'preferred_supplier_id'=>$supplierId,
                    'lead_time_days'=>$definition['lead_time_days']
                ]);
                $id=(int)$item['id'];
                $manifest['items'][$code]=[
                    'id'=>$id,'name'=>$definition['name'],'unit'=>$definition['unit'],
                    'expiry_mode'=>$definition['expiry_mode'],'initial_stock_q4'=>0,
                    'reorder_level_q4'=>Decimal::parse($definition['reorder_level'],4),
                    'target_stock_q4'=>Decimal::parse($definition['target_stock'],4)
                ];
                foreach($definition['receipts']as $receipt){
                    $receiptCode=$receipt['code'];$key=self::key('receipt-'.$receiptCode);
                    $received=$app->inventory->receive($actor,[
                        'inventory_id'=>$id,'quantity'=>$receipt['quantity'],'unit_cost'=>$receipt['unit_cost'],
                        'supplier_id'=>$supplierId,'purchase_date'=>$businessDate,
                        'supplier_reference'=>'SAMPLE-'.strtoupper($receiptCode),
                        'submission_key'=>$key,'lot_code'=>'SAMPLE-'.strtoupper($receiptCode),
                        'expires_on'=>self::date($date,$receipt['expires_after_days'])
                    ]);
                    $manifest['submission_keys']['receipt-'.$receiptCode]=$key;
                    $manifest['receipts'][$receiptCode]=['id'=>(int)$received['id'],'inventory_id'=>$id,'internal_reference'=>$received['internal_reference']];
                }
            }

            // An expired opening balance is an explicitly fictional observation,
            // not an expired supplier delivery. Normal receipt validation stays intact.
            $opening=$source['expired_opening_count'];
            $expiredId=$manifest['items'][$opening['item']]['id'];
            $expiredItem=$db->record('inventory_items',$expiredId);
            $countKey=self::key('expired-opening-count');
            $count=$app->inventory->count($actor,[
                'inventory_id'=>$expiredId,'version'=>$expiredItem['record_version'],
                'counted_quantity'=>$opening['quantity'],'notes'=>$opening['reason'],'submission_key'=>$countKey
            ]);
            $review=$app->inventory->applyCount($actor,[
                'id'=>$count['id'],'version'=>$expiredItem['record_version'],'reason'=>$opening['reason'],
                'lot_code'=>'SAMPLE-EXPIRED-OPENING','expires_on'=>self::date($date,$opening['expires_after_days'])
            ]);
            $manifest['opening_count']=[
                'id'=>(int)$count['id'],'review_id'=>(int)$review['id'],'inventory_id'=>$expiredId,
                'quantity_q4'=>Decimal::parse($opening['quantity'],4),'unit_cost_centavos'=>null,'reason'=>$opening['reason']
            ];
            $manifest['submission_keys']['expired-opening-count']=$countKey;

            foreach($source['purchase_orders']as $code=>$definition){
                $lines=[];
                foreach($definition['lines']as $line)$lines[]=[
                    'inventory_id'=>$manifest['items'][$line['item']]['id'],'quantity'=>$line['quantity'],'unit_cost'=>$line['unit_cost']
                ];
                $key=self::key('order-'.$code);
                $order=$app->purchasing->save($actor,[
                    'supplier_id'=>$manifest['suppliers'][$definition['supplier']]['id'],
                    'expected_on'=>self::date($date,$definition['expected_after_days']),
                    'notes'=>$definition['notes'],'lines'=>$lines,'submission_key'=>$key
                ]);
                $orderId=(int)$order['id'];
                $manifest['submission_keys']['order-'.$code]=$key;
                foreach($definition['actions']as $action){
                    $row=$db->record('inventory_purchase_orders',$orderId);
                    $app->purchasing->transition($actor,[
                        'id'=>$orderId,'version'=>$row['record_version'],'action'=>$action,
                        'notes'=>'Fictional classroom setup: '.$definition['title'].'. No supplier was contacted.'
                    ]);
                }
                if(isset($definition['receipt'])){
                    $receipt=$definition['receipt'];$itemId=$manifest['items'][$receipt['item']]['id'];
                    $line=$db->one('SELECT id FROM inventory_purchase_order_lines WHERE purchase_order_id=? AND inventory_id=?',[$orderId,$itemId]);
                    Problem::require($line!==null,'CLASSROOM_SOURCE','The sample delivery has no matching order line.',500);
                    $row=$db->record('inventory_purchase_orders',$orderId);$receiptKey=self::key('order-receipt-'.$code);
                    $received=$app->purchasing->receive($actor,[
                        'id'=>$orderId,'version'=>$row['record_version'],'purchase_date'=>$businessDate,
                        'supplier_reference'=>'SAMPLE-CUPS-PARTIAL','submission_key'=>$receiptKey,
                        'lines'=>[['order_line_id'=>(int)$line['id'],'quantity'=>$receipt['quantity'],
                            'lot_code'=>'SAMPLE-CUPS-PARTIAL','no_expiry'=>$receipt['no_expiry']]]
                    ]);
                    $manifest['submission_keys']['order-receipt-'.$code]=$receiptKey;
                    $manifest['receipts']['cups-partial']=[
                        'id'=>(int)$received['purchase_ids'][0],'inventory_id'=>$itemId,
                        'purchase_order_id'=>$orderId,'po_receipt_id'=>(int)$received['receipt_id']
                    ];
                }
                $saved=$app->purchasing->list($actor,['id'=>$orderId])['orders'][0];
                $manifest['purchase_orders'][$code]=[
                    'id'=>$orderId,'reference'=>$saved['reference'],'title'=>$definition['title'],
                    'initial_status'=>$saved['status'],'expected_on'=>$saved['expected_on'],
                    'estimated_total_centavos'=>(int)$saved['estimated_total'],
                    'received_value_centavos'=>(int)$saved['received_value'],
                    'lines'=>array_map(static fn($line)=>[
                        'id'=>(int)$line['id'],'inventory_id'=>(int)$line['inventory_id'],
                        'quantity_ordered_q4'=>(int)$line['quantity_ordered'],
                        'quantity_received_q4'=>(int)$line['quantity_received'],
                        'outstanding_q4'=>(int)$line['remaining_quantity'],'unit_cost_centavos'=>(int)$line['unit_cost']
                    ],$saved['lines'])
                ];
            }

            $knownValue=0;
            foreach($manifest['items']as &$item){
                $item['initial_stock_q4']=(int)$db->record('inventory_items',$item['id'])['current_stock'];
                foreach($db->rows('SELECT * FROM inventory_lots WHERE inventory_id=? ORDER BY id',[$item['id']])as $lot){
                    $manifest['batches'][]=[
                        'id'=>(int)$lot['id'],'inventory_id'=>(int)$lot['inventory_id'],
                        'purchase_id'=>$lot['purchase_id']===null?null:(int)$lot['purchase_id'],
                        'lot_code'=>$lot['lot_code'],'origin'=>$lot['origin'],'expiry_status'=>$lot['expiry_status'],
                        'expires_on'=>$lot['expires_on'],'initial_quantity_q4'=>(int)$lot['quantity_remaining'],
                        'unit_cost_centavos'=>$lot['unit_cost']===null?null:(int)$lot['unit_cost']
                    ];
                    if($lot['unit_cost']!==null)$knownValue+=Decimal::divide((int)$lot['quantity_remaining']*(int)$lot['unit_cost'],10000);
                }
            }unset($item);
            $manifest['initial_known_stock_value_centavos']=$knownValue;
            $manifest['uncosted_stock_notice']='The fictional expired-milk opening count has no supplier receipt or known cost. It is excluded from known stock value.';
            $manifestJson=Crypto::canonical($manifest);
            $db->insert('catalog_setup_runs',[
                'source_key'=>self::SOURCE_KEY,'source_hash'=>$hash,'summary_json'=>$manifestJson,'applied_at'=>$app->clock->now()
            ]);
            $app->audit->record((int)$actor['id'],'inventory.classroom_samples_loaded','inventory-source:'.self::SOURCE_KEY,[
                'fictional'=>true,'executed_via'=>$via,'automatic'=>$via!=='local-console','business_date'=>$businessDate,
                'attribution_note'=>$manifest['attribution_note'],
                'item_ids'=>array_column($manifest['items'],'id'),'supplier_ids'=>array_column($manifest['suppliers'],'id'),
                'purchase_order_ids'=>array_column($manifest['purchase_orders'],'id'),
                'opening_count_id'=>$count['id'],'existing_stock_preserved'=>true
            ]);
            return ['applied'=>true,'replayed'=>false,'status'=>'loaded','manifest'=>json_decode($manifestJson,true,128,JSON_THROW_ON_ERROR),'message'=>'Seven fictional stock items, two fictional suppliers and two sample purchase orders were added. Existing stock and accounts were preserved. Search Sample in Inventory.'];
        });
    }

    private static function environment(Application $app):void {
        Problem::require($app->config->get('APP_ENV')==='development'&&$app->config->get('BILLING_MODE')==='demo',
            'CLASSROOM_ONLY','Classroom inventory requires APP_ENV=development and BILLING_MODE=demo. It cannot load into a production or registered-billing installation.',403);
        Problem::require(($app->billing->profile()['mode']??'')==='demo','CLASSROOM_ONLY','The saved billing profile is not a demonstration profile. No fictional inventory was added.',403);
    }

    private static function source():array {
        $file=dirname(__DIR__,2).'/database/classroom_inventory.json';
        Problem::require(is_file($file)&&is_readable($file),'CLASSROOM_SOURCE','The classroom inventory definition is missing. Use a complete release.',500);
        $bytes=file_get_contents($file);
        Problem::require($bytes!==false,'CLASSROOM_SOURCE','The classroom inventory definition could not be read.',500);
        $source=json_decode($bytes,true,64,JSON_THROW_ON_ERROR);
        Problem::require(is_array($source)&&($source['source_key']??'')===self::SOURCE_KEY
            &&count($source['items']??[])===7&&count($source['suppliers']??[])===2&&count($source['purchase_orders']??[])===2,
            'CLASSROOM_SOURCE','The classroom inventory definition has an unexpected version or size.',500);
        return [$source,hash('sha256',$bytes)];
    }

    private static function collisionCheck(Application $app,array $source):void {
        $reserved=[
            'inventory_categories'=>[$source['category']['name']],
            'suppliers'=>array_column($source['suppliers'],'name'),
            'inventory_items'=>array_column($source['items'],'name')
        ];
        foreach($reserved as $table=>$names){
            $wanted=array_map(self::name(...),$names);
            foreach($app->db->rows('SELECT name FROM '.$table)as $row){
                Problem::require(!in_array(self::name($row['name']),$wanted,true),'CLASSROOM_COLLISION',
                    'A reserved classroom name is already in use: '.$row['name'].'. Existing records were preserved; review the name before loading samples.',409);
            }
        }
    }

    private static function name(string $value):string {
        return mb_strtolower(preg_replace('/\s+/u',' ',trim($value))??'','UTF-8');
    }

    private static function key(string $purpose):string {
        return 'classroom079_'.hash('sha256',self::SOURCE_KEY.':'.$purpose);
    }

    private static function date(\DateTimeImmutable $base,int $days):string {
        return $base->modify(($days>=0?'+':'').$days.' days')->format('Y-m-d');
    }
}
