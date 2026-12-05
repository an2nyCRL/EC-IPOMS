<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Decimal,Input,Problem,Audit,Crypto};
use Eclissi\Security\{Gate,Governance};
/** Report previews never acquire business locks or finalize a business day. */
final class Reports {
    public function __construct(private Database $db, private Clock $clock, private Gate $gate, private Governance $gov, private Audit $audit) {
    }
    public function dashboard(array $actor): array {
        $u=$this->gate->check($actor,['owner','lead','cashier','kitchen','inventory','inventory_viewer'],false,false,true);
        $day=$this->db->one('SELECT id,business_date,status,record_version FROM business_days WHERE active_slot=1');
        $out=['business_day'=>$day,'server_time'=>$this->clock->now(),'pending_orders'=>0,'active_sessions'=>0,'pending_refills'=>0];
        if(in_array($u['role'],['owner','lead','cashier'],true)) $out['pending_orders']=(int)$this->db->one("SELECT COUNT(*) AS n FROM customer_orders WHERE status='pending'")['n'];
        $out['active_sessions']=(int)$this->db->one("SELECT COUNT(*) AS n FROM dining_sessions WHERE status='active' AND deadline>?",[$this->clock->now()])['n'];
        $out['pending_refills']=(int)$this->db->one("SELECT COUNT(*) AS n FROM refill_requests WHERE status IN ('pending_kitchen','in_progress')")['n'];
        if(in_array($u['role'],['owner','lead','inventory','inventory_viewer'],true))$out['low_stock']=$this->lowStockCount();
        if(in_array($u['role'],['owner','lead'],true)) {
            if((int)$u['is_owner']===1)$out['pending_registrations']=(int)$this->db->one("SELECT COUNT(*) AS n FROM staff WHERE status='pending' AND is_owner=0")['n'];
            $out['sales_today']=$day?(int)$this->db->one("SELECT COALESCE(SUM(amount),0) AS n FROM financial_entries WHERE day_id=? AND type='sale'",[$day['id']])['n']:0;
        }
        return $out;
    }
    private function lowStockCount():int {
        $summary=(new InventoryLots($this->db,$this->clock,$this->audit))->summaries();$count=0;
        foreach($this->db->rows("SELECT i.id,i.current_stock,i.reorder_level,COALESCE(c.expiry_mode,'unreviewed') AS expiry_mode FROM inventory_items i LEFT JOIN inventory_controls c ON c.inventory_id=i.id WHERE i.status='active' AND i.reorder_level>0")as $item){
            $lots=$summary[(int)$item['id']]??[];
            $unallocated=max(0,(int)$item['current_stock']-(int)($lots['allocated_stock']??0));
            $unusable=(int)($lots['expired_stock']??0)+$unallocated+(int)($lots[$item['expiry_mode']==='required'?'undated_stock':'unknown_expiry_stock']??0);
            if(max(0,(int)$item['current_stock']-$unusable)<=(int)$item['reorder_level'])$count++;
        }
        return $count;
    }
    public function days(array $actor,array $filters=[]):array {
        $this->gate->check($actor,['owner','lead'],false,false,true);
        // The operational day selector is not a financial-report authorization bypass.
        return [...\Eclissi\Core\Page::query($this->db,"d.id,d.business_date,d.status,d.opening_float,d.opened_at,d.closed_at,d.record_version,d.counted_cash,d.variance,d.variance_reason,op.full_name AS opened_by_name,cl.full_name AS closed_by_name,d.opening_float+COALESCE((SELECT SUM(e.amount) FROM financial_entries e WHERE e.day_id=d.id AND e.method='cash'),0) AS expected_cash",'FROM business_days d JOIN staff op ON op.id=d.opened_by LEFT JOIN staff cl ON cl.id=d.closed_by','',[],'d.id DESC',$filters), 'active_day'=>$this->db->one('SELECT id,status,business_date FROM business_days WHERE active_slot=1')];
    }
    public function open(array $actor,array $d):array {
        $this->gate->check($actor,['owner','lead'],true,false,true);
        $date=$this->clock->date();
        $float=Decimal::parse($d['opening_float']??'0.00');
        return $this->db->transaction(function()use($actor,$date,$float){
            $this->gate->check($actor,['owner','lead'],true,true,true);
            $this->db->lock('SELECT * FROM system_state WHERE id=1');
            Problem::require(!$this->db->one('SELECT id FROM business_days WHERE active_slot=1'),'DAY_OPEN','Close the existing business day first.',409);
            Problem::require(!$this->db->one('SELECT id FROM business_days WHERE business_date=?',[$date]),'DAY_CLOSED','This business date already exists and cannot be reopened.',409);
            $id=$this->db->insert('business_days',['business_date'=>$date,'active_slot'=>1,'status'=>'open','opening_float'=>$float,'opened_by'=>$actor['id'],'opened_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'day.opened','day:'.$id,['opening_float'=>$float]);
            return ['id'=>$id,'message'=>'Business day opened.'];
        });
    }
    private function dayData(int $id):array {
        $day=$this->db->record('business_days',$id);
        $entries=$this->db->rows('SELECT * FROM financial_entries WHERE day_id=? ORDER BY id',[$id]);
        $methods=['cash'=>0,'gcash'=>0,'card'=>0];
        $sales=0;
        $penalties=0;
        $refunds=0;
        foreach($entries as $e){
            $methods[$e['method']]=($methods[$e['method']]??0)+(int)$e['amount'];
            if($e['type']==='sale')$sales+=(int)$e['amount'];
            if($e['type']==='penalty')$penalties+=(int)$e['amount'];
            if($e['type']==='refund')$refunds+=(int)$e['amount'];
        }
        return ['day'=>$day,'entries'=>$entries,'methods'=>$methods,'food_sales'=>$sales,'penalty_collections'=>$penalties,'refunds'=>$refunds,'net_receipts'=>array_sum($methods),'expected_cash'=>(int)$day['opening_float']+$methods['cash'],'snapshot_hash'=>hash('sha256',Crypto::canonical($entries)),
            'operational_blockers'=>$this->closingBlockers(),
            'amount_unit'=>'centavos','food_sales_meaning'=>'net food collections after sale discounts; tax-return gross sales are reported separately'];
    }
    /** Ending a timer is not checkout: unresolved groups must retain penalty collection access. */
    private function closingBlockers():array {
        $blockers=array_values(array_filter(\Eclissi\Tools\OperationalState::blockers($this->db),static fn(array $b):bool=>$b['code']!=='OPEN_DAY'));
        $unpaid=(int)$this->db->one("SELECT COUNT(*) AS n FROM leftover_penalties WHERE status='assessed'")['n'];
        if($unpaid)$blockers[]=['code'=>'UNPAID_PENALTIES','count'=>$unpaid,'message'=>'Collect or resolve all recorded leftover assessments first.'];
        return $blockers;
    }
    public function previewClose(array $actor,int $id):array {
        $u=$this->gate->check($actor,['owner','lead'],false,false,true);
        return $this->db->snapshot(function()use($u,$id){
            $day=$this->db->record('business_days',$id);
            // Current workflow state is response metadata, separate from the immutable closing figures.
            $current=['id'=>(int)$day['id'],'business_date'=>$day['business_date'],'status'=>$day['status'],
                'record_version'=>(int)$day['record_version'],'closed_at'=>$day['closed_at']];
            if($day['status']==='closed'){
                $this->gate->check($u,['owner','lead'],false,false,true);
                $json=$day['snapshot_json']??'';
                Problem::require($json!==''&&$day['snapshot_digest']!==null&&hash_equals($day['snapshot_digest'],hash('sha256',$json)),'REPORT_INTEGRITY','Stored closing snapshot integrity check failed.',503);
                $saved=json_decode($json,true,64,JSON_THROW_ON_ERROR);
                Problem::require(isset($saved['entries'],$saved['snapshot_hash'])&&hash_equals($saved['snapshot_hash'],hash('sha256',Crypto::canonical($saved['entries']))),'REPORT_INTEGRITY','Stored closing membership check failed.',503);
                return [...$saved,'current_day'=>$current];
            }
            // Open days use a consistent live snapshot; closed days use the immutable saved snapshot.
            Problem::require($day['status']==='open','DAY_STATE','The day is not available for closing review.',409);
            return [...$this->dayData($id),'current_day'=>$current];
        });
    }
    public function close(array $actor,array $d):array {
        $this->gate->check($actor,['owner','lead'],true,false,true);
        Problem::require(($d['confirm']??false)===true,'CONFIRM','Confirm the physical cash count and business-day close.');
        $id=Input::id($d['day_id']??0);
        $version=Input::integer($d['version']??0,1);
        $payload=['counted_cash'=>(string)($d['counted_cash']??''),'variance_reason'=>Input::text($d['variance_reason']??'',255,false),'snapshot_hash'=>Input::text($d['snapshot_hash']??'',64)];
        $count=Decimal::parse($payload['counted_cash']);
        return $this->db->transaction(function()use($actor,$d,$id,$version,$payload,$count){
            $this->gate->check($actor,['owner','lead'],true,true,true);
            $day=$this->db->record('business_days',$id,true);
            Input::version($day,$version);
            Problem::require($day['status']==='open','DAY_CLOSED','Only an open day can be closed.',409);
            $unknown=$this->db->one("SELECT id FROM financial_adjustments WHERE status IN ('reserved','settling','reconciliation_required') LIMIT 1");
            Problem::require(!$unknown,'SETTLEMENT_PENDING','Resolve all unsettled financial adjustments before closing.',409);
            $missing=$this->db->one('SELECT p.id FROM payments p LEFT JOIN sales_invoices i ON i.payment_id=p.id WHERE p.business_day_id=? AND i.id IS NULL LIMIT 1',[$id]);
            Problem::require(!$missing,'INVOICE_PENDING','Generate the missing paid-transaction invoices before closing.',409);
            $blockers=$this->closingBlockers();
            Problem::require($blockers===[],'OPERATIONS_PENDING','Before closing: '.implode(' ',array_column($blockers,'message')),409);
            $r=$this->dayData($id);
            Problem::require(hash_equals($payload['snapshot_hash'],$r['snapshot_hash']),'STALE_REPORT','Ledger changed. Refresh the closing preview and review the new figures.',409);
            $variance=$count-$r['expected_cash'];
            Problem::require($variance===0||$payload['variance_reason']!=='','VARIANCE_REASON','Explain the cash variance.');
            if($variance!==0)$this->gov->consume($actor,Input::id($d['approval_id']??0),'day.close',$id,$version,$payload);
            elseif(!empty($d['approval_id']))$this->gov->consume($actor,Input::id($d['approval_id']),'day.close',$id,$version,$payload);
            $snapshot=Crypto::canonical([...$r,'counted_cash'=>$count,'variance'=>$variance,'variance_reason'=>$payload['variance_reason']]);
            $this->db->update('business_days',$id,['status'=>'closed','active_slot'=>null,'counted_cash'=>$count,'variance_reason'=>$payload['variance_reason'],'variance'=>$variance,'snapshot_json'=>$snapshot,'snapshot_digest'=>hash('sha256',$snapshot),'closed_by'=>$actor['id'],'closed_at'=>$this->clock->now(),'record_version'=>$version+1]);
            $this->db->run('UPDATE payments SET reporting_locked=1,record_version=record_version+1 WHERE business_day_id=?',[$id]);
            $this->db->insert('report_logs',['generated_by'=>$actor['id'],'report_type'=>'sales','date_from'=>$day['business_date'],'date_to'=>$day['business_date'],'snapshot_json'=>$snapshot,'created_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'day.closed','day:'.$id,['snapshot_hash'=>$r['snapshot_hash'],'snapshot_digest'=>hash('sha256',$snapshot),'variance'=>$variance]);
            return ['id'=>$id,'message'=>'Business day closed. Historical figures are immutable.'];
        });
    }
    public function options(array $actor):array {
        return (new OperationalReports($this->db,$this->clock,$this->gate,$this->audit))->options($actor);
    }
    public function report(array $actor,array $data):array {
        return (new OperationalReports($this->db,$this->clock,$this->gate,$this->audit))->generate($actor,$data);
    }
}
