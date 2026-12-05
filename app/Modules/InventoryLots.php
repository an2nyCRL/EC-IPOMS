<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Database,Clock,Input,Problem,Audit};

/** Batch balances accompany the existing stock ledger; they never infer a recipe or an expiry date. */
final class InventoryLots {
    public function __construct(private Database $db,private Clock $clock,private Audit $audit) {}

    public function controls(int $id):array {
        return $this->db->one('SELECT * FROM inventory_controls WHERE inventory_id=?',[$id])
            ?? ['expiry_mode'=>'unreviewed','target_stock'=>0,'preferred_supplier_id'=>null,'lead_time_days'=>0];
    }

    public function expiry(array $data,array $controls,bool $receiving=true):array {
        $date=($data['expires_on']??'')===''||($data['expires_on']??null)===null?null:Input::date($data['expires_on']);
        $none=($data['no_expiry']??false)===true||($data['no_expiry']??'')==='1'||($data['no_expiry']??0)===1;
        Problem::require(!($date!==null&&$none),'EXPIRY','Enter an expiry date or mark this batch as having no expiry, not both.');
        if(($controls['expiry_mode']??'unreviewed')==='required')Problem::require($date!==null&&!$none,'EXPIRY_REQUIRED','Enter the expiry date printed on this batch. This item requires expiry tracking.');
        if(($controls['expiry_mode']??'')==='none')Problem::require($date===null,'EXPIRY','This item is set to no expiry. Edit the item first if its batches need dates.');
        if($receiving&&$date!==null)Problem::require($date>=$this->clock->date(),'EXPIRED_RECEIPT','Do not receive an expired batch as available stock. Return it to the supplier.');
        return ['expiry_status'=>$date!==null?'dated':($none||($controls['expiry_mode']??'')==='none'?'none':'unknown'),'expires_on'=>$date];
    }

    /** Requires the inventory item row lock. A preserved balance becomes explicitly unverified, never a fake receipt. */
    public function ensureLegacy(array $actor,array $item):void {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Batch allocation requires a transaction.',500);
        $allocated=(int)$this->db->one('SELECT COALESCE(SUM(quantity_remaining),0) AS n FROM inventory_lots WHERE inventory_id=?',[$item['id']])['n'];
        $unallocated=(int)$item['current_stock']-$allocated;
        Problem::require($unallocated>=0,'LOT_BALANCE','The batch balances exceed the stock ledger. Review the stock records before continuing.',409);
        if($unallocated===0)return;
        $source='legacy-balance:'.$item['id'].':'.$item['record_version'];
        $lot=$this->create($actor,(int)$item['id'],$unallocated,[
            'source_key'=>$source,'lot_code'=>'Unverified opening balance','origin'=>'legacy','expiry_status'=>'unknown','expires_on'=>null,'received_on'=>null,'unit_cost'=>null
        ],null,'Existing stock allocated for batch review; receipt and expiry unknown.');
        $this->audit->record((int)$actor['id'],'inventory.legacy_batch_recorded','lot:'.$lot,['inventory_id'=>$item['id'],'quantity_q4'=>$unallocated,'stock_unchanged'=>true]);
    }

    private function create(array $actor,int $inventory,int $quantity,array $data,?int $transaction,string $reason=''):int {
        $id=$this->db->insert('inventory_lots',[
            'inventory_id'=>$inventory,'purchase_id'=>$data['purchase_id']??null,'source_key'=>$data['source_key'],
            'lot_code'=>$data['lot_code']??'','origin'=>$data['origin'],'expiry_status'=>$data['expiry_status'],'expires_on'=>$data['expires_on'],
            'received_on'=>$data['received_on']??null,'quantity_added'=>$quantity,'quantity_remaining'=>$quantity,'unit_cost'=>$data['unit_cost']??null,
            'created_by'=>$actor['id'],'created_at'=>$this->clock->now(),'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()
        ]);
        $this->db->insert('inventory_lot_movements',['lot_id'=>$id,'transaction_id'=>$transaction,'source_key'=>'batch-open:'.$id,'quantity_delta'=>$quantity,'balance_after'=>$quantity,'recorded_by'=>$actor['id'],'reason'=>$reason,'created_at'=>$this->clock->now()]);
        return $id;
    }

