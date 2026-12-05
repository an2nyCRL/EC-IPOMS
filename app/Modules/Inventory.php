<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Config,Crypto,Clock,Decimal,Input,Problem,Audit};
use Eclissi\Security\{Gate,Governance};
final class Inventory {
    private InventoryLots $lots;
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Governance $governance,private Audit $audit){
        $this->lots=new InventoryLots($db,$clock,$audit);
    }
    public function list(array $actor,array $filters=[]):array{
        $this->gate->check($actor,['owner','lead','inventory','inventory_viewer'],false,false,true);
        $movements=\Eclissi\Core\Page::query($this->db,'t.*,i.name AS item_name,i.unit,s.full_name AS recorded_by_name','FROM inventory_transactions t JOIN inventory_items i ON i.id=t.inventory_id JOIN staff s ON s.id=t.recorded_by','',[],'t.id DESC',$filters);
        $counts=\Eclissi\Core\Page::query($this->db,'c.*,i.name AS item_name,i.unit,s.full_name AS recorded_by_name,r.reviewed_at,r.reviewed_by,r.reason AS review_reason,v.full_name AS reviewed_by_name','FROM inventory_counts c JOIN inventory_items i ON i.id=c.inventory_id JOIN staff s ON s.id=c.recorded_by LEFT JOIN inventory_count_reviews r ON r.count_id=c.id LEFT JOIN staff v ON v.id=r.reviewed_by','',[],'c.id DESC',['page'=>$filters['counts_page']??0,'page_size'=>$filters['counts_page_size']??50]);
        $receipts=\Eclissi\Core\Page::query($this->db,
            'p.*,i.name AS item_name,i.unit,s.full_name AS recorded_by_name,COALESCE(NULLIF(d.supplier_name_snapshot,\'\'),v.name,\'\') AS supplier_name,COALESCE(d.internal_reference,p.reference) AS internal_reference,COALESCE(d.supplier_reference,p.reference) AS supplier_reference,x.id AS receipt_image_id,x.original_name AS receipt_image_name,x.mime_type AS receipt_image_type,x.byte_size AS receipt_image_size',
            'FROM purchases p JOIN inventory_items i ON i.id=p.inventory_id JOIN staff s ON s.id=p.recorded_by LEFT JOIN suppliers v ON v.id=p.supplier_id LEFT JOIN purchase_receiving_details d ON d.purchase_id=p.id LEFT JOIN purchase_receipt_images x ON x.purchase_id=p.id',
            '',[],'p.id DESC',['page'=>$filters['receipts_page']??0,'page_size'=>$filters['receipts_page_size']??25]);
        $usage=\Eclissi\Core\Page::query($this->db,'u.*,i.name AS item_name,i.unit,s.full_name AS recorded_by_name',
            'FROM inventory_usage_entries u JOIN inventory_items i ON i.id=u.inventory_id JOIN staff s ON s.id=u.recorded_by','u.balance_after IS NOT NULL',[],'u.id DESC',
            ['page'=>$filters['usage_page']??0,'page_size'=>$filters['usage_page_size']??25]);
        $items=$this->db->rows("SELECT i.*,c.name AS category,d.origin AS setup_origin,d.note AS setup_note,d.reviewed_at AS definition_reviewed_at FROM inventory_items i JOIN inventory_categories c ON c.id=i.category_id LEFT JOIN inventory_item_setup d ON d.inventory_id=i.id ORDER BY i.name");
        $batchSummary=$this->lots->summaries();$incoming=[];
        foreach($this->db->rows("SELECT l.inventory_id,SUM(l.quantity_ordered-l.quantity_received) AS quantity FROM inventory_purchase_order_lines l JOIN inventory_purchase_orders p ON p.id=l.purchase_order_id WHERE p.status IN ('approved','ordered','partially_received') GROUP BY l.inventory_id")as $row)$incoming[(int)$row['inventory_id']]=(int)$row['quantity'];
        foreach($items as &$item){
            $item['legacy_sample']=($item['setup_origin']??'')==='legacy_sample';$item['suggested_definition']=($item['setup_origin']??'')==='suggested'&&empty($item['definition_reviewed_at']);
            $id=(int)$item['id'];$controls=$this->lots->controls($id);unset($controls['inventory_id'],$controls['updated_by'],$controls['updated_at']);$item=array_merge($item,$controls);
            $totals=$batchSummary[$id]??['allocated_stock'=>0,'expired_stock'=>0,'unknown_expiry_stock'=>0,'undated_stock'=>0,'expiring_stock'=>0,'next_expiry'=>null,'known_value'=>0,'uncosted_stock'=>0];
            $totals['unallocated_stock']=max(0,(int)$item['current_stock']-$totals['allocated_stock']);
            $totals['unknown_expiry_stock']+=$totals['unallocated_stock'];$totals['undated_stock']+=$totals['unallocated_stock'];$totals['uncosted_stock']+=$totals['unallocated_stock'];
            $totals['usable_stock']=max(0,(int)$item['current_stock']-$totals['expired_stock']-($item['expiry_mode']==='required'?$totals['undated_stock']:$totals['unknown_expiry_stock']));
            $totals['incoming_stock']=$incoming[$id]??0;
            $totals['suggested_order']=((int)$item['reorder_level']>0&&$totals['usable_stock']<=(int)$item['reorder_level'])?max(0,(int)$item['target_stock']-$totals['usable_stock']-$totals['incoming_stock']):0;
            $item=array_merge($item,$totals);
        }unset($item);
        $lotWhere='l.quantity_remaining>0';$lotParams=[];
        if(!empty($filters['lots_inventory_id'])){$lotWhere.=' AND l.inventory_id=?';$lotParams[]=Input::id($filters['lots_inventory_id']);}
        if(($filters['lots_status']??'')==='expired'){$lotWhere.=' AND l.expires_on<?';$lotParams[]=$this->clock->date();}
        if(($filters['lots_status']??'')==='unknown')$lotWhere.=" AND (l.expiry_status='unknown' OR (l.expiry_status<>'dated' AND EXISTS (SELECT 1 FROM inventory_controls review_controls WHERE review_controls.inventory_id=l.inventory_id AND review_controls.expiry_mode='required')))";
        $lots=\Eclissi\Core\Page::query($this->db,'l.*,i.name AS item_name,i.unit,s.full_name AS recorded_by_name','FROM inventory_lots l JOIN inventory_items i ON i.id=l.inventory_id JOIN staff s ON s.id=l.created_by',$lotWhere,$lotParams,'CASE WHEN l.expires_on IS NULL THEN 1 ELSE 0 END,l.expires_on,l.id',['page'=>$filters['lots_page']??0,'page_size'=>$filters['lots_page_size']??50]);
        return ['tracking_mode'=>'manual','stock_policy'=>'Stock changes through receiving, recorded use or waste, and approved corrections. Sales and refills do not deduct ingredients or control menu availability.',
            'business_date'=>$this->clock->date(),'lots'=>$lots['items'],'lots_page'=>$lots,
            'counts_page'=>$counts,'counts'=>$counts['items'],'receipts_page'=>$receipts,'receipts'=>$receipts['items'],'usage_page'=>$usage,'usage_entries'=>$usage['items'],
            'movements_page'=>$movements,'items'=>$items,'categories'=>$this->db->rows('SELECT * FROM inventory_categories ORDER BY name'),'suppliers'=>$this->db->rows("SELECT s.*,COALESCE(d.record_version,1) AS record_version,COALESCE(d.email,'') AS email,COALESCE(d.contact_person,'') AS contact_person,COALESCE(d.notes,'') AS notes FROM suppliers s LEFT JOIN supplier_details d ON d.supplier_id=s.id ORDER BY s.name"),'movements'=>$movements['items']];
    }
    public function category(array $actor,array $data):array{
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['id','version','name','description','status']);
        $name=Input::text($data['name']??'',100);
        $description=Input::text($data['description']??'',255,false);
        return $this->db->transaction(function()use($actor,$data,$name,$description){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            if(empty($data['id']))$id=$this->db->insert('inventory_categories',['name'=>$name,'description'=>$description]);
            else{
                $id=Input::id($data['id']);
                $r=$this->db->record('inventory_categories',$id,true);
                Input::version($r,$data['version']??0);
                $status=Input::choice($data['status']??'active',['active','inactive']);
                if($status==='inactive')Problem::require(!$this->db->one("SELECT id FROM inventory_items WHERE category_id=? AND status='active'",[$id]),'REFERENCED','Deactivate its active items before the category.');
                $this->db->update('inventory_categories',$id,['name'=>$name,'description'=>$description,'status'=>$status,'record_version'=>(int)$r['record_version']+1]);
            }
            $this->audit->record((int)$actor['id'],'category.saved','category:'.$id);
            return ['id'=>$id];
        });
    }
    public function supplier(array $actor,array $data):array{
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['id','version','name','contact','address','email','contact_person','notes','status']);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            $name=self::supplierName($data['name']??'');$contact=Input::text($data['contact']??'',50,false);$address=Input::text($data['address']??'',255,false);
            $email=($data['email']??'')===''?'':Input::email($data['email']);$person=Input::text($data['contact_person']??'',100,false);$notes=Input::text($data['notes']??'',500,false);
            $status=Input::choice($data['status']??'active',['active','inactive']);
            if(empty($data['id'])){
                $supplier=$this->resolveSupplierName($name,$contact,$address);$id=(int)$supplier['id'];
                if(!$supplier['created'])return ['id'=>$id,'reused'=>true,'message'=>'This supplier already exists. Open Edit to change its details.'];
                if($status==='inactive')$this->db->update('suppliers',$id,['status'=>'inactive']);
                $version=1;
            }else{
                $id=Input::id($data['id']);$old=$this->db->record('suppliers',$id,true);
                $details=$this->db->one('SELECT * FROM supplier_details WHERE supplier_id=?',[$id]);$version=(int)($details['record_version']??1);
                Input::version(['record_version'=>$version],$data['version']??0);$version++;
                if($status==='inactive')Problem::require(!$this->db->one("SELECT id FROM inventory_purchase_orders WHERE supplier_id=? AND status IN ('draft','submitted','approved','ordered','partially_received')",[$id]),'SUPPLIER_IN_USE','Complete or cancel the supplier’s open purchase orders before archiving.',409);
                $canonical=mb_strtolower($name,'UTF-8');$key=hash('sha256',$canonical);
                $insert=$this->db->driver->dialect()==='mysql'?'INSERT INTO supplier_name_keys(name_key,supplier_id,created_at) VALUES (?,NULL,?) ON DUPLICATE KEY UPDATE name_key=name_key':'INSERT OR IGNORE INTO supplier_name_keys(name_key,supplier_id,created_at) VALUES (?,NULL,?)';
                $this->db->run($insert,[$key,$this->clock->now()]);$reserved=$this->db->lock('SELECT * FROM supplier_name_keys WHERE name_key=?',[$key]);
                Problem::require($reserved['supplier_id']===null||(int)$reserved['supplier_id']===$id,'SUPPLIER_DUPLICATE','A supplier with this name already exists.',409);
                foreach($this->db->rows('SELECT id,name FROM suppliers WHERE id<>?',[$id])as $other)Problem::require(mb_strtolower(self::supplierName($other['name']),'UTF-8')!==$canonical,'SUPPLIER_DUPLICATE','A supplier with this name already exists.',409);
                $this->db->run('UPDATE supplier_name_keys SET supplier_id=NULL WHERE supplier_id=? AND name_key<>?',[$id,$key]);
                $this->db->update('supplier_name_keys',$key,['supplier_id'=>$id],'name_key');
                $this->db->update('suppliers',$id,['name'=>$name,'contact'=>$contact,'address'=>$address,'status'=>$status]);
            }
            $details=['email'=>$email,'contact_person'=>$person,'notes'=>$notes,'record_version'=>$version,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()];
            if($this->db->one('SELECT supplier_id FROM supplier_details WHERE supplier_id=?',[$id]))$this->db->update('supplier_details',$id,$details,'supplier_id');
            else $this->db->insert('supplier_details',['supplier_id'=>$id,...$details]);
            $this->audit->record((int)$actor['id'],empty($data['id'])?'supplier.created':'supplier.updated','supplier:'.$id,['name'=>$name,'status'=>$status]);
            return ['id'=>$id,'version'=>$version,'message'=>'Supplier saved.'];
        });
    }
    private static function supplierName(mixed $name,bool $required=true):string {
        return preg_replace('/\s+/u',' ',Input::text($name,100,$required))??'';
    }
    /** Reserve a stable name key before inserting; this serializes concurrent typed names. */
    private function resolveSupplierName(string $name,string $contact='',string $address=''):array {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Supplier creation requires a transaction.',500);
        $canonical=mb_strtolower($name,'UTF-8');$key=hash('sha256',$canonical);
        $sql=$this->db->driver->dialect()==='mysql'
            ?'INSERT INTO supplier_name_keys(name_key,supplier_id,created_at) VALUES (?,NULL,?) ON DUPLICATE KEY UPDATE name_key=name_key'
            :'INSERT OR IGNORE INTO supplier_name_keys(name_key,supplier_id,created_at) VALUES (?,NULL,?)';
        $this->db->run($sql,[$key,$this->clock->now()]);
        $entry=$this->db->lock('SELECT * FROM supplier_name_keys WHERE name_key=?',[$key]);
        if($entry['supplier_id']!==null){
            $supplier=$this->db->record('suppliers',(int)$entry['supplier_id']);
            Problem::require($supplier['status']==='active','SUPPLIER','This supplier is inactive. Select an active supplier.');
            return ['id'=>(int)$supplier['id'],'name'=>$supplier['name'],'created'=>false];
        }
        $match=null;$inactive=false;
        foreach($this->db->rows('SELECT id,name,status FROM suppliers ORDER BY id')as $row){
            if(mb_strtolower(self::supplierName($row['name']),'UTF-8')!==$canonical)continue;
            if($row['status']==='active'){$match=$row;break;}$inactive=true;
        }
        Problem::require($match!==null||!$inactive,'SUPPLIER','This supplier is inactive. Select an active supplier.');
        $id=$match?(int)$match['id']:$this->db->insert('suppliers',['name'=>$name,'contact'=>$contact,'address'=>$address]);
        $this->db->update('supplier_name_keys',$key,['supplier_id'=>$id],'name_key');
        return ['id'=>$id,'name'=>$match['name']??$name,'created'=>$match===null];
    }
    /** Categories remain in historical records but are no longer required in item forms. */
    private function defaultCategory():int {
        $sql=$this->db->driver->dialect()==='mysql'
            ?"INSERT INTO inventory_categories(name,description) VALUES ('General','Stock items') ON DUPLICATE KEY UPDATE name=name"
            :"INSERT OR IGNORE INTO inventory_categories(name,description) VALUES ('General','Stock items')";
        $this->db->run($sql);
        $row=$this->db->lock("SELECT * FROM inventory_categories WHERE name='General'");
        if($row['status']!=='active'){
            // Retain an intentionally archived legacy category; any other active category is internal only.
            $active=$this->db->one("SELECT id FROM inventory_categories WHERE status='active' ORDER BY id LIMIT 1");
            if($active)return (int)$active['id'];
            for($number=1;$number<=100;$number++){
                $name=$number===1?'General stock':'General stock '.$number;
                $insert=$this->db->driver->dialect()==='mysql'
                    ?'INSERT INTO inventory_categories(name,description) VALUES (?,?) ON DUPLICATE KEY UPDATE name=name'
                    :'INSERT OR IGNORE INTO inventory_categories(name,description) VALUES (?,?)';
                $this->db->run($insert,[$name,'Stock items']);
                $candidate=$this->db->lock('SELECT id,status FROM inventory_categories WHERE name=?',[$name]);
                if($candidate['status']==='active')return (int)$candidate['id'];
            }
            throw new Problem('CATEGORY','An internal stock category could not be prepared. Review the archived categories.',409);
        }
        return (int)$row['id'];
    }
    private function saveControls(array $actor,int $id,array $data,int $level):void {
        $old=$this->lots->controls($id);
        $mode=Input::choice($data['expiry_mode']??$old['expiry_mode'],['unreviewed','required','none']);
        $target=isset($data['target_stock'])?Decimal::parse($data['target_stock'],4):(int)$old['target_stock'];
        $item=$this->db->record('inventory_items',$id);
        self::validateUnitQuantity($item,$target);
        self::validateUnitQuantity($item,$level);
        Problem::require($target===0||$target>=$level,'REORDER_TARGET','Target stock must be at least the low-stock alert level, or zero to leave recommendations off.');
        $supplier=array_key_exists('preferred_supplier_id',$data)?(empty($data['preferred_supplier_id'])?null:Input::id($data['preferred_supplier_id'])):$old['preferred_supplier_id'];
        if($supplier!==null)Problem::require($this->db->record('suppliers',(int)$supplier)['status']==='active','SUPPLIER','Select an active preferred supplier.');
        $days=Input::integer($data['lead_time_days']??$old['lead_time_days'],0,365);
        $values=['expiry_mode'=>$mode,'target_stock'=>$target,'preferred_supplier_id'=>$supplier,'lead_time_days'=>$days,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()];
        if($this->db->one('SELECT inventory_id FROM inventory_controls WHERE inventory_id=?',[$id]))$this->db->update('inventory_controls',$id,$values,'inventory_id');
        else $this->db->insert('inventory_controls',['inventory_id'=>$id,...$values]);
    }
    public function create(array $actor,array $data):array{
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['name','category_id','unit','reorder_level','expiry_mode','target_stock','preferred_supplier_id','lead_time_days']);
        $name=Input::text($data['name']??'',100);
        $category=empty($data['category_id'])?null:Input::id($data['category_id']);
        $unit=Input::choice($data['unit']??'',['piece','gram','millilitre','unit','portion','bottle']);
        $level=Decimal::parse($data['reorder_level']??'0',4);
        return $this->db->transaction(function()use($actor,$data,$name,$category,$unit,$level){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            $category??=$this->defaultCategory();
            $c=$this->db->record('inventory_categories',$category);
            Problem::require($c['status']==='active','CATEGORY','Select an active inventory category.');
            $id=$this->db->insert('inventory_items',['category_id'=>$category,'name'=>$name,'unit'=>$unit,'reorder_level'=>$level,'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->saveControls($actor,$id,$data,$level);
            $this->audit->record((int)$actor['id'],'inventory.created','inventory:'.$id);
            return ['id'=>$id,'message'=>'Item created with zero stock. Record a receipt or an approved opening count.'];
        });
    }
    public function update(array $actor,array $data):array{
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['id','version','name','category_id','status','reorder_level','expiry_mode','target_stock','preferred_supplier_id','lead_time_days']);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            $id=Input::id($data['id']??0);
            $r=$this->db->record('inventory_items',$id,true);
            Input::version($r,$data['version']??0);
            $status=Input::choice($data['status']??$r['status'],['active','inactive']);
            $level=Decimal::parse($data['reorder_level']??Decimal::format((int)$r['reorder_level'],4),4);
            if($status==='inactive')Problem::require((int)$r['current_stock']===0,'REFERENCED','Record the remaining use or an approved stock correction before archiving an item with stock. Historical recipes do not block archiving.');
            if($status==='inactive')Problem::require(!$this->db->one("SELECT l.id FROM inventory_purchase_order_lines l JOIN inventory_purchase_orders p ON p.id=l.purchase_order_id WHERE l.inventory_id=? AND p.status IN ('draft','submitted','approved','ordered','partially_received')",[$id]),'OPEN_PURCHASE_ORDER','Complete or cancel the item’s open purchase orders before archiving.',409);
            $cat=Input::id($data['category_id']??$r['category_id']);
            if(isset($data['category_id'])){
                $category=$this->db->record('inventory_categories',$cat);
                Problem::require($category['status']==='active','CATEGORY','Use an active category.');
            }
            $this->db->update('inventory_items',$id,['name'=>Input::text($data['name']??$r['name'],100),'category_id'=>$cat,'status'=>$status,'reorder_level'=>$level,'record_version'=>(int)$r['record_version']+1,'updated_at'=>$this->clock->now()]);
            $this->saveControls($actor,$id,$data,$level);
            // Saving an ordinary item definition records its human review; it does
            // not assert that a proposed recipe, supplier or opening quantity exists.
            $setup=$this->db->one('SELECT id,origin FROM inventory_item_setup WHERE inventory_id=?',[$id]);
            if($setup&&$setup['origin']!=='legacy_sample')$this->db->update('inventory_item_setup',(int)$setup['id'],['reviewed_by'=>$actor['id'],'reviewed_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'inventory.updated','inventory:'.$id);
            return ['id'=>$id];
        });
    }
    public function receive(array $actor,array $data):array{
        $this->gate->check($actor,['owner','lead','inventory'],true,false,true);
        Input::exactKeys($data,['inventory_id','quantity','supplier_id','supplier_name','reference','supplier_reference','purchase_date','submission_key','unit_cost','receipt_image','lot_code','expires_on','no_expiry']);
        $id=Input::id($data['inventory_id']??0);
        $quantity=Decimal::parse($data['quantity']??'',4);
        Problem::require($quantity>0,'QUANTITY','Received quantity must be positive.');
        $supplier=empty($data['supplier_id'])?null:Input::id($data['supplier_id']);
        $supplierName=self::supplierName($data['supplier_name']??'',false);
        Problem::require($supplier===null||$supplierName==='','SUPPLIER','Select an existing supplier or enter a new supplier name.');
        $reference=Input::text($data['supplier_reference']??$data['reference']??'',100,false);
        if(isset($data['supplier_reference'],$data['reference']))Problem::require($reference===Input::text($data['reference'],100,false),'INPUT','Use only one optional supplier receipt number.');
        $date=Input::date($data['purchase_date']??$this->clock->date());
        Problem::require($date<=$this->clock->date(),'DATE','A stock receipt cannot be dated in the future. Use a purchase order for an expected delivery.');
        $key=Input::key($data['submission_key']??'');
        $cost=($data['unit_cost']??'')===''?null:Decimal::parse($data['unit_cost']);
        Problem::require($cost===null||$quantity<=intdiv(PHP_INT_MAX,max(1,$cost)),'COST_RANGE','The quantity and unit cost are too large to value safely.');
        $lotDetails=array_intersect_key($data,array_flip(['lot_code','expires_on','no_expiry']));
        if(isset($lotDetails['lot_code']))$lotDetails['lot_code']=Input::text($lotDetails['lot_code'],100,false);
        $image=StockReceiptImages::validate($data['receipt_image']??null);
        $imageIdentity=$image===null?null:array_intersect_key($image,array_flip(['original_name','mime_type','byte_size','sha256']));
        $requestHash=hash('sha256',Crypto::canonical(['version'=>1,'inventory_id'=>$id,'quantity'=>$quantity,'supplier_id'=>$supplier,'supplier_name'=>mb_strtolower($supplierName,'UTF-8'),'supplier_reference'=>$reference,'purchase_date'=>$date,'unit_cost'=>$cost,'image'=>$imageIdentity,'actor_id'=>(int)$actor['id'],...($lotDetails?['batch'=>$lotDetails]:[])]));
        $internal='RCV-'.strtoupper(substr(hash('sha256',$key),0,24));
        return $this->db->transaction(function()use($actor,$id,$quantity,$supplier,$supplierName,$reference,$date,$key,$cost,$image,$requestHash,$internal,$lotDetails){
            $this->gate->check($actor,['owner','lead','inventory'],true,true,true);
            // Preserve exact replay of an earlier release's committed receiving request.
            $legacy=$this->db->one('SELECT p.* FROM purchases p LEFT JOIN purchase_receiving_details d ON d.purchase_id=p.id WHERE p.submission_key=? AND d.id IS NULL',[$key]);
            if($legacy){
                $legacyCost=$legacy['unit_cost']===null?null:(int)$legacy['unit_cost'];
                Problem::require($supplierName===''&&$image===null&&(int)$legacy['inventory_id']===$id&&(int)$legacy['quantity']===$quantity&&$legacy['reference']===$reference&&(int)($legacy['supplier_id']??0)===(int)($supplier??0)&&$legacy['purchase_date']===$date&&$legacyCost===$cost&&(int)$legacy['recorded_by']===(int)$actor['id'],'IDEMPOTENCY_CONFLICT','Submission key already has different receipt data.',409);
                return ['id'=>(int)$legacy['id'],'internal_reference'=>$legacy['reference'],'replayed'=>true,'has_image'=>false];
            }
            // A keyed reservation is held until commit. Same-key retries on different items
            // also serialize, rather than relying only on the inventory row lock.
            $insert=$this->db->driver->dialect()==='mysql'
                ?'INSERT INTO purchase_receiving_details(submission_key,request_hash,internal_reference,supplier_reference,created_by,created_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE submission_key=submission_key'
                :'INSERT OR IGNORE INTO purchase_receiving_details(submission_key,request_hash,internal_reference,supplier_reference,created_by,created_at) VALUES (?,?,?,?,?,?)';
            $this->db->run($insert,[$key,$requestHash,$internal,$reference,$actor['id'],$this->clock->now()]);
            $details=$this->db->lock('SELECT * FROM purchase_receiving_details WHERE submission_key=?',[$key]);
            Problem::require($details!==null&&hash_equals($details['request_hash'],$requestHash),'IDEMPOTENCY_CONFLICT','This receiving submission already has different data. Reload its saved record.',409);
            if($details['purchase_id']!==null)return ['id'=>(int)$details['purchase_id'],'internal_reference'=>$details['internal_reference'],'replayed'=>true,'has_image'=>$image!==null];
            $vendor=null;$createdSupplier=false;
            if($supplierName!==''){
                $vendor=$this->resolveSupplierName($supplierName);$supplier=$vendor['id'];$createdSupplier=$vendor['created'];
            }elseif($supplier!==null){
                $vendor=$this->db->record('suppliers',$supplier);
                Problem::require($vendor['status']==='active','SUPPLIER','Select an active supplier.');
            }
            $r=$this->db->record('inventory_items',$id,true);
            Problem::require($r['status']==='active','INVENTORY','Item is inactive.');
            self::validateUnitQuantity($r,$quantity);
            if($reference!=='')Problem::require(!$this->db->one('SELECT id FROM purchases WHERE inventory_id=? AND reference=? AND COALESCE(supplier_id,0)=?',[$id,$reference,$supplier??0]),'DUPLICATE_RECEIPT','This supplier receipt number already documents this inventory item.',409);
            if($image!==null)Problem::require(!$this->db->one('SELECT x.id FROM purchase_receipt_images x JOIN purchases p ON p.id=x.purchase_id WHERE p.inventory_id=? AND COALESCE(p.supplier_id,0)=? AND x.sha256=?',[$id,$supplier??0,$image['sha256']]),'DUPLICATE_RECEIPT_IMAGE','This receipt photo already documents this inventory item. Review receiving history before adding it again.',409);
            $purchase=$this->db->insert('purchases',['inventory_id'=>$id,'supplier_id'=>$supplier,'quantity'=>$quantity,'unit_cost'=>$cost,'purchase_date'=>$date,'reference'=>$reference!==''?$reference:$internal,'submission_key'=>$key,'recorded_by'=>$actor['id'],'created_at'=>$this->clock->now()]);
            $this->db->update('purchase_receiving_details',(int)$details['id'],['purchase_id'=>$purchase,'supplier_name_snapshot'=>$vendor['name']??'']);
            if($image!==null)$this->db->insert('purchase_receipt_images',['purchase_id'=>$purchase,...$image,'uploaded_by'=>$actor['id'],'created_at'=>$this->clock->now()]);
            $this->movement($actor,$id,$quantity,'purchase','purchase:'.$purchase,$internal,[...$lotDetails,'purchase_id'=>$purchase,'received_on'=>$date,'unit_cost'=>$cost]);
            if($createdSupplier)$this->audit->record((int)$actor['id'],'supplier.created','supplier:'.$supplier);
            $this->audit->record((int)$actor['id'],'inventory.received','purchase:'.$purchase,['inventory_id'=>$id,'quantity_q4'=>$quantity,'supplier_id'=>$supplier,'internal_reference'=>$internal,'receipt_image_sha256'=>$image['sha256']??null]);
            return ['id'=>$purchase,'internal_reference'=>$internal,'supplier_id'=>$supplier,'has_image'=>$image!==null,'message'=>'Stock received and supporting details saved.'];
        });
    }
    /** The HTTP handler emits these bytes only after the normal owner/employee session check. */
    public function receiptImage(array $actor,int $purchaseId):array {
        $this->gate->check($actor,['owner','lead','inventory','inventory_viewer'],false,false,true);
        $row=$this->db->one('SELECT x.* FROM purchase_receipt_images x JOIN purchases p ON p.id=x.purchase_id WHERE p.id=?',[$purchaseId]);
        Problem::require($row!==null,'NOT_FOUND','No supplier receipt photo is attached to this receiving record.',404);
        $bytes=base64_decode($row['content_base64'],true);
        Problem::require($bytes!==false&&strlen($bytes)===(int)$row['byte_size']&&hash_equals($row['sha256'],hash('sha256',$bytes)),'RECEIPT_IMAGE_INTEGRITY','The saved receipt photo failed its integrity check.',500);
        return ['bytes'=>$bytes,'mime_type'=>$row['mime_type'],'file_name'=>'supplier-receipt-'.$purchaseId.'.'.StockReceiptImages::extension($row['mime_type']),'byte_size'=>(int)$row['byte_size'],'sha256'=>$row['sha256']];
    }
    /** Routine issue to the kitchen or observed waste; never a sale-derived estimate. */
    public function useStock(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['inventory_id','version','quantity','kind','reason','submission_key','lot_id']);
        $id=Input::id($data['inventory_id']??0);$version=Input::integer($data['version']??0,1);
        $quantity=Decimal::parse($data['quantity']??'',4);Problem::require($quantity>0,'QUANTITY','Enter the positive quantity actually used or wasted.');
        $kind=Input::choice($data['kind']??'',['usage','waste']);$reason=Input::text($data['reason']??'',255);
        $key=Input::key($data['submission_key']??'');
        $lot=empty($data['lot_id'])?null:Input::id($data['lot_id']);
        $hash=hash('sha256',Crypto::canonical(['inventory_id'=>$id,'version'=>$version,'quantity'=>$quantity,'kind'=>$kind,'reason'=>$reason,'actor_id'=>(int)$actor['id'],...($lot!==null?['lot_id'=>$lot]:[])]));
        return $this->db->transaction(function()use($actor,$id,$version,$quantity,$kind,$reason,$key,$hash,$lot){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            // Lock the physical balance before the reservation's foreign-key
            // check, avoiding shared-to-exclusive upgrades on concurrent withdrawals.
            // The unique key still rejects reuse across different inventory items.
            $item=$this->db->record('inventory_items',$id,true);
            $sql=$this->db->driver->dialect()==='mysql'
                ?'INSERT INTO inventory_usage_entries(inventory_id,inventory_version,submission_key,request_hash,kind,quantity,reason,recorded_by,created_at) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE submission_key=submission_key'
                :'INSERT OR IGNORE INTO inventory_usage_entries(inventory_id,inventory_version,submission_key,request_hash,kind,quantity,reason,recorded_by,created_at) VALUES (?,?,?,?,?,?,?,?,?)';
            $this->db->run($sql,[$id,$version,$key,$hash,$kind,$quantity,$reason,$actor['id'],$this->clock->now()]);
            $entry=$this->db->lock('SELECT * FROM inventory_usage_entries WHERE submission_key=?',[$key]);
            Problem::require($entry!==null&&hash_equals($entry['request_hash'],$hash),'IDEMPOTENCY_CONFLICT','This stock-use submission already contains different data. Review its saved entry.',409);
            if($entry['balance_after']!==null)return ['id'=>(int)$entry['id'],'inventory_id'=>$id,'quantity'=>$quantity,'kind'=>$kind,'balance_after'=>(int)$entry['balance_after'],'version'=>(int)$entry['result_version'],'replayed'=>true,'message'=>'The original stock movement is already recorded.'];
            Input::version($item,$version);
            Problem::require($item['status']==='active','INVENTORY','Select an active stock item.');
            self::validateUnitQuantity($item,$quantity);
            $this->movement($actor,$id,-$quantity,$kind,'manual-stock:'.$entry['id'],$reason,['lot_id'=>$lot]);
            $updated=$this->db->record('inventory_items',$id);
            $this->db->update('inventory_usage_entries',(int)$entry['id'],['balance_after'=>$updated['current_stock'],'result_version'=>$updated['record_version']]);
            $this->audit->record((int)$actor['id'],'inventory.'.$kind,'stock-use:'.$entry['id'],['inventory_id'=>$id,'quantity_q4'=>$quantity,'reason'=>$reason]);
            return ['id'=>(int)$entry['id'],'inventory_id'=>$id,'quantity'=>$quantity,'kind'=>$kind,'balance_after'=>(int)$updated['current_stock'],'version'=>(int)$updated['record_version'],'replayed'=>false,'message'=>$kind==='waste'?'Observed waste recorded.':'Actual stock use recorded.'];
        });
    }
    /** A physical observation never silently rewrites stock or its movement ledger. */
    public function count(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        Input::exactKeys($data,['inventory_id','version','counted_quantity','notes','submission_key']);
        $id=Input::id($data['inventory_id']??0);
        $version=Input::integer($data['version']??0,1);
        $quantity=Decimal::parse($data['counted_quantity']??'',4);
        $notes=Input::text($data['notes']??'',255,false);
        $key=Input::key($data['submission_key']??'');
        return $this->db->transaction(function()use($actor,$id,$version,$quantity,$notes,$key){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            $item=$this->db->record('inventory_items',$id,true);
            $old=$this->db->one('SELECT * FROM inventory_counts WHERE submission_key=?',[$key]);
            if($old){
                Problem::require((int)$old['inventory_id']===$id&&(int)$old['inventory_version']===$version&&(int)$old['counted_stock']===$quantity&&$old['notes']===$notes&&(int)$old['recorded_by']===(int)$actor['id'],'IDEMPOTENCY_CONFLICT','This count submission key has different data.',409);
                return ['id'=>(int)$old['id'],'variance_q4'=>(int)$old['variance'],'replayed'=>true];
            }
            Input::version($item,$version);
            Problem::require($item['status']==='active','INVENTORY','Select an active stock item.');
            self::validateUnitQuantity($item,$quantity);
            $variance=$quantity-(int)$item['current_stock'];
            $count=$this->db->insert('inventory_counts',['inventory_id'=>$id,'inventory_version'=>$version,'expected_stock'=>$item['current_stock'],'counted_stock'=>$quantity,'variance'=>$variance,'notes'=>$notes,'submission_key'=>$key,'recorded_by'=>$actor['id'],'counted_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'inventory.counted','count:'.$count,['inventory_id'=>$id,'counted_q4'=>$quantity,'variance_q4'=>$variance]);
            return ['id'=>$count,'variance_q4'=>$variance,'message'=>$variance===0?'Physical count recorded; stock matches.':'Physical count recorded. An owner or another Lead Operator can review and apply the correction.'];
        });
    }
    public function saveLot(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead','inventory'],false,false,true);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['owner','lead','inventory'],false,true,true);
            return $this->lots->save($actor,$data);
        });
    }
    /** Review the observation before posting its exact variance, using the same preserved stock ledger. */
    public function applyCount(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead'],false,false,true);
        Input::exactKeys($data,['id','version','reason','lot_id','lot_code','expires_on','no_expiry']);
        $id=Input::id($data['id']??0);$reason=Input::text($data['reason']??'',255);
        return $this->db->transaction(function()use($actor,$data,$id,$reason){
            $current=$this->gate->check($actor,['owner','lead'],false,true,true);
            $count=$this->db->record('inventory_counts',$id);
            $item=$this->db->record('inventory_items',(int)$count['inventory_id'],true);
            $review=$this->db->one('SELECT * FROM inventory_count_reviews WHERE count_id=?',[$id]);
            if($review){
                Problem::require((int)$review['reviewed_by']===(int)$actor['id']&&$review['reason']===$reason,'COUNT_REVIEWED','This count was already reviewed. Open its saved result.',409);
                return ['id'=>(int)$review['id'],'replayed'=>true,'message'=>'The count correction is already recorded.'];
            }
            Problem::require(($current['role']??'')==='owner'||(int)$count['recorded_by']!==(int)$actor['id'],'INDEPENDENT_REVIEW','Ask an owner or another Lead Operator to review your count.',403);
            Input::version($item,$data['version']??0);
            Problem::require((int)$item['record_version']===(int)$count['inventory_version']&&(int)$item['current_stock']===(int)$count['expected_stock'],'COUNT_STALE','Stock or batch details changed after this count. Record a new count before correcting the balance.',409);
            $delta=(int)$count['variance'];$transaction=null;
            if($delta!==0)$transaction=$this->movement($actor,(int)$item['id'],$delta,'adjustment','count-correction:'.$id,$reason,array_intersect_key($data,array_flip(['lot_id','lot_code','expires_on','no_expiry'])));
            $reviewId=$this->db->insert('inventory_count_reviews',['count_id'=>$id,'transaction_id'=>$transaction,'reviewed_by'=>$actor['id'],'reviewed_at'=>$this->clock->now(),'reason'=>$reason]);
            $this->audit->record((int)$actor['id'],'inventory.count_applied','count:'.$id,['inventory_id'=>$item['id'],'counted_by'=>$count['recorded_by'],'variance_q4'=>$delta,'reason'=>$reason]);
            return ['id'=>$reviewId,'replayed'=>false,'message'=>$delta===0?'Matching count reviewed.':'Count reviewed and stock corrected.'];
        });
    }
    /** Called inside the caller's transaction. No inner commits and no browser-supplied recipe values. */
    public function consume(array $actor,array $requirements,string $source,string $type):void{
        ksort($requirements,SORT_NUMERIC);
        foreach($requirements as $id=>$quantity){
            Problem::require(is_int($quantity)&&$quantity>0,'STOCK','Invalid recipe quantity.');
            $this->movement($actor,(int)$id,-$quantity,$type,$source.':'.$id);
        }
    }
    private function movement(array $actor,int $id,int $delta,string $type,string $key,string $remarks='',array $lotDetails=[]):int{
        Problem::require($this->db->inTransaction(),'TRANSACTION','Stock update requires a transaction.',500);
        $item=$this->db->record('inventory_items',$id,true);
        $exists=$this->db->one('SELECT * FROM inventory_transactions WHERE source_key=?',[$key]);
        if($exists){
            Problem::require((int)$exists['inventory_id']===$id&&(int)$exists['quantity_delta']===$delta,'STOCK_REPLAY','Stock source key has different data.',409);
            return (int)$exists['id'];
        }
        Problem::require($item['status']==='active','INVENTORY','A required stock item is inactive.');
        self::validateUnitQuantity($item,$delta);
        $next=(int)$item['current_stock']+$delta;
        Problem::require($next>=0,'INSUFFICIENT_STOCK','Insufficient '.$item['name'].' stock.',409);
        Problem::require($delta!==0&&abs($next)<=1000000000000,'STOCK','Invalid stock movement.');
        $this->lots->ensureLegacy($actor,$item);
        $this->db->update('inventory_items',$id,['current_stock'=>$next,'record_version'=>(int)$item['record_version']+1,'updated_at'=>$this->clock->now()]);
        $transaction=$this->db->insert('inventory_transactions',['inventory_id'=>$id,'type'=>$type,'quantity'=>abs($delta),'quantity_delta'=>$delta,'balance_after'=>$next,'source_key'=>$key,'recorded_by'=>$actor['id'],'remarks'=>$remarks,'created_at'=>$this->clock->now()]);
        $this->lots->movement($actor,$item,$delta,$transaction,$type,$lotDetails,$remarks);
        return $transaction;
    }
    public function adjust(array $actor,array $data):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $id=Input::id($data['id']??0);
        $version=Input::integer($data['version']??0,1);
        $payload=['delta'=>(string)($data['delta']??''),'type'=>Input::choice($data['type']??'',['adjustment','waste'])];
        $delta=Decimal::parse($payload['delta'],4,true);
        Problem::require($delta!==0&&($payload['type']!=='waste'||$delta<0),'STOCK','Use a nonzero adjustment or a negative waste quantity.');
        return $this->db->transaction(function()use($actor,$id,$version,$payload,$delta,$data){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $p=$this->governance->consume($actor,Input::id($data['approval_id']??0),'inventory.adjust',$id,$version,$payload);
            $item=$this->db->record('inventory_items',$id,true);
            Input::version($item,$version);
            $this->movement($actor,$id,$delta,$payload['type'],'approval:'.$p['id'],$p['reason']);
            $this->audit->record((int)$actor['id'],'inventory.adjusted','inventory:'.$id,['delta_q4'=>$delta,'approval_id'=>$p['id']]);
            return ['message'=>'Approved stock adjustment saved.'];
        });
    }
    public function recipe(string $kind,int $id,int $units):array{
        Problem::require(in_array($kind,['menu','flavor'],true),'STOCK','Invalid source kind.');
        $col=$kind==='menu'?'menu_item_id':'flavor_id';
        $rows=$this->db->rows("SELECT * FROM stock_mappings WHERE $col=? AND status='active' ORDER BY inventory_id",[$id]);
        Problem::require($rows!==[],'RECIPE_REQUIRED','Configure stock mappings before consuming this item.',409);
        $req=[];
        foreach($rows as $r){
            $qty=(int)$r['quantity_per_unit']*$units;
            Problem::require($qty>0&&$qty<=1000000000000,'STOCK','Stock conversion out of range.');
            $req[(int)$r['inventory_id']]=($req[(int)$r['inventory_id']]??0)+$qty;
        }
        return $req;
    }
    /** A flavored basket's wing base is shared with its per-piece flavor recipe, not added twice. */
    public function recipeForOrderLine(array $line):array {
        $base=$this->recipe('menu',(int)$line['menu_item_id'],(int)$line['quantity']);
        $snapshot=MenuOptions::snapshot($this->db,(int)$line['id']);
        if(empty($snapshot['flavor_id']))return $base;
        $units=(int)$line['quantity'];
        if(($snapshot['flavor_family']??null)==='wing'){
            Problem::require((int)($snapshot['wing_pieces']??0)>0,'RECIPE_REQUIRED','Confirm the wing piece count for this flavored menu item.',409);
            $units*=(int)$snapshot['wing_pieces'];
        }
        $flavor=$this->recipe('flavor',(int)$snapshot['flavor_id'],$units);
        foreach($flavor as $id=>$quantity){
            if(isset($base[$id]))Problem::require($base[$id]===$quantity,'RECIPE_OVERLAP','Menu and flavor mappings disagree for a shared ingredient. Review the recipe; the system will not guess or double-deduct it.',409);
            else $base[$id]=$quantity;
        }
        return $base;
    }
    public static function validateUnitQuantity(array $item,int $quantity):void {
        if(in_array($item['unit'],['piece','unit','portion','bottle'],true))Problem::require($quantity%10000===0,'WHOLE_STOCK_UNIT','Use a whole number for counted '.$item['unit'].' stock. Do not invent fractional pieces.');
    }
    /** A side portion is never inferred from a price, package or participant count. */
    public function serviceRecipe(string $kind,int $quantity,bool $required=true,?int $flavorId=null):?array {
        Input::choice($kind,['rice','drinks','fries']);
        Problem::require($flavorId===null||$kind==='fries','FLAVOR_FAMILY','Only fries portions accept a flavor addition.');
        Problem::require($quantity>0&&$quantity<=1000,'QUANTITY','Use a valid whole portion count.');
        $p=$this->db->inTransaction()?$this->db->lock('SELECT * FROM service_portions WHERE service_kind=?',[$kind]):$this->db->one('SELECT * FROM service_portions WHERE service_kind=?',[$kind]);
        $currentRead=$this->db->inTransaction()&&$this->db->driver->dialect()==='mysql'?' FOR UPDATE':'';
        $rows=$p?$this->db->rows("SELECT m.*,i.name,i.unit,i.status AS inventory_status FROM service_stock_mappings m JOIN inventory_items i ON i.id=m.inventory_id WHERE m.portion_id=? AND m.status='active' ORDER BY m.inventory_id".$currentRead,[$p['id']]):[];
        $ready=$p&&$p['status']==='confirmed'&&$p['portion_label']!==''&&$rows!==[];
        if(!$ready){if(!$required)return null;throw new Problem('PORTION_REQUIRED','A Business Owner must confirm the '.$kind.' portion label and actual stock recipe in Catalog before preparation. No serving size or ingredient ratio is supplied by default.',409);}
        $requirements=[];
        foreach($rows as $r){
            Problem::require($r['inventory_status']==='active','INVENTORY','A confirmed side-portion ingredient is inactive.',409);
            $qty=(int)$r['quantity_per_portion']*$quantity;Problem::require($qty>0&&$qty<=1000000000000,'STOCK','Side-portion stock quantity is outside the supported range.');
            self::validateUnitQuantity($r,$qty);$requirements[(int)$r['inventory_id']]=$qty;
        }
        $snapshot=['portion_id'=>(int)$p['id'],'portion_version'=>(int)$p['record_version'],'portion_label'=>$p['portion_label'],'recipe_notes'=>$p['recipe_notes'],'service_kind'=>$kind,'quantity'=>$quantity];
        if($flavorId!==null){
            $profile=$this->db->one('SELECT family FROM flavor_profiles WHERE flavor_id=?',[$flavorId]);
            Problem::require(($profile['family']??null)==='fries','FLAVOR_FAMILY','A fries portion must use its saved fries flavor.');
            // Shared portion ingredients are the base. Selected-flavor mappings are
            // explicitly measured additions per portion, never another inferred base.
            $additions=[];
            $flavorRows=$this->db->rows("SELECT m.*,i.name,i.unit,i.status AS inventory_status FROM stock_mappings m JOIN inventory_items i ON i.id=m.inventory_id WHERE m.flavor_id=? AND m.status='active' ORDER BY m.inventory_id".$currentRead,[$flavorId]);
            foreach($flavorRows as $r){
                Problem::require($r['inventory_status']==='active','INVENTORY','A configured fries flavor ingredient is inactive.',409);
                $qty=(int)$r['quantity_per_unit']*$quantity;Problem::require($qty>0&&$qty<=1000000000000,'STOCK','Fries flavor stock quantity is outside the supported range.');
                self::validateUnitQuantity($r,$qty);$additions[(int)$r['inventory_id']]=($additions[(int)$r['inventory_id']]??0)+$qty;
            }
            $snapshot+=['flavor_id'=>$flavorId,'base_requirements'=>$requirements,'flavor_requirements'=>$additions];
            foreach($additions as $id=>$qty){$requirements[$id]=($requirements[$id]??0)+$qty;Problem::require($requirements[$id]<=1000000000000,'STOCK','Combined fries stock quantity is outside the supported range.');}
        }
        ksort($requirements,SORT_NUMERIC);
        return [...$snapshot,'requirements'=>$requirements];
    }
    public function reconcile(array $actor):array{
        $this->gate->check($actor,['owner','lead','inventory','inventory_viewer'],false,false,true);
        return $this->db->rows('SELECT i.id,i.name,i.current_stock,COALESCE(SUM(t.quantity_delta),0) AS ledger_stock FROM inventory_items i LEFT JOIN inventory_transactions t ON t.inventory_id=i.id GROUP BY i.id,i.name,i.current_stock HAVING i.current_stock<>COALESCE(SUM(t.quantity_delta),0)');
    }
}
