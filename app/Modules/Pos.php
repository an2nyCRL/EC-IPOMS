<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Config,Crypto,Clock,Decimal,Input,Problem,Audit};
use Eclissi\Security\{Gate,Governance};
final class Pos {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Crypto $crypto,private Gate $gate,private Governance $gov,private Inventory $inventory,private Billing $billing,private Audit $audit){
    }
    public function openDay(bool $lock=false):array{
        $sql="SELECT * FROM business_days WHERE active_slot=1 AND status='open'";
        $d=$lock?$this->db->lock($sql):$this->db->one($sql);
        Problem::require($d!==null,'DAY_CLOSED','An authorized supervisor must open the business day first.',409);
        return $d;
    }
    private function lines(array $items):array{
        Problem::require(count($items)>0&&count($items)<=100,'ORDER','Choose 1-100 order lines.');
        $out=[];
        $seen=[];
        foreach($items as $v){
            Problem::require(is_array($v),'ORDER','Invalid order line.');
            Input::exactKeys($v,['menu_item_id','quantity','options']);
            $id=Input::id($v['menu_item_id']??0);
            $qty=Input::integer($v['quantity']??0,1,1000);
            $m=$this->db->record('menu_items',$id);
            Problem::require($m['status']==='available','UNAVAILABLE','A selected menu item is unavailable.');
            $options=$v['options']??[];
            Problem::require(is_array($options),'ORDER','Invalid menu options.');
            $quote=MenuOptions::quote($this->db,$m,$options);
            $identity=MenuOptions::lineKey($id,$quote);
            Problem::require(!isset($seen[$identity]),'ORDER','Combine repeated menu items with the same options into one line.');
            $seen[$identity]=true;
            $out[]=['menu_item_id'=>$id,'name'=>$m['name'],'quantity'=>$qty,'unit_price'=>(int)$m['price'],'line_total'=>(int)$m['price']*$qty,'is_unli'=>(int)$m['is_unli'],'stock_tracked'=>0,'_options'=>$quote];
        }
        return $out;
    }
    private function storeLines(int $order,array $lines):void {
        foreach($lines as $line){
            $options=$line['_options'];unset($line['_options']);
            $id=$this->db->insert('order_items',['order_id'=>$order,...$line]);
            MenuOptions::store($this->db,$id,$options);
        }
    }
    public function create(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $key=Input::key($data['submission_key']??'');
        $items=$data['items']??[];
        Problem::require(is_array($items),'ORDER','Items are required.');
        $customer=empty($data['customer_id'])?null:Input::id($data['customer_id']);
        $tableId=empty($data['table_id'])?0:Input::id($data['table_id']);$visitId=empty($data['visit_id'])?0:Input::id($data['visit_id']);
        $first=$data['first_flavors']??[];$note=Input::text($data['service_note']??'',300,false);
        $hash=hash('sha256',Crypto::canonical(['actor'=>(int)$actor['id'],'items'=>$items,'customer'=>$customer,'table_id'=>$tableId,'visit_id'=>$visitId,'first_flavors'=>$first,'service_note'=>$note]));
        return $this->db->transaction(function()use($actor,$key,$items,$customer,$hash,$tableId,$visitId,$first,$note){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $existing=$this->db->one('SELECT * FROM customer_orders WHERE submission_key=?',[$key]);
            if($existing){
                Problem::require(hash_equals($existing['submission_hash'],$hash),'IDEMPOTENCY_CONFLICT','Submission has different order data.',409);
                return ['id'=>(int)$existing['id'],'replayed'=>true];
            }
            $day=$this->openDay(true);
            $lines=$this->lines($items);
            $profile=$this->billing->profile();
            $totals=$this->billing->compute($lines,[],$profile);
            $id=$this->db->insert('customer_orders',['customer_id'=>$customer,'cashier_id'=>$actor['id'],'business_day_id'=>$day['id'],'subtotal'=>$totals['subtotal'],'total_amount'=>$totals['total_amount'],'tax_json'=>Crypto::canonical($totals),'billing_profile'=>Crypto::canonical($profile),'billing_version'=>$totals['billing_version'],'submission_key'=>$key,'submission_hash'=>$hash,'created_at'=>$this->clock->now()]);
            $this->storeLines($id,$lines);
            $service=new TableService($this->db,$this->clock,$this->gate,$this->audit);
            $service->storePlan($actor,$id,$first,$note);
            if($tableId)$service->attach($actor,$id,$tableId,$visitId);
            $this->audit->record((int)$actor['id'],'order.created','order:'.$id,['total'=>$totals['total_amount']]);
            return ['id'=>$id,'version'=>1];
        });
    }
    public function history(array $actor, array $filters = []): array {
        $this->gate->check($actor, ['cashier','lead','administrator','owner'],false,false,true);
        $where = []; $params = [];
        if (!empty($filters['status'])) { $where[] = 'o.status=?'; $params[] = Input::choice($filters['status'], ['pending','paid','cancelled']); }
        if (!empty($filters['id'])) { $where[] = 'o.id=?'; $params[] = Input::id($filters['id']); }
        if (!empty($filters['date'])) { $where[] = 'd.business_date=?'; $params[] = Input::date($filters['date']); }
        $from = empty($filters['from']) ? null : Input::date($filters['from']);
        $to = empty($filters['to']) ? null : Input::date($filters['to']);
        Problem::require(!$from || !$to || $from <= $to, 'DATE_RANGE', 'The start date cannot be after the end date.');
        if ($from) { $where[] = 'd.business_date>=?'; $params[] = $from; }
        if ($to) { $where[] = 'd.business_date<=?'; $params[] = $to; }
        return \Eclissi\Core\Page::query($this->db,
            'o.*,s.full_name AS cashier,d.business_date,p.id AS payment_id,i.invoice_number,i.id AS invoice_id',
            'FROM customer_orders o JOIN staff s ON s.id=o.cashier_id JOIN business_days d ON d.id=o.business_day_id LEFT JOIN payments p ON p.order_id=o.id LEFT JOIN sales_invoices i ON i.payment_id=p.id',
            implode(' AND ', $where), $params, 'o.id DESC', $filters);
    }
    /** Reconcile an ambiguous save without creating another order or extending MFA. */
    public function submissionStatus(array $actor, array $data, bool $payment = false): array {
        $this->gate->check($actor, ['cashier','lead'],false,false,true);
        $key = Input::key($data['submission_key'] ?? '');
        $table = $payment ? 'payments' : 'customer_orders';
        $r = $this->db->one('SELECT * FROM '.$table.' WHERE submission_key=? AND cashier_id=?', [$key, $actor['id']]);
        if (!$r) return ['found' => false];
        if (!$payment) return ['found' => true, 'id' => (int)$r['id']];
        $invoice = $this->db->one('SELECT id AS invoice_id,invoice_number FROM sales_invoices WHERE payment_id=?', [$r['id']]);
        return ['found' => true, 'payment_id' => (int)$r['id'], 'change' => (int)$r['change_amount'], 'invoice' => $invoice];
    }
    public function detail(array $actor,int $id):array{
        $this->gate->check($actor,['cashier','lead','administrator','owner'],false,false,true);
        $o=$this->db->record('customer_orders',$id);
        $lines=$this->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY id',[$id]);
        foreach($lines as &$line)$line['options']=MenuOptions::snapshot($this->db,(int)$line['id']);
        unset($line);
        $discounts=$this->db->rows('SELECT od.id,od.discount_id,od.name,od.kind,od.eligible_amount,od.applied_amount FROM order_discounts od WHERE od.order_id=?',[$id]);
        $p=$this->db->one('SELECT * FROM payments WHERE order_id=?',[$id]);
        if($p)unset($p['submission_hash'],$p['submission_key']);
        $profileChanged=$o['status']==='pending'&&!hash_equals($o['billing_profile'],Crypto::canonical($this->billing->profile()));
        $service=new TableService($this->db,$this->clock,$this->gate,$this->audit);
        $o['created_by_name']=$this->db->record('staff',(int)$o['cashier_id'])['full_name'];
        if($p)$p['collected_by_name']=$this->db->record('staff',(int)$p['cashier_id'])['full_name'];
        return ['table_visit'=>$service->orderContext($id),'service_plan'=>$service->plan($id),'order'=>$o,'items'=>$lines,'discounts'=>$discounts,'buyer'=>$this->buyer($id),'payment'=>$p,'invoice'=>$p?$this->db->one('SELECT * FROM sales_invoices WHERE payment_id=?',[$p['id']]):null,
            'billing_profile_changed'=>$profileChanged,'can_refresh_totals'=>$profileChanged&&$p===null&&$discounts===[]];
    }
    /** Explicit review of an unpaid, undiscounted order after a settings upgrade. */
    public function repricePending(array $actor,array $data):array {
        $this->gate->check($actor,['lead','owner'],false,false,true);
        Input::exactKeys($data,['id','version']);
        $id=Input::id($data['id']??0);$version=Input::integer($data['version']??0,1);
        return $this->db->transaction(function()use($actor,$id,$version){
            $this->gate->check($actor,['lead','owner'],false,true,true);
            $this->openDay(true);
            $o=$this->db->record('customer_orders',$id,true);Input::version($o,$version);
            Problem::require($o['status']==='pending'&&!$this->db->one('SELECT id FROM payments WHERE order_id=?',[$id]),'ORDER_STATE','Only an unpaid pending order can refresh its totals.',409);
            Problem::require(!$this->db->one('SELECT id FROM order_discounts WHERE order_id=?',[$id]),'DISCOUNTS_REVIEW_REQUIRED','This unpaid order already has discounts. Review it through the order-edit process and reapply the beneficiary checks; its saved discounts have not been changed.',409);
            $profile=$this->billing->profile();$encoded=Crypto::canonical($profile);
            if(hash_equals($o['billing_profile'],$encoded))return ['id'=>$id,'version'=>$version,'replayed'=>true,'message'=>'The unpaid totals already use the current receipt settings.'];
            $lines=$this->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY id',[$id]);
            $totals=$this->billing->compute($lines,[],$profile);
            $this->db->update('customer_orders',$id,['subtotal'=>$totals['subtotal'],'total_amount'=>$totals['total_amount'],'discount_amount'=>0,'eligible_discount_amount'=>0,'tax_json'=>Crypto::canonical($totals),'billing_profile'=>$encoded,'billing_version'=>$totals['billing_version'],'record_version'=>$version+1]);
            $this->audit->record((int)$actor['id'],'order.totals_reviewed','order:'.$id,['old_profile'=>$o['billing_version'],'new_profile'=>$totals['billing_version'],'old_total'=>(int)$o['total_amount'],'new_total'=>$totals['total_amount'],'saved_items_and_prices_preserved'=>true]);
            return ['id'=>$id,'version'=>$version+1,'totals'=>$totals,'message'=>'Unpaid totals refreshed. Item prices, quantities and options were retained.'];
        });
    }
    private function buyer(int $order):array {
        $r=$this->db->one('SELECT buyer_ciphertext FROM invoice_buyers WHERE order_id=?',[$order]);
        return $r?json_decode($this->crypto->decrypt($r['buyer_ciphertext'],'invoice-buyer:'.$order),true,16,JSON_THROW_ON_ERROR):[];
    }
    public function setBuyer(array $actor,array $data):array {
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['order_id']??0);$version=Input::integer($data['version']??0,1);
        $raw=$data['buyer']??[];Problem::require(is_array($raw),'BUYER','Enter the buyer details.');
        Input::exactKeys($raw,['name','tin','address','business_purchase','withholding_tax','withholding_agent']);
        Problem::require(($raw['withholding_agent']??false)!==true&&Decimal::parse($raw['withholding_tax']??'0.00')===0,'WITHHOLDING_UNSUPPORTED','This café checkout supports transactions without buyer withholding. Refer a disclosed withholding transaction for the approved accounting process before payment.');
        $business=($raw['business_purchase']??false)===true;
        $buyer=['name'=>Input::text($raw['name']??'',150,$business),'tin'=>Input::text($raw['tin']??'',32,$business),'address'=>Input::text($raw['address']??'',500,$business),'business_purchase'=>$business,'withholding_tax'=>0];
        if($buyer['tin']!=='')Problem::require(preg_match('/^\d{3}-?\d{3}-?\d{3}(?:-?\d{3,5})?$/D',$buyer['tin'])===1,'BUYER_TIN','Enter a valid buyer TIN format. This does not verify BIR registration.');
        return $this->db->transaction(function()use($actor,$id,$version,$buyer){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $o=$this->db->record('customer_orders',$id,true);Input::version($o,$version);
            Problem::require($o['status']==='pending','INVOICE_LOCKED','Buyer details must be recorded before payment; issued transaction details cannot be overwritten.',409);
            $value=['buyer_ciphertext'=>$this->crypto->encrypt(Crypto::canonical($buyer),'invoice-buyer:'.$id),'recorded_by'=>$actor['id'],'updated_at'=>$this->clock->now()];
            if($this->db->one('SELECT order_id FROM invoice_buyers WHERE order_id=?',[$id]))$this->db->update('invoice_buyers',$id,$value,'order_id');
            else $this->db->insert('invoice_buyers',['order_id'=>$id,...$value]);
            $this->db->update('customer_orders',$id,['record_version'=>$version+1]);
            $this->audit->record((int)$actor['id'],'order.buyer_recorded','order:'.$id,['business_purchase'=>$buyer['business_purchase']]);
            return ['id'=>$id,'version'=>$version+1,'buyer'=>$buyer];
        });
    }
    public function edit(array $actor,array $data,bool $cancel=false):array{
        if($cancel)return $this->cancel($actor,$data);
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['id']??0);
        $version=Input::integer($data['version']??0,1);
        $payload=$cancel?['confirm'=>true]:['items'=>$data['items']??[]];
        return $this->db->transaction(function()use($actor,$data,$cancel,$id,$version,$payload){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $p=$this->gov->consume($actor,Input::id($data['approval_id']??0),$cancel?'order.cancel':'order.edit',$id,$version,$payload);
            // An unpaid cancellation posts no financial activity, including after a legacy day close.
            if(!$cancel)$this->openDay(true);
            $o=$this->db->record('customer_orders',$id,true);
            Input::version($o,$version);
            Problem::require($o['status']==='pending','ORDER_STATE','Only pending orders may be edited or cancelled.',409);
            if($cancel){
                Problem::require(!$this->db->one('SELECT id FROM payments WHERE order_id=?',[$id])&&!$this->db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$id]),
                    'ORDER_STATE','This order has a payment or dining service record. Review its history before cancellation.',409);
                $this->db->update('customer_orders',$id,['status'=>'cancelled','record_version'=>$version+1]);
            }else{
                $lines=$this->lines($payload['items']);
                $totals=$this->billing->compute($lines);
                $this->db->run('DELETE FROM discount_allocations WHERE order_discount_id IN (SELECT id FROM order_discounts WHERE order_id=?)',[$id]);
                $this->db->run('DELETE FROM order_discounts WHERE order_id=?',[$id]);
                MenuOptions::removeForPendingOrder($this->db,$id);
                $this->db->run('DELETE FROM order_items WHERE order_id=?',[$id]);
                $this->storeLines($id,$lines);
                $this->db->update('customer_orders',$id,['subtotal'=>$totals['subtotal'],'total_amount'=>$totals['total_amount'],'discount_amount'=>0,'eligible_discount_amount'=>0,'tax_json'=>Crypto::canonical($totals),'billing_profile'=>Crypto::canonical($this->billing->profile()),'billing_version'=>$totals['billing_version'],'record_version'=>$version+1]);
            }
            $this->audit->record((int)$actor['id'],$cancel?'order.cancelled':'order.edited','order:'.$id,['approval_id'=>$p['id']]);
            return ['id'=>$id,'message'=>$cancel?'Order cancelled.':'Order updated; discounts must be revalidated.'];
        });
    }
    /** An unpaid pending order may be cancelled operationally without reopening its business day. */
    public function cancel(array $actor,array $data):array {
        $this->gate->check($actor,['lead','owner'],true,false,true);
        Input::exactKeys($data,['id','version','reason','confirm']);
        $id=Input::id($data['id']??0);
        $version=Input::integer($data['version']??0,1);
        $reason=Input::text($data['reason']??'',255);
        Problem::require(($data['confirm']??false)===true,'CONFIRM','Confirm cancellation of this unpaid pending order.');
        return $this->db->transaction(function()use($actor,$id,$version,$reason):array {
            $this->gate->check($actor,['lead','owner'],true,true,true);
            $order=$this->db->record('customer_orders',$id,true);
            Input::version($order,$version);
            Problem::require($order['status']==='pending','ORDER_STATE','Only unpaid pending orders may be cancelled.',409);
            Problem::require(!$this->db->one('SELECT id FROM payments WHERE order_id=?',[$id])
                &&!$this->db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$id]),
                'ORDER_STATE','This order has a payment or dining service record. Review its history before cancellation.',409);
            $this->db->update('customer_orders',$id,['status'=>'cancelled','record_version'=>$version+1]);
            $this->audit->record((int)$actor['id'],'order.cancelled','order:'.$id,
                ['reason'=>$reason,'previous_version'=>$version,'version'=>$version+1]);
            return ['id'=>$id,'version'=>$version+1,'message'=>'Order cancelled.'];
        });
    }
    public function discount(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['order_id']??0);
        $version=Input::integer($data['version']??0,1);
        $did=Input::id($data['discount_id']??0);
        $alloc=$data['allocations']??[];
        Problem::require(is_array($alloc)&&count($alloc)>0&&count($alloc)<=100,'DISCOUNT','Select eligible item quantities.');
        return $this->db->transaction(function()use($actor,$data,$id,$version,$did,$alloc){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $this->openDay(true);
            $o=$this->db->record('customer_orders',$id,true);
            Input::version($o,$version);
            Problem::require($o['status']==='pending','ORDER_STATE','Discounts must be completed before payment.');
            Problem::require(hash_equals($o['billing_profile'],Crypto::canonical($this->billing->profile())),'BILLING_PROFILE_CHANGED','Revalidate the pending order under the current billing profile.',409);
            $d=$this->db->record('discounts',$did);
            Problem::require($d['status']==='active','DISCOUNT','Discount is inactive.');
            $special=in_array($d['kind'],['senior','pwd'],true);
            if($special)Problem::require((int)$d['value']===2000,'DISCOUNT','The statutory discount definition must be 20%.',409);
            $profile=json_decode($o['billing_profile'],true,32,JSON_THROW_ON_ERROR);
            $eligible=0;
            $unliEligible=0;
            $mapped=[];
            $seen=[];
            foreach($alloc as $a){
                $lineId=Input::id($a['order_item_id']??0);
                Problem::require(!isset($seen[$lineId]),'DISCOUNT','Combine allocations for the same line.');
                $seen[$lineId]=true;
                $line=$this->db->record('order_items',$lineId);
                Problem::require((int)$line['order_id']===$id,'DISCOUNT','Allocation belongs to another order.',403);
                $qty=Decimal::parse($a['quantity']??'',4);
                if($special&&(int)$line['is_unli']===1){
                    Problem::require($qty%10000===0,'DISCOUNT_PORTION','An Unli benefit applies to a whole paid participant.');
                    $unliEligible+=$qty;
                    Problem::require($unliEligible<=10000,'DISCOUNT_BENEFICIARY','One beneficiary can claim one Unli participant. Record each eligible diner separately.');
                }
                $used=$this->db->one('SELECT COALESCE(SUM(eligible_quantity),0) AS n FROM discount_allocations WHERE order_item_id=?',[$lineId]);
                Problem::require($qty>0&&$qty+(int)$used['n']<=(int)$line['quantity']*10000,'DISCOUNT','Eligible quantities overlap or exceed the purchased line.');
                if($special)$line=$this->statutoryLine($line,$qty,$profile,(int)$used['n']);
                $lineId=(int)$line['id'];
                $gross=Decimal::divide((int)$line['unit_price']*$qty,10000);
                Problem::require($gross>0,'DISCOUNT','Eligible amount must be positive.');
                $eligible+=$gross;
                $mapped[]=['order_item_id'=>$lineId,'eligible_quantity'=>$qty,'eligible_gross'=>$gross];
            }
            $proof=null;
            $beneficiary=null;
            $identityStatus=null;
            if($special||(int)$d['requires_validation']===1){
                $p=$data['proof']??[];
                Problem::require(is_array($p),'DISCOUNT','Record the presented identity evidence.');
                $p=DiscountVerification::normalize($p,$d['kind'],!empty($data['review_approval_id']));
                $normalized=preg_replace('/[^a-z0-9]/','',strtolower($p['id_number']));
                $beneficiary=$this->crypto->digest('beneficiary:'.$normalized);
                $recordedReview=false;
                foreach($this->db->rows("SELECT payload FROM approval_requests WHERE action='discount.identity' AND target_id=? AND status<>'consumed'",[$id]) as $priorReview){
                    $prior=json_decode($priorReview['payload'],true,32,JSON_THROW_ON_ERROR);
                    if(hash_equals((string)($prior['beneficiary_key']??''),$beneficiary)){$recordedReview=true;break;}
                }
                $review=null;
                if(DiscountVerification::needsReview($p)||$recordedReview||!empty($data['review_approval_id'])){
                    Problem::require(!empty($data['review_approval_id']),'DISCOUNT_REVIEW_REQUIRED','Keep this discount pending and request independent owner review of the concern. A registry miss alone does not establish an invalid ID.',409);
                    $approvalId=Input::id($data['review_approval_id']);
                    $proposal=$this->db->record('approval_requests',$approvalId,true);
                    $payload=json_decode($proposal['payload'],true,32,JSON_THROW_ON_ERROR);
                    Problem::require(($payload['workflow']??'')==='discount-identity-v1'&&(int)($payload['discount_id']??0)===$did
                        &&($payload['allocations']??null)===$this->reviewAllocations($alloc)
                        &&hash_equals((string)($payload['proof_digest']??''),$this->crypto->digest('discount-review:'.Crypto::canonical($p))),
                        'APPROVAL','The reviewed identity evidence or eligible items changed. Request a new review.',403);
                    $this->gov->consume($actor,$approvalId,'discount.identity',$id,$version,$payload);
                    $decisions=$this->db->rows("SELECT signer_id,created_at FROM approval_decisions WHERE approval_id=? AND decision='approve' ORDER BY id",[$approvalId]);
                    $review=['approval_id'=>$approvalId,'requester_id'=>(int)$actor['id'],'decisions'=>$decisions,
                        'owner_confirmation'=>'Independent owner confirmed inspection of the holder and accepted evidence and resolution of the recorded concern.',
                        'original_operator_observations_preserved'=>true,'system_validated'=>false];
                }
                Problem::require(!$this->db->one('SELECT id FROM order_discounts WHERE order_id=? AND beneficiary_key=?',[$id,$beneficiary]),'DISCOUNT','This beneficiary already has a special discount on the transaction.');
                $evidence=DiscountVerification::evidence($p,(int)$actor['id'],$this->clock->now(),$review);
                $identityStatus=$evidence['verification_status'];
                $proof=$this->crypto->encrypt(Crypto::canonical($evidence),'discount:'.$id);
            }
            $base=$special&&(int)$profile['vat_registered']===1?Decimal::divide($eligible*10000,10000+(int)$profile['vat_rate_bps']):$eligible;
            $applied=$d['kind']==='fixed'?min($eligible,(int)$d['value']):Decimal::divide($base*(int)$d['value'],10000);
            $oid=$this->db->insert('order_discounts',['order_id'=>$id,'discount_id'=>$did,'name'=>$d['name'],'kind'=>$d['kind'],'definition_value'=>$d['value'],'eligible_amount'=>$eligible,'applied_amount'=>$applied,'beneficiary_key'=>$beneficiary,'proof_ciphertext'=>$proof,'validated_by'=>$actor['id'],'created_at'=>$this->clock->now()]);
            foreach($mapped as $m)$this->db->insert('discount_allocations',['order_discount_id'=>$oid,...$m]);
            $lines=$this->db->rows('SELECT * FROM order_items WHERE order_id=?',[$id]);
            $ds=$this->db->rows('SELECT od.* FROM order_discounts od WHERE od.order_id=?',[$id]);
            $totals=$this->billing->compute($lines,$ds,$profile);
            $this->db->update('customer_orders',$id,['subtotal'=>$totals['subtotal'],'discount_amount'=>$totals['discount_amount'],'eligible_discount_amount'=>$totals['eligible_discount_amount'],'total_amount'=>$totals['total_amount'],'tax_json'=>Crypto::canonical($totals),'record_version'=>$version+1]);
            $this->audit->record((int)$actor['id'],'discount.applied','order:'.$id,['discount_id'=>$did,'eligible'=>$eligible,'amount'=>$applied]);
            return ['id'=>$id,'version'=>$version+1,'totals'=>$totals,'identity_status'=>$identityStatus,'identity_verification'=>'Staff-reviewed evidence; registry observations and independent owner review are not government authentication by EC-IPOMS.'];
        });
    }

    /** A pending identity review changes neither discounts nor payment/stock records. */
    public function requestDiscountReview(array $actor,array $data):array {
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['order_id']??0);$version=Input::integer($data['version']??0,1);$did=Input::id($data['discount_id']??0);
        $alloc=$this->reviewAllocations($data['allocations']??[]);
        return $this->db->transaction(function()use($actor,$data,$id,$version,$did,$alloc){
            $this->gate->check($actor,['cashier','lead'],true,true,true);$this->openDay(true);
            $order=$this->db->record('customer_orders',$id,true);Input::version($order,$version);
            Problem::require($order['status']==='pending','ORDER_STATE','Review the beneficiary before payment.');
            $definition=$this->db->record('discounts',$did);
            Problem::require($definition['status']==='active'&&in_array($definition['kind'],['senior','pwd'],true)&&(int)$definition['value']===2000,'DISCOUNT','Select an active statutory discount definition.');
            Problem::require(is_array($data['proof']??null),'DISCOUNT','Record the presented identity evidence.');
            $p=DiscountVerification::normalize($data['proof'],$definition['kind'],true);
            foreach($alloc as $a){
                $line=$this->db->record('order_items',$a['order_item_id']);
                Problem::require((int)$line['order_id']===$id&&Decimal::parse($a['quantity'],4)<=(int)$line['quantity']*10000,'DISCOUNT','Choose eligible quantities from this order.');
            }
            $digest=$this->crypto->digest('discount-review:'.Crypto::canonical($p));
            $requestHash=$this->crypto->digest(Crypto::canonical(['order_id'=>$id,'version'=>$version,'discount_id'=>$did,'allocations'=>$alloc,'proof_digest'=>$digest]));
            foreach($this->db->rows("SELECT * FROM approval_requests WHERE action='discount.identity' AND target_id=? AND target_version=? AND requested_by=? AND status='pending' AND expires_at>? ORDER BY id",[$id,$version,$actor['id'],$this->clock->now()]) as $existing){
                $payload=json_decode($existing['payload'],true,32,JSON_THROW_ON_ERROR);
                if(hash_equals((string)($payload['review_request_hash']??''),$requestHash))return ['approval_id'=>(int)$existing['id'],'order_id'=>$id,'status'=>'pending','replayed'=>true,'message'=>'The unchanged evidence already has a pending independent owner review.'];
            }
            $payload=['workflow'=>'discount-identity-v1','discount_id'=>$did,'allocations'=>$alloc,
                'benefit'=>$definition['kind'],'document_type'=>$p['document_type'],'concern'=>$p['authenticity_concern'],'registry_result'=>$p['registry_check'],
                'beneficiary_key'=>$this->crypto->digest('beneficiary:'.preg_replace('/[^a-z0-9]/','',strtolower($p['id_number']))),
                'proof_digest'=>$digest,'review_request_hash'=>$requestHash,
                'proof_ciphertext'=>$this->crypto->encrypt(Crypto::canonical($p),'discount-review:'.$id)];
            $approval=$this->gov->propose($actor,['action'=>'discount.identity','target_id'=>$id,'target_version'=>$version,'payload'=>$payload,
                'reason'=>'Review presented '.strtoupper($definition['kind']).' evidence for order '.$id.'. Any registry miss/outage is inconclusive; no automatic fraud finding.']);
            return ['approval_id'=>(int)$approval['id'],'order_id'=>$id,'status'=>'pending','replayed'=>false,'message'=>'Evidence saved securely for a different owner to review. The discount remains pending and the order total is unchanged.'];
        });
    }

    /** Private case view: original requester or a freshly authenticated owner only. */
    public function discountReviewDetail(array $actor,int $id):array {
        $u=$this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        $p=$this->db->record('approval_requests',$id);
        Problem::require($p['action']==='discount.identity','APPROVAL','This is not an identity-review case.');
        if((int)$u['is_owner']===1)$this->gate->owner($actor,true);
        else Problem::require((int)$p['requested_by']===(int)$actor['id'],'FORBIDDEN','Only the requester and an authenticated owner can inspect this identity evidence.',403);
        $payload=json_decode($p['payload'],true,32,JSON_THROW_ON_ERROR);
        $proof=json_decode($this->crypto->decrypt($payload['proof_ciphertext'],'discount-review:'.$p['target_id']),true,32,JSON_THROW_ON_ERROR);
        $order=$this->db->record('customer_orders',(int)$p['target_id']);
        return ['approval_id'=>(int)$p['id'],'order_id'=>(int)$p['target_id'],'order_version'=>(int)$p['target_version'],
            'current_order_version'=>(int)$order['record_version'],'status'=>$p['status'],'expires_at'=>$p['expires_at'],
            'requester_id'=>(int)$p['requested_by'],'benefit'=>$payload['benefit'],'allocations'=>$payload['allocations'],'proof'=>$proof,
            'system_validated'=>false,'instruction'=>'Inspect the person and accepted evidence. Use the official issuer if needed. An independent approval records your decision; it does not certify government authenticity.'];
    }

    public function executeDiscountReview(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        $id=Input::id($data['approval_id']??0);$p=$this->db->record('approval_requests',$id);
        Problem::require($p['action']==='discount.identity'&&(int)$p['requested_by']===(int)$actor['id'],'FORBIDDEN','Only the original requester may execute this identity review.',403);
        $payload=json_decode($p['payload'],true,32,JSON_THROW_ON_ERROR);
        $proof=json_decode($this->crypto->decrypt($payload['proof_ciphertext'],'discount-review:'.$p['target_id']),true,32,JSON_THROW_ON_ERROR);
        return $this->discount($actor,['order_id'=>(int)$p['target_id'],'version'=>(int)$p['target_version'],'discount_id'=>$payload['discount_id'],
            'allocations'=>$payload['allocations'],'proof'=>$proof,'review_approval_id'=>$id]);
    }

    private function reviewAllocations(mixed $alloc):array {
        Problem::require(is_array($alloc)&&count($alloc)>0&&count($alloc)<=100,'DISCOUNT','Select eligible item quantities.');
        $normalized=[];
        foreach($alloc as $a){
            Problem::require(is_array($a),'DISCOUNT','Invalid eligible item.');$id=Input::id($a['order_item_id']??0);
            Problem::require(!isset($normalized[$id]),'DISCOUNT','Combine repeated eligible items.');
            $qty=Decimal::parse($a['quantity']??'',4);Problem::require($qty>0,'DISCOUNT','Eligible quantity must be positive.');
            $normalized[$id]=['order_item_id'=>$id,'quantity'=>Decimal::format($qty,4)];
        }
        ksort($normalized,SORT_NUMERIC);return array_values($normalized);
    }
    /** Student Unli is a promotional rate. Replace only the eligible person's rate, never stack. */
    private function statutoryLine(array $line,int $quantity,array $profile,int $alreadyAllocated):array {
        $options=MenuOptions::snapshot($this->db,(int)$line['id']);
        if(empty($options['student_rate']))return $line;
        Problem::require((int)$line['is_unli']===1&&$quantity%10000===0,'DISCOUNT_PORTION','Select whole student Unli participants for the statutory rate.');
        Problem::require($alreadyAllocated===0,'DISCOUNT_OVERLAP','Remove the existing promotion before choosing the statutory alternative.',409);
        $regular=(int)($options['regular_unit_price']??0);$regularId=(int)($options['regular_menu_item_id']??0);
        Problem::require($regular>0&&$regularId>0,'DISCOUNT_RATE','The matching regular Unli rate must be configured before statutory pricing.',409);
        $count=intdiv($quantity,10000);
        $base=(int)$profile['vat_registered']===1?Decimal::divide($regular*$count*10000,10000+(int)$profile['vat_rate_bps']):$regular*$count;
        $statutory=$base-Decimal::divide($base*2000,10000);
        Problem::require($statutory<=(int)$line['unit_price']*$count,'PROMO_BETTER','The selected student price is lower. Retain that promotion instead of adding a statutory discount.',409);
        $regularMenu=$this->db->record('menu_items',$regularId);
        Problem::require((int)$regularMenu['is_unli']===1,'DISCOUNT_RATE','The linked regular rate is not an Unli package.',409);
        $copy=[...$options,'menu_item_id'=>$regularId,'name'=>$regularMenu['name'],'student_rate'=>0,'pricing_adjustment'=>['from'=>'student','original_unit_price'=>(int)$line['unit_price'],'regular_unit_price'=>$regular,'selected'=>'statutory_without_stacking']];
        $values=['menu_item_id'=>$regularId,'name'=>$regularMenu['name'],'quantity'=>$count,'unit_price'=>$regular,'line_total'=>$regular*$count,'is_unli'=>1,'stock_tracked'=>0];
        if($count===(int)$line['quantity']){
            $this->db->update('order_items',(int)$line['id'],$values);
            MenuOptions::store($this->db,(int)$line['id'],$copy);
            return [...$line,...$values];
        }
        $remaining=(int)$line['quantity']-$count;
        $this->db->update('order_items',(int)$line['id'],['quantity'=>$remaining,'line_total'=>(int)$line['unit_price']*$remaining]);
        $id=$this->db->insert('order_items',['order_id'=>$line['order_id'],...$values]);
        MenuOptions::store($this->db,$id,$copy);
        return ['id'=>$id,'order_id'=>$line['order_id'],...$values];
    }
    public function pay(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $kind=Input::choice($data['target']??'order',['order','penalty']);
        $id=Input::id($data['id']??0);
        $version=Input::integer($data['version']??0,1);
        $method=Input::choice($data['method']??'',['cash','gcash','card']);
        $tender=Decimal::parse($data['amount']??'');
        $key=Input::key($data['submission_key']??'');
        $merchant=$method==='cash'?null:Input::text($data['merchant_reference']??'',100);
        if($method!=='cash')Problem::require(($data['merchant_verified']??false)===true,'MERCHANT_VERIFICATION','Verify the actual merchant-side receipt, amount and currency; a customer screenshot is not proof.');
        $hash=hash('sha256',Crypto::canonical(['actor'=>(int)$actor['id'],'target'=>$kind,'id'=>$id,'version'=>$version,'method'=>$method,'amount'=>$tender,'merchant'=>$merchant,'table'=>$data['table_id']??null]));
        return $this->db->transaction(function()use($actor,$data,$kind,$id,$version,$method,$tender,$key,$merchant,$hash){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $existing=$this->db->one('SELECT * FROM payments WHERE submission_key=?',[$key]);
            if($existing){
                Problem::require(hash_equals($hash,$existing['submission_hash']),'IDEMPOTENCY_CONFLICT','Payment key was used with different data.',409);
                return ['payment_id'=>(int)$existing['id'],'change'=>(int)$existing['change_amount'],'replayed'=>true];
            }
            $day=$this->openDay(true);
            $table=$kind==='order'?'customer_orders':'leftover_penalties';
            $o=$this->db->record($table,$id,true);
            Input::version($o,$version);
            Problem::require($o['status']===($kind==='order'?'pending':'assessed'),'PAYMENT_STATE','This record is not eligible for another payment.',409);
            if($kind==='order')Problem::require(hash_equals($o['billing_profile'],Crypto::canonical($this->billing->profile())),'BILLING_PROFILE_CHANGED','The billing profile changed. Revalidate the pending order before collecting payment.',409);
            $due=(int)$o[$kind==='order'?'total_amount':'penalty_amount'];
            Problem::require($due>=0&&($kind!=='penalty'||$due>0),'PAYMENT','A warning is not a monetary charge.');
            Problem::require($tender>=$due&&($method==='cash'||$tender===$due),'INSUFFICIENT_PAYMENT',$method==='cash'?'Cash tender is insufficient.':'Noncash verification must equal the exact amount due.');
            $change=$method==='cash'?$tender-$due:0;
            $lines=$kind==='order'?$this->db->rows('SELECT * FROM order_items WHERE order_id=? ORDER BY id',[$id]):[];
            $participants=0;
            foreach($lines as $l){
                $menu=$this->db->record('menu_items',(int)$l['menu_item_id']);
                Problem::require($menu['status']==='available','UNAVAILABLE','An ordered item became unavailable. Correct the pending order before payment.');
                if((int)$l['is_unli'])$participants+=(int)$l['quantity'];
            }
            $service=new TableService($this->db,$this->clock,$this->gate,$this->audit);
            $context=$kind==='order'?$service->orderContext($id):null;
            $tableId=$kind==='order'?(int)($context['table_id']??($data['table_id']??0)):0;
            if($context&&isset($data['table_id']))Problem::require((int)$data['table_id']===$tableId,'TABLE_CHANGED','Use the table already assigned to this order.',409);
            if($participants>0){
                $tableId=Input::id($tableId);
                $dining=$this->db->record('dining_tables',$tableId,true);
                Problem::require(in_array($dining['status'],['available','occupied'],true),'TABLE_UNAVAILABLE','Select an active table.');
            }
            $profile=$kind==='order'?json_decode($o['billing_profile'],true,32,JSON_THROW_ON_ERROR):$this->billing->profile();
            $profile=$this->billing->reserveNumber($profile);
            $payment=$this->db->insert('payments',['order_id'=>$kind==='order'?$id:null,'penalty_id'=>$kind==='penalty'?$id:null,'cashier_id'=>$actor['id'],'business_day_id'=>$day['id'],'method'=>$method,'amount_paid'=>$tender,'change_amount'=>$change,'settled_amount'=>$due,'billing_profile'=>Crypto::canonical($profile),'merchant_reference'=>$merchant===null?null:$method.':'.$merchant,'submission_key'=>$key,'submission_hash'=>$hash,'created_at'=>$this->clock->now()]);
            $this->db->update($table,$id,['status'=>'paid','record_version'=>$version+1]);
            $this->entry((int)$day['id'],$payment,null,$kind==='order'?'sale':'penalty',$method,$due,'payment:'.$payment);
            // Actual ingredient use is recorded independently by the operator.
            $sessionId=null;
            if($kind==='order'&&$tableId)$service->attach($actor,$id,$tableId,(int)($context['id']??0));
            if($participants>0){
                $sessionId=DiningGroups::attachPaidOrder($this->db,$this->clock,$actor,$id,$tableId,$lines)['session_id'];
            }
            if($kind==='order')$service->paid($actor,$id,$sessionId);
            $this->audit->record((int)$actor['id'],'payment.completed','payment:'.$payment,['target'=>$kind,'target_id'=>$id,'settled'=>$due,'method'=>$method]);
            return ['payment_id'=>$payment,'change'=>$change,'replayed'=>false];
        });
    }
    public function entry(int $day,int $payment,?int $adjustment,string $type,string $method,int $amount,string $key):void{
        $this->db->insert('financial_entries',['day_id'=>$day,'payment_id'=>$payment,'adjustment_id'=>$adjustment,'type'=>$type,'method'=>$method,'amount'=>$amount,'source_key'=>$key,'created_at'=>$this->clock->now()]);
    }
    public function invoice(array $actor,int $payment):array{
        $this->gate->check($actor,['cashier','lead','administrator','owner'],false,false,true);
        return $this->db->transaction(function()use($actor,$payment){
            $this->gate->check($actor,['cashier','lead','administrator','owner'],false,true,true);
            $p=$this->db->record('payments',$payment,true);
            $existing=$this->db->one('SELECT * FROM sales_invoices WHERE payment_id=?',[$payment]);
            if($existing)return ['invoice_id'=>(int)$existing['id'],'invoice_number'=>$existing['invoice_number'],'replayed'=>true];
            Problem::require($p['status']==='completed','INVOICE','Invoice requires a completed payment.');
            $profile=json_decode($p['billing_profile'],true,32,JSON_THROW_ON_ERROR);
            $id=$this->db->insert('sales_invoices',['payment_id'=>$payment,'invoice_number'=>'RESERVED-'.Crypto::token(12),'total_amount_due'=>$p['settled_amount'],'issued_at'=>$this->clock->now()]);
            $number=$profile['reserved_invoice_number']??($profile['invoice_prefix'].'-'.str_pad((string)$id,8,'0',STR_PAD_LEFT));
            $this->db->update('sales_invoices',$id,['invoice_number'=>$number]);
            $cashier=$this->db->record('staff',(int)$p['cashier_id']);
            $lines=[];
            $discounts=[];
            $totals=[];
            if($p['order_id']!==null){
                $o=$this->db->record('customer_orders',(int)$p['order_id']);
                $lines=$this->db->rows('SELECT id,name,quantity,unit_price,line_total FROM order_items WHERE order_id=? ORDER BY id',[$o['id']]);
                foreach($lines as &$line){
                    $line['options']=MenuOptions::snapshot($this->db,(int)$line['id']);
                    $line['tax_registration']=Billing::taxRegistration($profile);
                    $line['price_includes_vat']=(int)($profile['vat_registered']??0)===1;
                }
                unset($line);
                $discounts=$this->db->rows('SELECT od.id,od.name,od.kind,od.eligible_amount,od.applied_amount,od.proof_ciphertext FROM order_discounts od WHERE od.order_id=?',[$o['id']]);
                foreach($discounts as &$discount){
                    $special=in_array($discount['kind'],['senior','pwd'],true);
                    $base=$special&&(int)($profile['vat_registered']??0)===1?Decimal::divide((int)$discount['eligible_amount']*10000,10000+(int)($profile['vat_rate_bps']??1200)):(int)$discount['eligible_amount'];
                    $discount['vat_removed']=$special?(int)$discount['eligible_amount']-$base:0;
                    $discount['discount_base']=$base;
                    $discount['allocations']=$this->db->rows('SELECT order_item_id,eligible_quantity,eligible_gross FROM discount_allocations WHERE order_discount_id=? ORDER BY id',[$discount['id']]);
                }
                unset($discount);
                $totals=json_decode($o['tax_json'],true);
            }
            else{
                $penalty=$this->db->record('leftover_penalties',(int)$p['penalty_id']);
                $lines=[['name'=>'Leftover assessment #'.$penalty['id'],'quantity'=>1,'unit_price'=>(int)$p['settled_amount'],'line_total'=>(int)$p['settled_amount']]];
                $totals=['total_amount'=>(int)$p['settled_amount'],'classification'=>'penalty - not food-sale revenue'];
            }
            $buyer=$p['order_id']===null?null:$this->db->one('SELECT buyer_ciphertext FROM invoice_buyers WHERE order_id=?',[$p['order_id']]);
            $snapshot=['schema_version'=>2,'invoice_number'=>$number,'invoice_id'=>$id,'payment_id'=>$payment,'business_name'=>$profile['business_name'],'business_address'=>$profile['business_address'],'tin'=>$profile['tin'],'billing_mode'=>$profile['mode'],'document_kind'=>Billing::isCustomerSummary($profile)?'customer_summary':'invoice','tax_status'=>$profile['tax_status']??'configured','profile_version'=>$profile['version'],'currency'=>$profile['currency'],'billing_profile'=>$profile,
                'transaction_at'=>$p['created_at'],'issued_at'=>$this->clock->now(),'cashier'=>$cashier['full_name'],'order_id'=>$p['order_id'],'penalty_id'=>$p['penalty_id'],'items'=>$lines,'discounts'=>$discounts,'tax_totals'=>$totals,
                'buyer_ciphertext'=>$buyer['buyer_ciphertext']??null,'withholding_tax'=>0,'total_due'=>(int)$p['settled_amount'],'method'=>$p['method'],'tender'=>(int)$p['amount_paid'],'change'=>(int)$p['change_amount']];
            $json=Crypto::canonical($snapshot);
            $this->db->insert('invoice_snapshots',['id'=>$id,'schema_version'=>2,'payload'=>$json,'payload_hash'=>hash('sha256',$json),'created_at'=>$this->clock->now()]);
            $token=$this->newQr($id);
            $this->audit->record((int)$actor['id'],'invoice.issued','invoice:'.$id,['payment_id'=>$payment,'number'=>$number]);
            return ['invoice_id'=>$id,'invoice_number'=>$number,'qr_secret'=>$token,'replayed'=>false];
        });
    }
    private function newQr(int $invoice):string{
        $token=Crypto::token();
        $this->db->insert('qr_invoice_downloads',['invoice_id'=>$invoice,'token_hash'=>$this->crypto->digest($token),'expires_at'=>$this->clock->after(86400),'created_at'=>$this->clock->now()]);
        return $token;
    }
    public function reissueQr(array $actor,int $id):array{
        $this->gate->check($actor,['cashier','lead','administrator','owner'],true,false,true);
        return $this->db->transaction(function()use($actor,$id){
            $this->gate->check($actor,['cashier','lead','administrator','owner'],true,true,true);
            $this->db->record('sales_invoices',$id,true);
            $this->db->run("UPDATE qr_invoice_downloads SET status='disabled' WHERE invoice_id=? AND status='active'",[$id]);
            $token=$this->newQr($id);
            $this->audit->record((int)$actor['id'],'invoice.qr_rotated','invoice:'.$id);
            return ['qr_secret'=>$token,'expires_hours'=>24];
        });
    }
    public function copy(?array $actor,int $invoice=0,?string $token=null):array{
        $private=$token===null;
        if($token!==null){
            $r=$this->db->one("SELECT * FROM qr_invoice_downloads WHERE token_hash=? AND status='active'",[$this->crypto->digest($token)]);
            Problem::require($r!==null&&!$this->clock->expired($r['expires_at']),'RECEIPT_UNAVAILABLE','Receipt copy unavailable.',404);
            $invoice=(int)$r['invoice_id'];
        }
        else{
            Problem::require($actor!==null,'LOGIN_REQUIRED','Sign in to view invoices.',401);
            $this->gate->check($actor,['cashier','lead','administrator','owner'],false,false,true);
        }
        $s=$this->db->record('invoice_snapshots',$invoice);
        Problem::require(hash_equals($s['payload_hash'],hash('sha256',$s['payload'])),'INVOICE_INTEGRITY','Invoice integrity check failed.',503);
        $data=json_decode($s['payload'],true,128,JSON_THROW_ON_ERROR);
        // Schema 1 omitted the full profile from its invoice JSON. Read the original
        // payment's frozen profile; never use today's settings or rewrite its hash.
        if((int)($data['schema_version']??1)===1&&!isset($data['billing_profile'])){
            $issued=$this->db->record('sales_invoices',$invoice);
            Problem::require((int)$issued['payment_id']===(int)$data['payment_id'],'INVOICE_INTEGRITY','The preserved invoice payment does not match.',503);
            $payment=$this->db->record('payments',(int)$data['payment_id']);
            $profile=json_decode($payment['billing_profile'],true,32,JSON_THROW_ON_ERROR);
            Problem::require(is_array($profile)&&array_key_exists('vat_registered',$profile)&&in_array((int)$profile['vat_registered'],[0,1],true),'INVOICE_PROFILE','The original invoice tax profile is unavailable.',503);
            $data['billing_profile']=$profile;
            $data['transaction_at']=$payment['created_at'];
            $data['legacy_profile']=true;
            $data['registration_status']='legacy_record_not_reverified';
            foreach($data['discounts'] as &$legacyDiscount)if(in_array($legacyDiscount['kind'],['senior','pwd'],true)){
                $gross=(int)$legacyDiscount['eligible_amount'];
                $base=(int)$profile['vat_registered']===1?Decimal::divide($gross*10000,10000+(int)$profile['vat_rate_bps']):$gross;
                $legacyDiscount['vat_removed']=$gross-$base;$legacyDiscount['discount_base']=$base;
            }
            unset($legacyDiscount);
        }
        foreach($data['discounts'] as &$d){
            if($private&&!empty($d['proof_ciphertext']))$d['identity']=json_decode($this->crypto->decrypt($d['proof_ciphertext'],'discount:'.$data['order_id']),true,16,JSON_THROW_ON_ERROR);
            unset($d['proof_ciphertext']);
        }
        unset($d);
        if($private&&!empty($data['buyer_ciphertext']))$data['buyer']=json_decode($this->crypto->decrypt($data['buyer_ciphertext'],'invoice-buyer:'.$data['order_id']),true,16,JSON_THROW_ON_ERROR);
        unset($data['buyer_ciphertext']);
        if(!$private)unset($data['buyer'],$data['cashier']);
        $data['privacy_reduced']=!$private;$data['is_reprint']=true;
        return $data;
    }
    public function pdf(?array $actor,int $invoice=0,?string $token=null):array {
        $copy=$this->copy($actor,$invoice,$token);
        $name=preg_replace('/[^A-Za-z0-9_-]/','-',(string)$copy['invoice_number']);
        return ['bytes'=>InvoiceDocument::pdf($copy),'filename'=>(Billing::isCustomerSummary($copy['billing_profile']??[])?'Payment-Summary-':'Invoice-').$name.'.pdf','content_type'=>'application/pdf'];
    }
    public function paidEntitlement(int $order):array{
        $o=$this->db->record('customer_orders',$order);
        $p=$this->db->one("SELECT * FROM payments WHERE order_id=? AND status='completed'",[$order]);
        Problem::require($o['status']==='paid'&&$p!==null,'UNPAID','A paid Unli order is required.',409);
        return ['order'=>$o,'payment'=>$p,'service_hold'=>(bool)$o['service_hold']];
    }
    public function paymentEdit(array $actor,array $data):array{
        $this->gate->check($actor,['owner'],true);
        $id=Input::id($data['id']??0);
        $v=Input::integer($data['version']??0,1);
        $payload=['method'=>Input::choice($data['method']??'',['cash','gcash','card']),'amount'=>(string)($data['amount']??''),'merchant_reference'=>(string)($data['merchant_reference']??'')];
        $amount=Decimal::parse($payload['amount']);
        return $this->db->transaction(function()use($actor,$id,$v,$payload,$amount,$data){
            $this->gate->check($actor,['owner'],true,true);
            $a=$this->gov->consume($actor,Input::id($data['approval_id']??0),'payment.edit',$id,$v,$payload);
            $day=$this->openDay(true);
            $p=$this->db->record('payments',$id,true);
            Input::version($p,$v);
            Problem::require(!$this->db->one('SELECT id FROM sales_invoices WHERE payment_id=?',[$id])&&!(int)$p['reporting_locked']&&!(int)$p['refund_guard']&&(int)$day['id']===(int)$p['business_day_id'],'PAYMENT_LOCKED','Issued or reported payments require a separate financial adjustment.',409);
            $due=(int)$p['settled_amount'];
            Problem::require($amount>=$due&&($payload['method']==='cash'||($amount===$due&&$payload['merchant_reference']!==''&&($data['merchant_verified']??false)===true)),'PAYMENT','Verify the exact corrected payment.');
            $new=['method'=>$payload['method'],'amount_paid'=>$amount,'change_amount'=>$payload['method']==='cash'?$amount-$due:0,'merchant_reference'=>$payload['method']==='cash'?null:$payload['method'].':'.$payload['merchant_reference'],'record_version'=>$v+1];
            $this->db->update('payments',$id,$new);
            $this->db->insert('payment_adjustment_logs',['payment_id'=>$id,'adjusted_by'=>$actor['id'],'approval_id'=>$a['id'],'old_values'=>Crypto::canonical(array_intersect_key($p,$new)),'new_values'=>Crypto::canonical($new),'reason'=>$a['reason'],'created_at'=>$this->clock->now()]);
            if($new['method']!==$p['method']){
                $this->entry((int)$day['id'],$id,null,'tender_out',$p['method'],-$due,'edit-out:'.$a['id']);
                $this->entry((int)$day['id'],$id,null,'tender_in',$new['method'],$due,'edit-in:'.$a['id']);
            }
            $this->audit->record((int)$actor['id'],'payment.corrected','payment:'.$id,['approval_id'=>$a['id']]);
            return ['message'=>'Pre-invoice correction recorded with its audit history.'];
        });
    }
}
