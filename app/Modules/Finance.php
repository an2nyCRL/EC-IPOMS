<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Decimal,Input,Problem,Audit};
use Eclissi\Security\{Gate,Governance};
final class Finance{
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Governance $gov,private Pos $pos,private Audit $audit){
    }
    public function list(array $actor, array $filters = []): array {
        $this->gate->check($actor, ['owner']);
        $view = Input::choice($filters['view'] ?? 'active', ['active','history','all']);
        $where = $view === 'active' ? "a.status IN ('reserved','settling','reconciliation_required')" : ($view === 'history' ? "a.status IN ('settled','failed')" : '');
        return \Eclissi\Core\Page::query($this->db, 'a.*,p.order_id,p.penalty_id',
            'FROM financial_adjustments a JOIN payments p ON p.id=a.payment_id', $where, [], $view === 'active' ? 'a.id ASC' : 'a.id DESC', $filters);
    }
    private function method(array $p):string{
        $r=$this->db->one("SELECT method FROM financial_entries WHERE payment_id=? AND type='tender_in' ORDER BY id DESC LIMIT 1",[$p['id']]);
        return $r['method']??$p['method'];
    }
    public function reserve(array $actor,array $data):array{
        $this->gate->check($actor,['owner'],true);
        $id=Input::id($data['payment_id']??0);
        $v=Input::integer($data['version']??0,1);
        $kind=Input::choice($data['kind']??'',['full_refund','tender_correction']);
        Problem::require($kind!=='full_refund','REFUNDS_DEFERRED','New refunds are outside this release. Existing financial records remain available.',409);
        $payload=['amount'=>(string)($data['amount']??'')];
        if($kind==='tender_correction')$payload['to_method']=Input::choice($data['to_method']??'',['cash','gcash','card']);
        return $this->db->transaction(function()use($actor,$data,$id,$v,$kind,$payload){
            $this->gate->check($actor,['owner'],true,true);
            $approval=$this->gov->consume($actor,Input::id($data['approval_id']??0),$kind==='full_refund'?'payment.refund':'payment.tender',$id,$v,$payload);
            $day=$this->pos->openDay(true);
            $raw=$this->db->record('payments',$id);
            if($raw['order_id']!==null)$o=$this->db->record('customer_orders',(int)$raw['order_id'],true);
            $p=$this->db->record('payments',$id,true);
            Input::version($p,$v);
            Problem::require($p['status']==='completed'&&!(int)$p['refund_guard'],'REFUND_RESERVED','An adjustment is already active or the payment was refunded.',409);
            Problem::require(Decimal::parse($payload['amount'])===(int)$p['settled_amount']&&(int)$p['settled_amount']>0,'REFUND_AMOUNT','The full adjustment uses the net settled amount, not cash tender.');
            $method=$this->method($p);
            if($kind==='tender_correction')Problem::require($payload['to_method']!==$method,'TENDER','Choose a different corrected payment method.');
            $aid=$this->db->insert('financial_adjustments',['payment_id'=>$id,'approval_id'=>$approval['id'],'kind'=>$kind,'amount'=>$p['settled_amount'],'from_method'=>$method,'to_method'=>$payload['to_method']??null,'recorded_by'=>$actor['id'],'business_day_id'=>$day['id'],'reason'=>$approval['reason'],'created_at'=>$this->clock->now()]);
            $this->db->update('payments',$id,['refund_guard'=>1,'record_version'=>$v+1]);
            if($kind==='full_refund'&&$p['order_id']!==null)$this->db->update('customer_orders',(int)$p['order_id'],['service_hold'=>1,'record_version'=>(int)$o['record_version']+1]);
            $this->audit->record((int)$actor['id'],'adjustment.reserved','adjustment:'.$aid,['kind'=>$kind,'amount'=>$p['settled_amount']]);
            return ['id'=>$aid,'message'=>'Reservation saved. Begin settlement before returning funds. Do not repeat an uncertain external transfer.'];
        });
    }
    public function transition(array $actor,array $data):array{
        $this->gate->check($actor,['owner'],true);
        $id=Input::id($data['id']??0);
        $target=Input::choice($data['status']??'',['settling','settled','reconciliation_required','failed']);
        return $this->db->transaction(function()use($actor,$data,$id,$target){
            $this->gate->check($actor,['owner'],true,true);
            $day=$this->pos->openDay(true);
            $raw=$this->db->record('financial_adjustments',$id);
            $pay=$this->db->record('payments',(int)$raw['payment_id']);
            $o=$pay['order_id']!==null?$this->db->record('customer_orders',(int)$pay['order_id'],true):null;
            $p=$this->db->record('payments',(int)$pay['id'],true);
            $a=$this->db->record('financial_adjustments',$id,true);
            Input::version($a,$data['version']??0);
            // Retain a narrow resolution path for money already handled before
            // this release. An unstarted legacy reservation may be released,
            // but it cannot begin a new refund settlement.
            if($a['kind']==='full_refund'&&$a['status']==='reserved')Problem::require($target==='failed','REFUNDS_DEFERRED','This legacy refund has not started. It may only be released after the owner verifies that no money was returned.',409);
            $allowed=['reserved'=>['settling','failed'],'settling'=>['settled','reconciliation_required'],'reconciliation_required'=>['settled','failed']];
            Problem::require(in_array($target,$allowed[$a['status']]??[],true),'ADJUSTMENT_STATE','Invalid or terminal settlement transition.',409);
            if($a['status']==='reconciliation_required'||$target==='failed')$this->gate->owner($actor,true);
            else Problem::require((int)$a['recorded_by']===(int)$actor['id']||(int)$actor['is_owner']===1,'FORBIDDEN','Only the original executor or a business owner can record settlement.',403);
            $updates=['status'=>$target,'record_version'=>(int)$a['record_version']+1];
            if(in_array($target,['settled','failed'],true)){
                Problem::require(($data['verified']??false)===true,'SETTLEMENT','Verify the real outcome, not just a timeout.');
                $reference=Input::text($data['settlement_reference']??'',100);
                $updates['settlement_reference']=$reference;
                $updates['settled_at']=$this->clock->now();
            }
            if($target==='settled'){
                if($a['kind']==='full_refund'){
                    $this->pos->entry((int)$day['id'],(int)$p['id'],$id,'refund',$a['from_method'],-(int)$a['amount'],'refund:'.$id);
                    if($p['penalty_id']!==null){
                        $pen=$this->db->record('leftover_penalties',(int)$p['penalty_id'],true);
                        $this->db->update('leftover_penalties',(int)$pen['id'],['status'=>'refunded','record_version'=>(int)$pen['record_version']+1]);
                    }
                    if($o){
                        $session=$this->db->one('SELECT * FROM dining_sessions WHERE order_id=?',[$o['id']]);
                        if($session&&$session['status']==='not_started')$this->db->update('dining_sessions',(int)$session['id'],['status'=>'cancelled','record_version'=>(int)$session['record_version']+1,'end_time'=>$this->clock->now()]);
                        elseif($session&&$session['status']==='active')$this->db->update('dining_sessions',(int)$session['id'],['status'=>'ended','record_version'=>(int)$session['record_version']+1,'end_time'=>$this->clock->expired($session['deadline'])?$session['deadline']:$this->clock->now()]);
                    }
                }
                else{
                    $this->pos->entry((int)$day['id'],(int)$p['id'],$id,'tender_out',$a['from_method'],-(int)$a['amount'],'tender-out:'.$id);
                    $this->pos->entry((int)$day['id'],(int)$p['id'],$id,'tender_in',$a['to_method'],(int)$a['amount'],'tender-in:'.$id);
                    $this->db->update('payments',(int)$p['id'],['refund_guard'=>0,'record_version'=>(int)$p['record_version']+1]);
                }
            }
            if($target==='failed'){
                $this->db->update('payments',(int)$p['id'],['refund_guard'=>0,'record_version'=>(int)$p['record_version']+1]);
                if($o)$this->db->update('customer_orders',(int)$o['id'],['service_hold'=>0,'record_version'=>(int)$o['record_version']+1]);
            }
            $this->db->update('financial_adjustments',$id,$updates);
            $this->audit->record((int)$actor['id'],'adjustment.'.$target,'adjustment:'.$id,['payment_id'=>$p['id'],'stock_automatically_returned'=>false]);
            return ['id'=>$id,'message'=>'Settlement state recorded. Original invoices and consumed stock are preserved.'];
        });
    }
}