    /** Called once per committed inventory transaction while its inventory row is locked. */
    public function movement(array $actor,array $item,int $delta,int $transaction,string $type,array $details=[],string $reason=''):void {
        if($delta>0){
            $expiry=$this->expiry($details,$this->controls((int)$item['id']),$type==='purchase');
            $this->create($actor,(int)$item['id'],$delta,[
                'source_key'=>'stock-transaction:'.$transaction,'origin'=>$type==='purchase'?'receipt':'correction',
                'purchase_id'=>$details['purchase_id']??null,'lot_code'=>Input::text($details['lot_code']??'',100,false),
                'received_on'=>$details['received_on']??null,'unit_cost'=>$details['unit_cost']??null,...$expiry
            ],$transaction,$reason);
            return;
        }
        $wanted=abs($delta);$controls=$this->controls((int)$item['id']);
        $where='inventory_id=? AND quantity_remaining>0';$params=[$item['id']];
        if(!empty($details['lot_id'])){$where.=' AND id=?';$params[]=Input::id($details['lot_id']);}
        $usable=!in_array($type,['waste','adjustment'],true);
        if($usable){
            $where.=" AND expiry_status<>'unknown' AND (expires_on IS NULL OR expires_on>=?)";$params[]=$this->clock->date();
            if($controls['expiry_mode']==='required')$where.=" AND expiry_status='dated'";
        }
        $suffix=$this->db->driver->dialect()==='mysql'?' FOR UPDATE':'';
        $lots=$this->db->rows('SELECT * FROM inventory_lots WHERE '.$where.' ORDER BY CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END,expires_on,CASE WHEN received_on IS NULL THEN 1 ELSE 0 END,received_on,id'.$suffix,$params);
        $available=array_sum(array_map(static fn($l)=>(int)$l['quantity_remaining'],$lots));
        Problem::require($available>=$wanted,'INSUFFICIENT_USABLE_STOCK',$usable?'Not enough usable '.$item['name'].'. Review expired or unverified batches; record discarded stock as waste.':'The selected batch does not contain enough stock for this movement.',409);
        foreach($lots as $lot){
            if($wanted===0)break;
            $used=min($wanted,(int)$lot['quantity_remaining']);$next=(int)$lot['quantity_remaining']-$used;
            $this->db->update('inventory_lots',(int)$lot['id'],['quantity_remaining'=>$next,'record_version'=>(int)$lot['record_version']+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
            $this->db->insert('inventory_lot_movements',['lot_id'=>$lot['id'],'transaction_id'=>$transaction,'source_key'=>'stock-transaction:'.$transaction.':batch:'.$lot['id'],'quantity_delta'=>-$used,'balance_after'=>$next,'recorded_by'=>$actor['id'],'reason'=>$reason,'created_at'=>$this->clock->now()]);
            $wanted-=$used;
        }
    }

    /** Classify actual existing stock, or split one balance into batches without changing stock totals. */
    public function save(array $actor,array $data):array {
        Input::exactKeys($data,['id','version','inventory_id','inventory_version','lot_code','expires_on','no_expiry','quantity','reason']);
        $inventory=Input::id($data['inventory_id']??0);$item=$this->db->record('inventory_items',$inventory,true);
        Input::version($item,$data['inventory_version']??0);
        Problem::require($item['status']==='active','INVENTORY','Restore the item before changing its batch information.');
        $reason=Input::text($data['reason']??'',255);$code=Input::text($data['lot_code']??'',100);
        $this->ensureLegacy($actor,$item);
        if(empty($data['id'])){
            $lot=$this->db->lock("SELECT * FROM inventory_lots WHERE inventory_id=? AND origin='legacy' AND expiry_status='unknown' AND quantity_remaining>0 ORDER BY id LIMIT 1",[$inventory]);
            Problem::require($lot!==null,'LOT','There is no unverified opening balance to classify. Receive actual new stock separately.',409);
        }else{
            $lot=$this->db->record('inventory_lots',Input::id($data['id']),true);
            Problem::require((int)$lot['inventory_id']===$inventory,'LOT','This batch belongs to another item.');
            Input::version($lot,$data['version']??0);
        }
        Problem::require((int)$lot['quantity_remaining']>0,'LOT','An empty batch retains its historical details.');
        $expiry=$this->expiry($data,$this->controls($inventory),false);
        Problem::require($expiry['expiry_status']!=='unknown','EXPIRY','Record the observed expiry date or explicitly choose no expiry.');
        $quantity=($data['quantity']??'')===''?(int)$lot['quantity_remaining']:\Eclissi\Core\Decimal::parse($data['quantity'],4);
        Inventory::validateUnitQuantity($item,$quantity);
        Problem::require($quantity>0&&$quantity<=(int)$lot['quantity_remaining'],'QUANTITY','Enter a positive quantity no greater than the remaining batch stock.');
        if($quantity<(int)$lot['quantity_remaining']){
            $next=(int)$lot['quantity_remaining']-$quantity;
            $this->db->update('inventory_lots',(int)$lot['id'],['quantity_remaining'=>$next,'record_version'=>(int)$lot['record_version']+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
            $id=$this->create($actor,$inventory,$quantity,['source_key'=>'batch-split:'.$lot['id'].':'.$lot['record_version'],'lot_code'=>$code,'origin'=>'split','received_on'=>$lot['received_on'],'unit_cost'=>$lot['unit_cost'],...$expiry],null,$reason);
            $this->db->insert('inventory_lot_movements',['lot_id'=>$lot['id'],'transaction_id'=>null,'source_key'=>'batch-split-out:'.$id,'quantity_delta'=>-$quantity,'balance_after'=>$next,'recorded_by'=>$actor['id'],'reason'=>$reason,'created_at'=>$this->clock->now()]);
        }else{
            $id=(int)$lot['id'];
            $this->db->update('inventory_lots',$id,['lot_code'=>$code,...$expiry,'record_version'=>(int)$lot['record_version']+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
        }
        $this->db->update('inventory_items',$inventory,['record_version'=>(int)$item['record_version']+1,'updated_at'=>$this->clock->now()]);
        $this->audit->record((int)$actor['id'],'inventory.batch_reviewed','lot:'.$id,['inventory_id'=>$inventory,'source_lot_id'=>$lot['id'],'quantity_q4'=>$quantity,'before_expiry'=>$lot['expires_on'],'expiry'=>$expiry,'reason'=>$reason,'stock_unchanged'=>true]);
        return ['id'=>$id,'message'=>'Batch details saved. Total stock is unchanged.'];
    }

    public function summaries():array {
        $summary=[];$today=$this->clock->date();
        // Expiry labels are calendar dates in Manila, including before 08:00
        // when the UTC calendar is still on the preceding date.
        $soon=(new \DateTimeImmutable($today,new \DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d');
        foreach($this->db->rows('SELECT inventory_id,expiry_status,expires_on,quantity_remaining,unit_cost FROM inventory_lots WHERE quantity_remaining>0')as $lot){
            $id=(int)$lot['inventory_id'];$summary[$id]??=['allocated_stock'=>0,'expired_stock'=>0,'unknown_expiry_stock'=>0,'undated_stock'=>0,'expiring_stock'=>0,'next_expiry'=>null,'known_value'=>0,'uncosted_stock'=>0];
            $quantity=(int)$lot['quantity_remaining'];$s=&$summary[$id];$s['allocated_stock']+=$quantity;
            if($lot['expiry_status']==='unknown')$s['unknown_expiry_stock']+=$quantity;
            if($lot['expiry_status']!=='dated')$s['undated_stock']+=$quantity;
            if($lot['expires_on']!==null){
                if($lot['expires_on']<$today)$s['expired_stock']+=$quantity;
                else{if($lot['expires_on']<=$soon)$s['expiring_stock']+=$quantity;$s['next_expiry']=$s['next_expiry']===null?$lot['expires_on']:min($s['next_expiry'],$lot['expires_on']);}
            }
            if($lot['unit_cost']===null)$s['uncosted_stock']+=$quantity;
            else $s['known_value']+=\Eclissi\Core\Decimal::divide($quantity*(int)$lot['unit_cost'],10000);
            unset($s);
        }
        return $summary;
    }
}
