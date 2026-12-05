<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Database,Clock,Input,Problem,Audit,Crypto,Decimal,Page};
use Eclissi\Security\Gate;

/** A local purchasing register. Marking an order placed records staff confirmation; it sends no supplier messages. */
final class InventoryPurchasing {
    private const READ=['owner','lead','inventory','inventory_viewer'];
    private const WRITE=['owner','lead','inventory'];
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Audit $audit,private Inventory $inventory) {}

    public function list(array $actor,array $filters=[]):array {
        $this->gate->check($actor,self::READ,false,false,true);
        $where='';$params=[];
        if(!empty($filters['id'])){$where='p.id=?';$params[]=Input::id($filters['id']);}
        elseif(!empty($filters['status'])){
            if($filters['status']==='open')$where="p.status IN ('draft','submitted','approved','ordered','partially_received')";
            else{$where='p.status=?';$params[]=Input::choice($filters['status'],['draft','submitted','approved','ordered','partially_received','received','rejected','cancelled']);}
        }
        $page=Page::query($this->db,'p.*,s.name AS current_supplier_name,u.full_name AS requested_by_name,v.full_name AS reviewed_by_name,o.full_name AS ordered_by_name',
            'FROM inventory_purchase_orders p JOIN suppliers s ON s.id=p.supplier_id JOIN staff u ON u.id=p.requested_by LEFT JOIN staff v ON v.id=p.reviewed_by LEFT JOIN staff o ON o.id=p.ordered_by',$where,$params,'p.id DESC',$filters);
        foreach($page['items']as &$order){
            $order['lines']=$this->db->rows('SELECT l.*,i.status AS item_status FROM inventory_purchase_order_lines l JOIN inventory_items i ON i.id=l.inventory_id WHERE l.purchase_order_id=? ORDER BY l.id',[$order['id']]);
            $order['estimated_total']=0;$order['received_value']=0;
            foreach($order['lines']as &$line){
                $line['remaining_quantity']=(int)$line['quantity_ordered']-(int)$line['quantity_received'];
                $line['line_total']=Decimal::divide((int)$line['quantity_ordered']*(int)$line['unit_cost'],10000);
                $order['estimated_total']+=$line['line_total'];$order['received_value']+=Decimal::divide((int)$line['quantity_received']*(int)$line['unit_cost'],10000);
            }unset($line);
            if(!empty($filters['id'])){
                $order['events']=$this->db->rows('SELECT e.*,s.full_name AS recorded_by_name FROM inventory_purchase_order_events e JOIN staff s ON s.id=e.recorded_by WHERE e.purchase_order_id=? ORDER BY e.id',[$order['id']]);
                $order['receipts']=$this->db->rows('SELECT r.id,r.supplier_reference,r.received_at,s.full_name AS received_by_name FROM inventory_po_receipts r JOIN staff s ON s.id=r.received_by WHERE r.purchase_order_id=? ORDER BY r.id',[$order['id']]);
            }
        }unset($order);
        return ['orders'=>$page['items'],'page'=>$page];
    }

    private function normalizedLines(mixed $value):array {
        Problem::require(is_array($value)&&array_is_list($value)&&count($value)>0&&count($value)<=100,'PO_LINES','Add between 1 and 100 items to the purchase order.');
        $lines=[];
        foreach($value as $raw){
            Problem::require(is_array($raw),'PO_LINES','Each purchase order line must contain an item, quantity and unit cost.');
            Input::exactKeys($raw,['inventory_id','quantity','unit_cost']);
            $id=Input::id($raw['inventory_id']??0);Problem::require(!isset($lines[$id]),'PO_DUPLICATE_ITEM','Combine duplicate items into a single purchase order line.');
            $quantity=Decimal::parse($raw['quantity']??'',4);$cost=Decimal::parse($raw['unit_cost']??'');
            Problem::require($quantity>0&&$quantity<=1000000000000,'QUANTITY','Enter a positive ordered quantity within the stock limit.');
            Problem::require($quantity<=intdiv(PHP_INT_MAX,max(1,$cost)),'COST_RANGE','The quantity and unit cost are too large to value safely.');
            $lines[$id]=['inventory_id'=>$id,'quantity_ordered'=>$quantity,'unit_cost'=>$cost];
        }
        ksort($lines,SORT_NUMERIC);return array_values($lines);
    }

    private function event(array $actor,int $id,string $action,string $note=''):void {
        $this->db->insert('inventory_purchase_order_events',['purchase_order_id'=>$id,'action'=>$action,'notes'=>$note,'recorded_by'=>$actor['id'],'created_at'=>$this->clock->now()]);
    }

    public function save(array $actor,array $data):array {
        $this->gate->check($actor,self::WRITE,false,false,true);
        Input::exactKeys($data,['id','version','supplier_id','expected_on','notes','lines','submission_key']);
        $id=empty($data['id'])?null:Input::id($data['id']);$supplier=Input::id($data['supplier_id']??0);
        $expected=empty($data['expected_on'])?null:Input::date($data['expected_on']);$notes=Input::text($data['notes']??'',500,false);
        $lines=$this->normalizedLines($data['lines']??null);$key=$id===null?Input::key($data['submission_key']??''):null;
        $hash=hash('sha256',Crypto::canonical(['supplier_id'=>$supplier,'expected_on'=>$expected,'notes'=>$notes,'lines'=>$lines,'requested_by'=>(int)$actor['id']]));
        return $this->db->transaction(function()use($actor,$data,$id,$supplier,$expected,$notes,$lines,$key,$hash){
            $user=$this->gate->check($actor,self::WRITE,false,true,true);
            $vendor=$this->db->record('suppliers',$supplier,true);Problem::require($vendor['status']==='active','SUPPLIER','Select an active supplier.');
            if($id===null){
                $old=$this->db->one('SELECT * FROM inventory_purchase_orders WHERE submission_key=?',[$key]);
                if($old){Problem::require(hash_equals($old['request_hash'],$hash),'IDEMPOTENCY_CONFLICT','This purchase order submission already has different data.',409);return ['id'=>(int)$old['id'],'reference'=>$old['reference'],'replayed'=>true];}
                $reference='PO-'.strtoupper(substr(hash('sha256',$key),0,12));
                $id=$this->db->insert('inventory_purchase_orders',['reference'=>$reference,'supplier_id'=>$supplier,'supplier_name_snapshot'=>$vendor['name'],'expected_on'=>$expected,'notes'=>$notes,'requested_by'=>$actor['id'],'requested_at'=>$this->clock->now(),'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now(),'submission_key'=>$key,'request_hash'=>$hash]);
            }else{
                $order=$this->db->record('inventory_purchase_orders',$id,true);Input::version($order,$data['version']??0);
                Problem::require(in_array($order['status'],['draft','rejected'],true),'PO_LOCKED','Only draft or rejected requests can be edited. Cancel the unreceived remainder and create a new request when an ordered quantity changes.',409);
                Problem::require(in_array($user['role'],['owner','lead'],true)||(int)$order['requested_by']===(int)$actor['id'],'PO_OWNER','Only the requester or a manager may edit this request.',403);
                $this->db->update('inventory_purchase_orders',$id,['supplier_id'=>$supplier,'supplier_name_snapshot'=>$vendor['name'],'expected_on'=>$expected,'notes'=>$notes,'status'=>'draft','submitted_at'=>null,'reviewed_by'=>null,'reviewed_at'=>null,'review_note'=>'','record_version'=>(int)$order['record_version']+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
                $this->db->run('DELETE FROM inventory_purchase_order_lines WHERE purchase_order_id=?',[$id]);$reference=$order['reference'];
            }
            $total=0;
            foreach($lines as $line){
                $item=$this->db->record('inventory_items',$line['inventory_id'],true);Problem::require($item['status']==='active','INVENTORY','An ordered item has been archived. Choose active items.');
                Inventory::validateUnitQuantity($item,$line['quantity_ordered']);
                $amount=Decimal::divide($line['quantity_ordered']*$line['unit_cost'],10000);Problem::require($amount<=1000000000000-$total,'COST_RANGE','The purchase order total exceeds the supported amount.');$total+=$amount;
                $this->db->insert('inventory_purchase_order_lines',['purchase_order_id'=>$id,'item_name_snapshot'=>$item['name'],'unit'=>$item['unit'],...$line]);
            }
            $this->event($actor,$id,'draft_saved',$notes);
            $this->audit->record((int)$actor['id'],'purchasing.draft_saved','purchase-order:'.$id,['reference'=>$reference,'supplier_id'=>$supplier,'lines'=>$lines,'estimated_total_centavos'=>$total]);
            return ['id'=>$id,'reference'=>$reference,'replayed'=>false,'message'=>'Purchase request saved as a draft.'];
        });
    }

    public function transition(array $actor,array $data):array {
        $this->gate->check($actor,self::WRITE,false,false,true);
        Input::exactKeys($data,['id','version','action','notes']);
        $id=Input::id($data['id']??0);$action=Input::choice($data['action']??'',['submit','approve','reject','order','cancel']);
        $note=Input::text($data['notes']??'',255,in_array($action,['reject','cancel'],true));
        return $this->db->transaction(function()use($actor,$data,$id,$action,$note){
            $user=$this->gate->check($actor,self::WRITE,false,true,true);$order=$this->db->record('inventory_purchase_orders',$id,true);Input::version($order,$data['version']??0);
            $manager=in_array($user['role'],['owner','lead'],true);$values=[];
            switch($action){
                case 'submit':
                    Problem::require($order['status']==='draft','PO_STATUS','Only a draft can be submitted.',409);
                    Problem::require($manager||(int)$order['requested_by']===(int)$actor['id'],'PO_OWNER','Only the requester or a manager may submit this request.',403);
                    Problem::require($this->db->record('suppliers',(int)$order['supplier_id'])['status']==='active','SUPPLIER','Restore the supplier or choose another supplier before submitting.');
                    $lines=$this->db->rows('SELECT l.id,i.status FROM inventory_purchase_order_lines l JOIN inventory_items i ON i.id=l.inventory_id WHERE l.purchase_order_id=?',[$id]);
                    Problem::require(count($lines)>0&&!array_filter($lines,static fn($l)=>$l['status']!=='active'),'PO_LINES','The request must contain active inventory items.');
                    $values=['status'=>'submitted','submitted_at'=>$this->clock->now()];break;
                case 'approve':
                case 'reject':
                    Problem::require($manager,'FORBIDDEN','An owner or Lead Operator must review purchase requests.',403);
                    Problem::require($order['status']==='submitted','PO_STATUS','Only submitted requests can be reviewed.',409);
                    Problem::require($user['role']==='owner'||(int)$order['requested_by']!==(int)$actor['id'],'INDEPENDENT_REVIEW','Ask an owner or another Lead Operator to review your request.',403);
                    $values=['status'=>$action==='approve'?'approved':'rejected','reviewed_by'=>$actor['id'],'reviewed_at'=>$this->clock->now(),'review_note'=>$note];break;
                case 'order':
                    Problem::require($order['status']==='approved','PO_STATUS','Approve the purchase request before marking it ordered.',409);
                    Problem::require($this->db->record('suppliers',(int)$order['supplier_id'])['status']==='active','SUPPLIER','This supplier is inactive.');
                    $values=['status'=>'ordered','ordered_by'=>$actor['id'],'ordered_at'=>$this->clock->now()];break;
                case 'cancel':
                    Problem::require(in_array($order['status'],['draft','submitted','approved','ordered','partially_received','rejected'],true),'PO_STATUS','This purchase order is already complete or cancelled.',409);
                    Problem::require($manager||(in_array($order['status'],['draft','submitted','rejected'],true)&&(int)$order['requested_by']===(int)$actor['id']),'FORBIDDEN','Ask an owner or Lead Operator to cancel an approved or ordered purchase.',403);
                    $values=['status'=>'cancelled','review_note'=>$note];break;
            }
            $this->db->update('inventory_purchase_orders',$id,[...$values,'record_version'=>(int)$order['record_version']+1,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
            $this->event($actor,$id,$action,$note);$this->audit->record((int)$actor['id'],'purchasing.'.$action,'purchase-order:'.$id,['from'=>$order['status'],'to'=>$values['status'],'reason'=>$note,'requested_by'=>$order['requested_by']]);
            return ['id'=>$id,'status'=>$values['status'],'version'=>(int)$order['record_version']+1,'message'=>match($action){'submit'=>'Purchase request submitted for review.','approve'=>'Purchase request approved.','reject'=>'Purchase request rejected.','order'=>'Purchase order marked as placed with the supplier.','cancel'=>'Unreceived quantities cancelled. Existing receipts are preserved.'}];
        });
    }

    public function receive(array $actor,array $data):array {
        $this->gate->check($actor,self::WRITE,false,false,true);
        Input::exactKeys($data,['id','version','submission_key','purchase_date','supplier_reference','lines']);
        $id=Input::id($data['id']??0);$key=Input::key($data['submission_key']??'');$date=Input::date($data['purchase_date']??$this->clock->date());
        Problem::require($date<=$this->clock->date(),'DATE','A receipt cannot be dated in the future.');$reference=Input::text($data['supplier_reference']??'',100,false);
        $input=$data['lines']??null;Problem::require(is_array($input)&&array_is_list($input)&&count($input)>0&&count($input)<=100,'PO_LINES','Select the items actually received.');$lines=[];
        foreach($input as $raw){
            Problem::require(is_array($raw),'PO_LINES','Invalid receiving line.');Input::exactKeys($raw,['order_line_id','quantity','lot_code','expires_on','no_expiry']);
            $lineId=Input::id($raw['order_line_id']??0);Problem::require(!isset($lines[$lineId]),'PO_DUPLICATE_ITEM','Receive each purchase order line once in this delivery.');
            $quantity=Decimal::parse($raw['quantity']??'',4);Problem::require($quantity>0,'QUANTITY','Received quantities must be positive. Omit lines that have not arrived.');
            $lines[$lineId]=['order_line_id'=>$lineId,'quantity'=>$quantity,'lot_code'=>Input::text($raw['lot_code']??'',100,false),'expires_on'=>empty($raw['expires_on'])?null:Input::date($raw['expires_on']),'no_expiry'=>($raw['no_expiry']??false)===true||($raw['no_expiry']??'')==='1'];
        }
        ksort($lines,SORT_NUMERIC);$lines=array_values($lines);
        $hash=hash('sha256',Crypto::canonical(['order_id'=>$id,'purchase_date'=>$date,'supplier_reference'=>$reference,'lines'=>$lines,'received_by'=>(int)$actor['id']]));
        return $this->db->transaction(function()use($actor,$data,$id,$key,$date,$reference,$lines,$hash){
            $this->gate->check($actor,self::WRITE,false,true,true);$order=$this->db->record('inventory_purchase_orders',$id,true);
            $old=$this->db->one('SELECT * FROM inventory_po_receipts WHERE submission_key=?',[$key]);
            if($old){Problem::require(hash_equals($old['request_hash'],$hash),'IDEMPOTENCY_CONFLICT','This delivery submission already has different data.',409);return [...json_decode($old['result_json'],true,512,JSON_THROW_ON_ERROR),'replayed'=>true];}
            Input::version($order,$data['version']??0);Problem::require(in_array($order['status'],['ordered','partially_received'],true),'PO_STATUS','Only placed purchase orders can receive stock.',409);
            $receipt=$this->db->insert('inventory_po_receipts',['purchase_order_id'=>$id,'submission_key'=>$key,'request_hash'=>$hash,'supplier_reference'=>$reference,'received_by'=>$actor['id'],'received_at'=>$this->clock->now()]);
            $validated=[];
            foreach($lines as $line){
                $stored=$this->db->record('inventory_purchase_order_lines',$line['order_line_id'],true);
                Problem::require((int)$stored['purchase_order_id']===$id,'PO_LINE','A received line belongs to another purchase order.');
                Problem::require($line['quantity']<=(int)$stored['quantity_ordered']-(int)$stored['quantity_received'],'OVER_RECEIPT','Received quantity exceeds the outstanding quantity for '.$stored['item_name_snapshot'].'.',409);
                $validated[]=['line'=>$line,'stored'=>$stored];
            }
            usort($validated,static fn($a,$b)=>(int)$a['stored']['inventory_id']<=>(int)$b['stored']['inventory_id']);
            $purchases=[];
            foreach($validated as $entry){
                $line=$entry['line'];$stored=$entry['stored'];
                $received=$this->inventory->receive($actor,['inventory_id'=>(int)$stored['inventory_id'],'quantity'=>Decimal::format($line['quantity'],4),'supplier_id'=>(int)$order['supplier_id'],'unit_cost'=>Decimal::format((int)$stored['unit_cost']),'purchase_date'=>$date,'supplier_reference'=>$reference,'submission_key'=>'po_'.hash('sha256',$key.':'.$line['order_line_id']),'lot_code'=>$line['lot_code'],'expires_on'=>$line['expires_on'],'no_expiry'=>$line['no_expiry']]);
                $this->db->update('inventory_purchase_order_lines',(int)$stored['id'],['quantity_received'=>(int)$stored['quantity_received']+$line['quantity']]);
                $this->db->insert('inventory_po_receipt_lines',['receipt_id'=>$receipt,'order_line_id'=>$stored['id'],'purchase_id'=>$received['id'],'quantity'=>$line['quantity']]);$purchases[]=$received['id'];
            }
            $remaining=(int)$this->db->one('SELECT COALESCE(SUM(quantity_ordered-quantity_received),0) AS n FROM inventory_purchase_order_lines WHERE purchase_order_id=?',[$id])['n'];
            $status=$remaining===0?'received':'partially_received';$version=(int)$order['record_version']+1;
            $this->db->update('inventory_purchase_orders',$id,['status'=>$status,'record_version'=>$version,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()]);
            $result=['id'=>$id,'receipt_id'=>$receipt,'purchase_ids'=>$purchases,'status'=>$status,'version'=>$version,'replayed'=>false,'message'=>$remaining===0?'Delivery recorded. Purchase order fully received.':'Delivery recorded. Outstanding quantities remain open.'];
            $this->db->update('inventory_po_receipts',$receipt,['result_json'=>Crypto::canonical($result)]);
            $this->event($actor,$id,'received',$reference!==''?'Supplier reference: '.$reference:'Delivery recorded');$this->audit->record((int)$actor['id'],'purchasing.received','purchase-order:'.$id,['receipt_id'=>$receipt,'purchase_ids'=>$purchases,'supplier_reference'=>$reference,'status'=>$status]);
            return $result;
        });
    }
}
