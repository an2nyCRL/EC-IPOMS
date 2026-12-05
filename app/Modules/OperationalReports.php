<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Database,Clock,Input,Problem,Audit,Crypto};
use Eclissi\Security\Gate;

/** Read-only business snapshots, followed by a separate generation audit entry. */
final class OperationalReports {
    private const ROW_LIMIT=20000;
    private const TYPES=['sales','transactions','inventory','session','activity','flavor_demand'];
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Audit $audit){}

    public function options(array $actor):array {
        $u=$this->gate->check($actor,['owner','lead','inventory','inventory_viewer'],false,false,true);
        $all=in_array($u['role'],['owner','lead'],true);
        return ['types'=>$all?array_values(array_diff(self::TYPES,['flavor_demand'])):['inventory'],
            'employees'=>$this->db->rows('SELECT s.id,s.full_name,CASE WHEN s.is_owner=1 THEN ? ELSE r.name END AS role_name,s.status FROM staff s JOIN roles r ON r.id=s.role_id ORDER BY s.full_name,s.id',[Gate::LABELS['owner']]),
            'date'=>$this->clock->date(),'timezone'=>'Asia/Manila','max_days'=>367];
    }

    public function generate(array $actor,array $data):array {
        Input::exactKeys($data,['type','from','to','employee_id']);
        $type=Input::choice($data['type']??'sales',self::TYPES);
        $u=$this->gate->check($actor,$type==='inventory'?['owner','lead','inventory','inventory_viewer']:['owner','lead'],false,false,true);
        $from=Input::date($data['from']??$this->clock->date());
        $to=Input::date($data['to']??$from);
        Problem::require($from<=$to&&(strtotime($to)-strtotime($from))<=366*86400,'DATE_RANGE','Choose a date range of 367 days or less.');
        $employee=empty($data['employee_id'])?null:Input::id($data['employee_id']);
        $staff=$employee?$this->db->one('SELECT id,full_name FROM staff WHERE id=?',[$employee]):null;
        Problem::require($employee===null||$staff!==null,'EMPLOYEE','Select a valid staff member.');
        $zone=new \DateTimeZone('Asia/Manila');$utc=new \DateTimeZone('UTC');
        $start=(new \DateTimeImmutable($from.' 00:00:00',$zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        $end=(new \DateTimeImmutable($to.' 00:00:00',$zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $generatedAt=$this->clock->now();
        $report=$this->db->snapshot(fn()=>match($type){
            'sales'=>$this->sales($from,$to,$employee),
            'transactions'=>$this->transactions($from,$to,$start,$end,$employee),
            'inventory'=>$this->inventory($start,$end,$employee,$generatedAt),
            'session'=>$this->sessions($start,$end,$employee),
            'activity'=>$this->activityReport($start,$end,$employee,$u['role']==='owner'),
            'flavor_demand'=>$this->flavors($start,$end,$employee)
        });
        $result=[...$report,'type'=>$type,'from'=>$from,'to'=>$to,'generated_at'=>$generatedAt,
            'generated_by'=>['id'=>(int)$u['id'],'name'=>$u['full_name']],
            'employee_id'=>$employee,'employee_name'=>$staff['full_name']??'All staff',
            'timezone'=>'Asia/Manila','units'=>['money'=>'integer centavos','inventory'=>'1/10,000 base unit','duration_seconds'=>'seconds']];
        $this->db->transaction(function()use($u,$type,$from,$to,$employee,$result){
            $this->db->insert('report_logs',['generated_by'=>$u['id'],'report_type'=>$type,'date_from'=>$from,'date_to'=>$to,'snapshot_json'=>Crypto::canonical($result),'created_at'=>$this->clock->now()]);
            $this->audit->record((int)$u['id'],'report.generated','report:'.$type,['from'=>$from,'to'=>$to,'employee_id'=>$employee]);
        });
        return $result;
    }

    private function rows(string $sql,array $params=[]):array {
        $rows=$this->db->rows($sql.' LIMIT '.(self::ROW_LIMIT+1),$params);
        Problem::require(count($rows)<=self::ROW_LIMIT,'REPORT_SIZE','This report has more than 20,000 rows. Choose a shorter date range or a staff member.');
        return $rows;
    }
    private static function column(string $key,string $label,?string $unit=null):array {
        return $unit===null?['key'=>$key,'label'=>$label]:['key'=>$key,'label'=>$label,'unit'=>$unit];
    }
    private static function section(string $title,array $columns,array $rows,string $note=''):array {
        return ['title'=>$title,'columns'=>$columns,'rows'=>$rows,'note'=>$note];
    }
    private function ledgerJoins():string {
        $target=$this->db->driver->dialect()==='mysql'?"CONCAT('adjustment:',a.id)":"'adjustment:' || a.id";
        return "FROM financial_entries e JOIN business_days d ON d.id=e.day_id JOIN payments p ON p.id=e.payment_id
            LEFT JOIN financial_adjustments a ON a.id=e.adjustment_id
            LEFT JOIN audit_events ae ON ae.id=(SELECT MAX(ax.id) FROM audit_events ax WHERE ax.action='adjustment.settled' AND ax.target=$target)
            LEFT JOIN staff executor ON executor.id=COALESCE(ae.actor_id,a.recorded_by,p.cashier_id)";
    }
    private function ledgerFilter(string $from,string $to,?int $employee):array {
        return ['d.business_date>=? AND d.business_date<=?'.($employee?' AND COALESCE(ae.actor_id,a.recorded_by,p.cashier_id)=?':''),[$from,$to,...($employee?[$employee]:[])]];
    }

    private function sales(string $from,string $to,?int $employee):array {
        [$where,$params]=$this->ledgerFilter($from,$to,$employee);
        $rows=$this->rows('SELECT d.business_date,e.type,e.method,COUNT(*) AS event_count,SUM(e.amount) AS amount '.$this->ledgerJoins().' WHERE '.$where.' GROUP BY d.business_date,e.type,e.method ORDER BY d.business_date,e.type,e.method',$params);
        $summary=['food_collections'=>0,'penalty_collections'=>0,'refunds'=>0,'food_refunds'=>0,'penalty_refunds'=>0,'net_receipts'=>0,'sale_transaction_count'=>0,'gross_food_amount'=>0,'statutory_discounts'=>0,'promotion_discounts'=>0,'vat_removed'=>0,'vatable_sales'=>0,'vat_amount'=>0,'vat_exempt_sales'=>0,'non_vat_sales'=>0,'customer_summary_sales'=>0,'food_sales_before_statutory_discount_ex_vat'=>0,'by_method'=>['cash'=>0,'gcash'=>0,'card'=>0]];
        $methods=[];
        foreach($rows as $r){
            $amount=(int)$r['amount'];$summary['net_receipts']+=$amount;$summary['by_method'][$r['method']]=($summary['by_method'][$r['method']]??0)+$amount;
            $methods[$r['method']]??=['method'=>$r['method'],'food_collections'=>0,'penalty_collections'=>0,'refunds'=>0,'corrections'=>0,'net_receipts'=>0];
            $methods[$r['method']]['net_receipts']+=$amount;
            if($r['type']==='sale'){$summary['food_collections']+=$amount;$summary['sale_transaction_count']+=(int)$r['event_count'];$methods[$r['method']]['food_collections']+=$amount;}
            elseif($r['type']==='penalty'){$summary['penalty_collections']+=$amount;$methods[$r['method']]['penalty_collections']+=$amount;}
            elseif($r['type']==='refund'){$summary['refunds']+=$amount;$methods[$r['method']]['refunds']+=$amount;}
            else $methods[$r['method']]['corrections']+=$amount;
        }
        foreach($this->db->rows('SELECT CASE WHEN p.order_id IS NULL THEN 0 ELSE 1 END AS food,SUM(e.amount) AS amount '.$this->ledgerJoins()." WHERE $where AND e.type='refund' GROUP BY CASE WHEN p.order_id IS NULL THEN 0 ELSE 1 END",$params) as $r)$summary[(int)$r['food']===1?'food_refunds':'penalty_refunds']+=(int)$r['amount'];
        $paidParams=[$from,$to,...($employee?[$employee]:[])];
        $paidWhere='d.business_date>=? AND d.business_date<=?'.($employee?' AND p.cashier_id=?':'');
        $orders=$this->rows("SELECT o.tax_json,p.billing_profile,COALESCE(x.special_discount,0) AS legacy_special_discount,COALESCE(x.promo_discount,0) AS legacy_promo_discount
            FROM payments p JOIN customer_orders o ON o.id=p.order_id JOIN business_days d ON d.id=p.business_day_id
            LEFT JOIN (SELECT order_id,SUM(CASE WHEN kind IN ('senior','pwd') THEN applied_amount ELSE 0 END) AS special_discount,SUM(CASE WHEN kind NOT IN ('senior','pwd') THEN applied_amount ELSE 0 END) AS promo_discount FROM order_discounts GROUP BY order_id) x ON x.order_id=o.id
            WHERE $paidWhere ORDER BY p.id",$paidParams);
        foreach($orders as $o){
            $tax=json_decode($o['tax_json'],true,32,JSON_THROW_ON_ERROR);$profile=json_decode($o['billing_profile'],true,32,JSON_THROW_ON_ERROR);
            $summary['gross_food_amount']+=(int)($tax['subtotal']??0);
            $special=(int)($tax['statutory_discount']??$o['legacy_special_discount']);
            $summary['statutory_discounts']+=$special;$summary['promotion_discounts']+=(int)($tax['promotion_discount']??$o['legacy_promo_discount']);
            foreach(['vat_removed','vatable_sales','vat_amount']as $field)$summary[$field]+=(int)($tax[$field]??0);
            if(Billing::isCustomerSummary($profile)&&!Billing::isNonVatCustomerSummary($profile))$summary['customer_summary_sales']+=(int)($tax['unclassified_sales']??$tax['total_amount']??0);
            elseif((int)($profile['vat_registered']??0)===1)$summary['vat_exempt_sales']+=(int)($tax['vat_exempt_sales']??0);
            else $summary['non_vat_sales']+=(int)($tax['non_vat_sales']??$tax['total_amount']??0);
            $summary['food_sales_before_statutory_discount_ex_vat']+=(int)($tax['sales_before_statutory_discount_ex_vat']??((int)($tax['total_amount']??0)-(int)($tax['vat_amount']??0)+$special));
        }
        $summary['gross_sales']=$summary['gross_food_amount'];
        $summary['discounts']=$summary['statutory_discounts']+$summary['promotion_discounts'];
        $summary['net_sales']=$summary['food_collections']+$summary['food_refunds'];
        $summary['average_order']=$summary['sale_transaction_count']?(int)round($summary['food_collections']/$summary['sale_transaction_count']):0;
        $items=$this->rows("SELECT i.menu_item_id,i.name,SUM(i.quantity) AS quantity,SUM(i.line_total) AS gross_amount
            FROM order_items i JOIN payments p ON p.order_id=i.order_id JOIN business_days d ON d.id=p.business_day_id
            WHERE $paidWhere GROUP BY i.menu_item_id,i.name ORDER BY gross_amount DESC,i.name",$paidParams);
        $c=fn($k,$l,$u=null)=>self::column($k,$l,$u);
        return ['title'=>'Sales summary','rows'=>$rows,'columns'=>[$c('business_date','Business date'),$c('type','Entry'),$c('method','Payment method'),$c('event_count','Events','count'),$c('amount','Amount','money')],
            'summary'=>$summary,'sections'=>[
                self::section('Payment methods',[$c('method','Method'),$c('food_collections','Food and drinks','money'),$c('penalty_collections','Penalties','money'),$c('refunds','Refunds','money'),$c('corrections','Tender corrections','money'),$c('net_receipts','Net receipts','money')],array_values($methods)),
                self::section('Items sold',[$c('name','Item'),$c('quantity','Quantity','count'),$c('gross_amount','Gross menu amount','money')],$items,'Paid order items at their saved prices, before order discounts and later refunds. These figures are sales, not profit.')],
            'scope'=>'Business dates in Asia/Manila. Food and drink sales exclude penalties. Refunds are recorded on their settlement date; tender corrections move money between methods without creating another sale. Opening cash is not revenue.',
            'employee_scope'=>'Sales are attributed to the staff member who received payment. Refunds and tender corrections are attributed to the staff member who posted their settlement. Average order is food collections divided by paid orders, before later refunds.'];
    }

    private function transactions(string $from,string $to,string $start,string $end,?int $employee):array {
        [$where,$params]=$this->ledgerFilter($from,$to,$employee);
        $rows=$this->rows("SELECT e.id,e.created_at,d.business_date,e.type,e.method,e.amount,p.id AS payment_id,p.order_id,
            o.created_at AS order_created_at,creator.full_name AS order_created_by,receiver.full_name AS payment_received_by,
            COALESCE(executor.full_name,'System') AS action_by,COALESCE(a.settlement_reference,p.merchant_reference,'') AS reference,
            COALESCE(a.reason,'') AS reason,inv.invoice_number
            ".$this->ledgerJoins()." LEFT JOIN customer_orders o ON o.id=p.order_id LEFT JOIN staff creator ON creator.id=o.cashier_id
            JOIN staff receiver ON receiver.id=p.cashier_id LEFT JOIN sales_invoices inv ON inv.payment_id=p.id
            WHERE $where ORDER BY e.created_at,e.id",$params);
        $c=fn($k,$l,$u=null)=>self::column($k,$l,$u);
        $cancelled=$this->activityRows($start,$end,$employee,['order.cancelled']);
        return ['title'=>'Transactions and exceptions','rows'=>$rows,'summary'=>null,
            'columns'=>[$c('created_at','Posted at','datetime'),$c('order_id','Order'),$c('payment_id','Payment'),$c('invoice_number','Receipt'),$c('type','Entry'),$c('method','Method'),$c('amount','Amount','money'),$c('order_created_by','Order entered by'),$c('payment_received_by','Payment received by'),$c('action_by','Entry posted by'),$c('reference','Reference'),$c('reason','Reason')],
            'sections'=>[self::section('Cancelled orders',self::activityColumns(),$cancelled,'Unpaid cancellations do not reduce collected sales.')],
            'scope'=>'One row per posted financial entry. The original order creator and receiving cashier remain visible when another staff member handles a later correction or refund.',
            'employee_scope'=>'The staff filter selects the person who posted each financial entry or cancelled an order.'];
    }

    private function inventory(string $start,string $end,?int $employee,string $generatedAt):array {
        $rows=$this->rows("SELECT i.id,i.name,i.unit,i.current_stock,i.reorder_level,
            COALESCE(SUM(CASE WHEN t.created_at<? THEN t.quantity_delta ELSE 0 END),0) AS opening_q4,
            COALESCE(SUM(CASE WHEN t.created_at>=? AND t.created_at<? AND t.type='purchase' THEN t.quantity_delta ELSE 0 END),0) AS received_q4,
            COALESCE(SUM(CASE WHEN t.created_at>=? AND t.created_at<? AND t.type='usage' THEN -t.quantity_delta ELSE 0 END),0) AS usage_q4,
            COALESCE(SUM(CASE WHEN t.created_at>=? AND t.created_at<? AND t.type='waste' THEN -t.quantity_delta ELSE 0 END),0) AS waste_q4,
            COALESCE(SUM(CASE WHEN t.created_at>=? AND t.created_at<? AND t.type NOT IN ('purchase','usage','waste') THEN t.quantity_delta ELSE 0 END),0) AS other_q4,
            COALESCE(SUM(CASE WHEN t.created_at>=? AND t.created_at<? THEN t.quantity_delta ELSE 0 END),0) AS movement_q4,
            COALESCE(SUM(CASE WHEN t.created_at<? THEN t.quantity_delta ELSE 0 END),0) AS ending_q4
            FROM inventory_items i LEFT JOIN inventory_transactions t ON t.inventory_id=i.id
            GROUP BY i.id,i.name,i.unit,i.current_stock,i.reorder_level ORDER BY i.name,i.id",[$start,$start,$end,$start,$end,$start,$end,$start,$end,$start,$end,$end]);
        $details=$this->rows("SELECT t.id,t.created_at,i.name,i.unit,t.type,t.quantity_delta,t.balance_after,t.recorded_by AS recorded_by_id,s.full_name AS recorded_by,t.remarks
            FROM inventory_transactions t JOIN inventory_items i ON i.id=t.inventory_id JOIN staff s ON s.id=t.recorded_by
            WHERE t.created_at>=? AND t.created_at<?".($employee?' AND t.recorded_by=?':'').' ORDER BY t.created_at,t.id',[$start,$end,...($employee?[$employee]:[])]);
        $counts=$this->rows("SELECT c.id AS count_id,c.counted_at AS created_at,i.name,i.unit,c.expected_stock AS expected_quantity,c.counted_stock AS counted_quantity,c.variance,c.recorded_by AS recorded_by_id,s.full_name AS recorded_by,c.notes AS reason,
            r.reviewed_by AS reviewed_by_id,reviewer.full_name AS reviewed_by,r.reviewed_at,r.reason AS review_reason,r.transaction_id AS adjustment_transaction_id,
            applied.recorded_by AS applied_by_id,applier.full_name AS applied_by,applied.created_at AS applied_at,applied.quantity_delta AS applied_quantity,
            CASE WHEN r.id IS NULL THEN 'Awaiting review' WHEN r.transaction_id IS NULL THEN 'Reviewed; no correction needed' ELSE 'Correction applied' END AS review_status
            FROM inventory_counts c JOIN inventory_items i ON i.id=c.inventory_id JOIN staff s ON s.id=c.recorded_by
            LEFT JOIN inventory_count_reviews r ON r.count_id=c.id LEFT JOIN staff reviewer ON reviewer.id=r.reviewed_by
            LEFT JOIN inventory_transactions applied ON applied.id=r.transaction_id LEFT JOIN staff applier ON applier.id=applied.recorded_by
            WHERE c.counted_at>=? AND c.counted_at<?".($employee?' AND (c.recorded_by=? OR r.reviewed_by=? OR applied.recorded_by=?)':'').' ORDER BY c.counted_at,c.id',[$start,$end,...($employee?[$employee,$employee,$employee]:[])]);
        $c=fn($k,$l,$u=null)=>self::column($k,$l,$u);
        return ['title'=>'Stock movement and counts','rows'=>$rows,'summary'=>null,'current_snapshot_at'=>$generatedAt,
            'columns'=>[$c('name','Item'),$c('unit','Unit'),$c('opening_q4','Opening at range start','quantity'),$c('received_q4','Received','quantity'),$c('usage_q4','Recorded use','quantity'),$c('waste_q4','Waste','quantity'),$c('other_q4','Other adjustments','quantity'),$c('ending_q4','Ending at range end','quantity')],
            'sections'=>[
                self::section('Movement history',[$c('created_at','Recorded at','datetime'),$c('name','Item'),$c('unit','Unit'),$c('type','Movement'),$c('quantity_delta','Change','quantity'),$c('balance_after','Balance after','quantity'),$c('recorded_by','Recorded by'),$c('recorded_by_id','Employee ID','count'),$c('remarks','Reason / reference')],$details),
                self::section('Physical counts',[$c('count_id','Count ID','count'),$c('created_at','Counted at','datetime'),$c('name','Item'),$c('unit','Unit'),$c('expected_quantity','Expected','quantity'),$c('counted_quantity','Counted','quantity'),$c('variance','Variance','quantity'),$c('recorded_by','Counted by'),$c('recorded_by_id','Counter ID','count'),$c('reason','Count notes'),$c('review_status','Current review status'),$c('reviewed_by','Reviewed by'),$c('reviewed_by_id','Reviewer ID','count'),$c('reviewed_at','Reviewed at','datetime'),$c('review_reason','Review reason'),$c('adjustment_transaction_id','Correction ID','count'),$c('applied_quantity','Correction applied','quantity'),$c('applied_by','Applied by'),$c('applied_by_id','Applier ID','count'),$c('applied_at','Applied at','datetime')],$counts,'Count rows use the selected count dates. Review and correction details show their latest saved state as of '.$generatedAt.' UTC, including reviews made after the selected range. A review with no variance has no stock correction or applied time.'),
                ...$this->inventoryCurrentSections($generatedAt)],
            'scope'=>'Opening + received − recorded use − waste + other adjustments = ending recorded stock for the selected date range. A physical count records an observation; approved corrections are separate movements. The CURRENT sections show batch expiry and reorder needs at generation time, independently of the historical date range. Sales and refills do not automatically deduct ingredients. Earlier saved automatic deductions remain under other adjustments.',
            'employee_scope'=>'Historical balances and CURRENT snapshots include all staff. The staff filter selects movement recorders and counts where the employee counted, reviewed or applied the correction. Count dates determine the physical-count range.'];
    }

    /** Current physical quantities and expiry eligibility follow Inventory and InventoryLots. */
    private function inventoryCurrentSections(string $generatedAt):array {
        $lotService=new InventoryLots($this->db,$this->clock,$this->audit);
        $summaries=$lotService->summaries();$incoming=[];$today=$this->clock->date();
        foreach($this->rows("SELECT l.inventory_id,SUM(l.quantity_ordered-l.quantity_received) AS quantity FROM inventory_purchase_order_lines l JOIN inventory_purchase_orders p ON p.id=l.purchase_order_id WHERE p.status IN ('approved','ordered','partially_received') GROUP BY l.inventory_id")as $row)$incoming[(int)$row['inventory_id']]=(int)$row['quantity'];
        $items=$this->rows("SELECT i.id,i.name,i.unit,i.status,i.current_stock,i.reorder_level,COALESCE(c.expiry_mode,'unreviewed') AS expiry_mode,COALESCE(c.target_stock,0) AS target_stock,s.name AS preferred_supplier,COALESCE(c.lead_time_days,0) AS lead_time_days FROM inventory_items i LEFT JOIN inventory_controls c ON c.inventory_id=i.id LEFT JOIN suppliers s ON s.id=c.preferred_supplier_id ORDER BY i.name,i.id");
        foreach($items as &$item){
            $id=(int)$item['id'];
            $totals=$summaries[$id]??['allocated_stock'=>0,'expired_stock'=>0,'unknown_expiry_stock'=>0,'undated_stock'=>0,'expiring_stock'=>0,'next_expiry'=>null];
            $totals['unallocated_stock']=max(0,(int)$item['current_stock']-$totals['allocated_stock']);
            $totals['unknown_expiry_stock']+=$totals['unallocated_stock'];$totals['undated_stock']+=$totals['unallocated_stock'];
            $totals['usable_stock']=max(0,(int)$item['current_stock']-$totals['expired_stock']-($item['expiry_mode']==='required'?$totals['undated_stock']:$totals['unknown_expiry_stock']));
            $totals['incoming_stock']=$incoming[$id]??0;
            $totals['suggested_order']=((int)$item['reorder_level']>0&&$totals['usable_stock']<=(int)$item['reorder_level'])?max(0,(int)$item['target_stock']-$totals['usable_stock']-$totals['incoming_stock']):0;
            $item=array_merge($item,$totals);
        }unset($item);
        $batches=$this->rows("SELECT l.id AS lot_id,l.inventory_id,i.name,i.unit,i.status AS item_status,l.lot_code,l.expiry_status,l.expires_on,l.received_on,l.quantity_remaining,COALESCE(c.expiry_mode,'unreviewed') AS expiry_mode,l.created_by AS recorded_by_id,creator.full_name AS recorded_by,l.updated_by AS updated_by_id,updater.full_name AS updated_by,l.updated_at FROM inventory_lots l JOIN inventory_items i ON i.id=l.inventory_id LEFT JOIN inventory_controls c ON c.inventory_id=i.id JOIN staff creator ON creator.id=l.created_by JOIN staff updater ON updater.id=l.updated_by WHERE l.quantity_remaining>0 ORDER BY i.name,CASE WHEN l.expires_on IS NULL THEN 1 ELSE 0 END,l.expires_on,l.id");
        foreach($batches as &$batch){
            $expired=$batch['expires_on']!==null&&$batch['expires_on']<$today;
            $unknown=$batch['expiry_status']==='unknown'||($batch['expiry_mode']==='required'&&$batch['expiry_status']!=='dated');
            $usable=!$expired&&!$unknown;
            $batch['usable']=$usable?'Yes':'No';$batch['usable_quantity']=$usable?(int)$batch['quantity_remaining']:0;
            $batch['expiry_check']=$expired?'Expired':($unknown?'Needs expiry review':($batch['expires_on']===$today?'Expires today':($batch['expiry_status']==='none'?'No expiry':'Within expiry')));
        }unset($batch);
        $c=fn($k,$l,$u=null)=>self::column($k,$l,$u);
        $note='CURRENT snapshot as of '.$generatedAt.' UTC; expiry is checked against '.$today.' in Asia/Manila. This includes current stock from all staff, independently of the selected historical date range and employee filter.';
        return [
            self::section('CURRENT stock and reorder snapshot',[$c('name','Item'),$c('unit','Unit'),$c('status','Item status'),$c('current_stock','Physical on hand','quantity'),$c('usable_stock','Usable stock','quantity'),$c('expired_stock','Expired','quantity'),$c('unknown_expiry_stock','Unknown expiry','quantity'),$c('unallocated_stock','Without batch details','quantity'),$c('next_expiry','Next expiry'),$c('reorder_level','Low-stock alert','quantity'),$c('target_stock','Target stock','quantity'),$c('incoming_stock','Incoming','quantity'),$c('suggested_order','Suggested order','quantity'),$c('preferred_supplier','Preferred supplier'),$c('lead_time_days','Delivery lead days','count')],$items,$note.' Incoming includes only the outstanding quantities of approved, ordered and partly received purchase orders. Suggested order is calculated when usable stock reaches the alert: target minus usable stock minus incoming, with a minimum of zero.'),
            self::section('CURRENT batch expiry snapshot',[$c('name','Item'),$c('unit','Unit'),$c('lot_id','Batch ID','count'),$c('lot_code','Batch / lot number'),$c('received_on','Received on'),$c('expires_on','Expiry date'),$c('quantity_remaining','Remaining','quantity'),$c('usable','Expiry permits use'),$c('usable_quantity','Usable quantity','quantity'),$c('expiry_check','Expiry check'),$c('recorded_by','Batch recorded by'),$c('recorded_by_id','Recorder ID','count'),$c('updated_by','Last updated by'),$c('updated_by_id','Updater ID','count'),$c('updated_at','Updated at','datetime')],$batches,$note.' Remaining recorded batches only. Expired or unverified batches cannot be used in preparation. Items requiring expiry tracking also need a dated batch. Unallocated existing balances appear under Without batch details in the stock snapshot; no batch date is invented.')
        ];
    }

    private function sessions(string $start,string $end,?int $employee):array {
        $rows=$this->rows("SELECT s.id,s.order_id,s.table_id,t.table_number,s.participants,s.status,s.start_time,s.deadline,s.end_time,s.released_at,
            b.status AS initial_status,b.expected_pieces AS initial_pieces,creator.full_name AS order_created_by,starter.full_name AS started_by,
            (SELECT COUNT(*) FROM refill_requests r WHERE r.session_id=s.id) AS refill_count,
            (SELECT COALESCE(SUM(rf.pieces),0) FROM refill_requests r JOIN refill_flavors rf ON rf.refill_id=r.id WHERE r.session_id=s.id) AS requested_refill_pieces,
            (SELECT COALESCE(SUM(rf.pieces),0) FROM refill_requests r JOIN refill_flavors rf ON rf.refill_id=r.id WHERE r.session_id=s.id AND r.status='completed') AS served_refill_pieces,
            (SELECT COALESCE(SUM(p.penalty_amount),0) FROM leftover_penalties p WHERE p.session_id=s.id AND p.status='assessed') AS unpaid_penalty_amount,
            (SELECT COALESCE(SUM(p.penalty_amount),0) FROM leftover_penalties p WHERE p.session_id=s.id AND p.status='paid') AS paid_penalty_amount
            FROM dining_sessions s JOIN dining_tables t ON t.id=s.table_id JOIN customer_orders o ON o.id=s.order_id
            LEFT JOIN initial_batches b ON b.session_id=s.id JOIN staff creator ON creator.id=o.cashier_id LEFT JOIN staff starter ON starter.id=s.started_by
            WHERE o.created_at>=? AND o.created_at<?".($employee?' AND o.cashier_id=?':'').' ORDER BY s.id',[$start,$end,...($employee?[$employee]:[])]);
        foreach($rows as &$r){
            $effective=$r['end_time']??(($r['deadline']!==null&&$this->clock->expired($r['deadline']))?$r['deadline']:$this->clock->now());
            $r['duration_seconds']=$r['start_time']===null?0:max(0,strtotime($effective.' UTC')-strtotime($r['start_time'].' UTC'));
            if($r['status']==='active'&&$this->clock->expired($r['deadline']))$r['status']='ended';
            $r['initial_served_pieces']=$r['initial_status']==='served'?(int)$r['initial_pieces']:0;
        }unset($r);
        $flavors=$this->flavors($start,$end,$employee);
        $visits=$this->rows("SELECT v.id,t.table_number,v.status,v.opened_at,v.closed_at,op.full_name AS opened_by,cl.full_name AS closed_by,
            (SELECT COUNT(*) FROM table_visit_orders x WHERE x.visit_id=v.id) AS order_count
            FROM table_visits v JOIN dining_tables t ON t.id=v.table_id JOIN staff op ON op.id=v.opened_by LEFT JOIN staff cl ON cl.id=v.closed_by
            WHERE v.opened_at>=? AND v.opened_at<?".($employee?' AND v.opened_by=?':'').' ORDER BY v.opened_at,v.id',[$start,$end,...($employee?[$employee]:[])]);
        $tickets=$this->rows("SELECT k.id,k.order_id,k.status,k.created_at,k.updated_at,k.served_at,k.reason,creator.full_name AS created_by,updater.full_name AS updated_by
            FROM kitchen_order_tickets k JOIN staff creator ON creator.id=k.created_by JOIN staff updater ON updater.id=k.updated_by
            WHERE k.created_at>=? AND k.created_at<?".($employee?' AND k.updated_by=?':'').' ORDER BY k.created_at,k.id',[$start,$end,...($employee?[$employee]:[])]);
        $c=fn($k,$l,$u=null)=>self::column($k,$l,$u);
        return ['title'=>'Dining and kitchen service','rows'=>$rows,'summary'=>null,
            'columns'=>[$c('id','Group'),$c('table_number','Table'),$c('order_id','Order'),$c('participants','Guests','count'),$c('status','Status'),$c('duration_seconds','Duration','seconds'),$c('refill_count','Refill requests','count'),$c('served_refill_pieces','Wing refills served','count'),$c('unpaid_penalty_amount','Unpaid penalties','money'),$c('paid_penalty_amount','Paid penalties','money'),$c('order_created_by','Order entered by'),$c('started_by','Session started by')],
            'sections'=>[
                self::section('Table visits',[$c('id','Visit'),$c('table_number','Table'),$c('status','Status'),$c('order_count','Linked orders','count'),$c('opened_at','Opened','datetime'),$c('opened_by','Opened by'),$c('closed_at','Released','datetime'),$c('closed_by','Released by')],$visits),
                self::section('Regular kitchen orders',[$c('id','Ticket'),$c('order_id','Order'),$c('status','Status'),$c('created_at','Queued','datetime'),$c('created_by','Queued by'),$c('updated_at','Last change','datetime'),$c('updated_by','Last changed by'),$c('served_at','Served','datetime'),$c('reason','Reason')],$tickets),
                self::section('Kitchen and service activity',self::activityColumns(),$this->activityRows($start,$end,$employee,['batch.','refill.','diner.','session.','table.','table_visit.','kitchen.'])),
                self::section('Refill flavor demand',$flavors['columns'],$flavors['rows'],$flavors['scope'])],
            'scope'=>'Groups are selected by order date; their service totals include the saved lifetime of each group. Kitchen activity and refill demand use the action date. Diner contact details are not included.',
            'employee_scope'=>'Unli groups use the order creator; table visits use the opening staff member; regular kitchen tickets use the latest operator. The activity section identifies each actual executor. Refill demand uses the person who requested the refill.'];
    }

    private function flavors(string $start,string $end,?int $employee):array {
        $rows=$this->rows("SELECT f.id AS flavor_id,f.name,r.status,COUNT(rf.id) AS requests,SUM(rf.pieces) AS requested_pieces,
            SUM(CASE WHEN r.status='completed' THEN rf.pieces ELSE 0 END) AS served_pieces
            FROM refill_flavors rf JOIN flavors f ON f.id=rf.flavor_id JOIN refill_requests r ON r.id=rf.refill_id
            WHERE r.created_at>=? AND r.created_at<?".($employee?' AND r.staff_id=?':'').' GROUP BY f.id,f.name,r.status ORDER BY requested_pieces DESC,f.id,r.status',[$start,$end,...($employee?[$employee]:[])]);
        return ['title'=>'Refill flavor demand','rows'=>$rows,'summary'=>null,'sections'=>[],
            'columns'=>[self::column('name','Flavor'),self::column('status','Status'),self::column('requests','Requests','count'),self::column('requested_pieces','Requested pieces','count'),self::column('served_pieces','Served pieces','count')],
            'scope'=>'Wing-refill flavors only; excludes initial servings, ordinary menu sales and fries side portions. A requested portion is only counted as served after kitchen completion.',
            'employee_scope'=>'The staff filter selects the person who requested the refill.'];
    }

    private function activityReport(string $start,string $end,?int $employee,bool $owner):array {
        return ['title'=>'Staff activity','rows'=>$this->activityRows($start,$end,$employee,null,$owner),'columns'=>self::activityColumns(),'summary'=>null,'sections'=>[],
            'scope'=>'Recorded order, payment, kitchen, table, inventory, purchasing, menu and closing actions.'.($owner?' Includes owner invitations, owner access changes, staff access decisions, receipt settings and payment QR changes.':' Owner and staff access decisions, receipt settings and payment QR changes are visible only to Business Owners.').' Staff names come from the authenticated account that executed the action. Automatic timer events are marked System. Account secrets and personal contact details are excluded.',
            'employee_scope'=>'The staff filter selects the person who performed the action.'];
    }
    private static function activityColumns():array {
        return [self::column('created_at','Time','datetime'),self::column('actor_name','Performed by'),self::column('actor_id','Staff ID'),self::column('action_label','Action'),self::column('target','Record'),self::column('reason','Reason'),self::column('details','Details')];
    }
    private function activityRows(string $start,string $end,?int $employee,?array $actions=null,bool $ownerAccess=false):array {
        // Keep historical prefixes, and include the event names actually emitted
        // by current purchasing, catalog and individual-diner operations.
        $actions??=['order.','payment.','invoice.issued','discount.','session.','table.','table_session.','table_visit.','kitchen.','batch.','refill.','diner.','inventory.','supplier.','purchasing.','purchase_order.','purchase.','category.','catalog.','flavor.','menu-category.','day.','adjustment.','penalty.','menu.'];
        if($ownerAccess)$actions=[...$actions,'owner.','staff.','billing.','payment_qr.'];
        $clauses=[];$params=[$start,$end,...($employee?[$employee]:[])];
        foreach($actions as $action){$prefix=str_ends_with($action,'.');$clauses[]=$prefix?'a.action LIKE ?':'a.action=?';$params[]=$prefix?$action.'%':$action;}
        $rows=$this->rows("SELECT a.id,a.created_at,a.actor_id,COALESCE(s.full_name,'System') AS actor_name,a.action,a.target,a.payload
            FROM audit_events a LEFT JOIN staff s ON s.id=a.actor_id WHERE a.created_at>=? AND a.created_at<?".($employee?' AND a.actor_id=?':'').' AND ('.implode(' OR ',$clauses).') ORDER BY a.created_at,a.id',$params);
        $approvals=[];
        foreach($rows as &$r){
            $payload=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);$r['reason']=(string)($payload['reason']??$payload['remarks']??'');
            if($r['reason']===''&&!empty($payload['approval_id'])){
                $aid=(int)$payload['approval_id'];
                if(!array_key_exists($aid,$approvals))$approvals[$aid]=$this->db->one('SELECT reason FROM approval_requests WHERE id=?',[$aid])['reason']??'';
                $r['reason']=$approvals[$aid];
            }
            $labels=['order.created'=>'Order created','order.cancelled'=>'Order cancelled','order.edited'=>'Order edited','payment.completed'=>'Payment received','payment.corrected'=>'Payment corrected','batch.flavors_set'=>'Initial flavors selected','batch.in_progress'=>'Initial batch started','batch.ready'=>'Initial batch ready','batch.served'=>'Initial batch served','refill.created'=>'Refill requested','refill.in_progress'=>'Refill started','refill.completed'=>'Refill served','refill.cancelled'=>'Refill cancelled','diner.initial_handoff'=>'Initial serving handed over','inventory.received'=>'Stock received','inventory.usage'=>'Stock used','inventory.waste'=>'Waste recorded','inventory.counted'=>'Stock counted','inventory.adjusted'=>'Stock corrected','table.released'=>'Table released','day.opened'=>'Business day opened','day.closed'=>'Business day closed'];
            $labels+=['owner.bootstrap_completed'=>'First owner account created','owner.invited'=>'Owner invitation sent','owner.invitation_resent'=>'Owner invitation resent','owner.invitation_revoked'=>'Owner invitation revoked','owner.accepted'=>'Owner invitation accepted','owner.demoted'=>'Owner access removed','owner.deactivated'=>'Owner account deactivated','staff.approve'=>'Employee access approved','staff.reject'=>'Employee registration rejected','staff.deactivate'=>'Employee account deactivated','staff.reactivate'=>'Employee account reactivated','staff.role'=>'Employee role changed'];
            $labels+=['purchasing.draft_saved'=>'Purchase request saved','purchasing.submit'=>'Purchase request submitted','purchasing.approve'=>'Purchase request approved','purchasing.reject'=>'Purchase request rejected','purchasing.order'=>'Purchase order placed','purchasing.cancel'=>'Purchase order cancelled','purchasing.received'=>'Purchase delivery received','category.saved'=>'Inventory category saved','menu-category.saved'=>'Menu category saved','catalog.menu_saved'=>'Menu item saved','catalog.availability_changed'=>'Menu availability changed','catalog.portion_saved'=>'Service portion saved','flavor.saved'=>'Flavor saved','diner.roster_registered'=>'Diners registered','diner.name_corrected'=>'Diner name corrected','diner.ended'=>'Diner finished','diner.expired'=>'Diner time ended','payment_qr.updated'=>'Payment QR updated','payment_qr.removed'=>'Payment QR removed','billing.settings_updated'=>'Receipt settings updated','billing.customer_summary_updated'=>'Payment summary settings updated'];
            $r['action_label']=$labels[$r['action']]??ucfirst(str_replace(['.','_'],' ',$r['action']));
            $details=[];
            foreach(['total'=>'Total','settled'=>'Paid','amount'=>'Amount','estimated_total_centavos'=>'Estimated order total','quantity_q4'=>'Quantity','delta_q4'=>'Stock change','counted_q4'=>'Counted stock','variance_q4'=>'Stock variance','quantity'=>'Quantity','pieces'=>'Pieces','service_kind'=>'Service','table_id'=>'Table ID','session_id'=>'Group ID','payment_id'=>'Payment ID','internal_reference'=>'Receipt reference','reference'=>'Purchase reference','receipt_id'=>'Delivery ID','supplier_id'=>'Supplier ID','status'=>'Status']as $key=>$label){
                if(!isset($payload[$key])||!is_scalar($payload[$key]))continue;
                $v=$payload[$key];
                if(in_array($key,['total','settled','amount','estimated_total_centavos'],true)&&is_numeric($v))$v='PHP '.number_format((int)$v/100,2,'.',',');
                elseif(str_ends_with($key,'_q4')&&is_numeric($v))$v=rtrim(rtrim(number_format((int)$v/10000,4,'.',''),'0'),'.');
                $details[]=$label.': '.(string)$v;
            }
            if($ownerAccess&&(str_starts_with($r['action'],'owner.')||str_starts_with($r['action'],'staff.'))){
                foreach(['staff_id'=>'Affected staff ID','invitation_id'=>'Invitation ID','invited_by'=>'Invited by staff ID']as $key=>$label)if(isset($payload[$key])&&is_numeric($payload[$key]))$details[]=$label.': '.(int)$payload[$key];
                foreach(['from_role'=>'Previous role','to_role'=>'New role']as $key=>$label)if(is_string($payload[$key]??null)&&isset(Gate::LABELS[$payload[$key]]))$details[]=$label.': '.Gate::LABELS[$payload[$key]];
            }
            $r['details']=implode('; ',$details);unset($r['payload']);
        }unset($r);
        return $rows;
    }
}
