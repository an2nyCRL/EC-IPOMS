<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Config,Crypto,Clock,Decimal,Input,Problem,Audit};
use Eclissi\Security\{Gate,Governance};
final class Penalties {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Gate $gate,private Governance $gov,private Audit $audit){
    }
    public function list(array $actor, array $filters = []): array {
        $this->gate->check($actor, ['cashier','lead','administrator','owner'],false,false,true);
        $view = Input::choice($filters['view'] ?? 'active', ['active','history','all']);
        $where = $view === 'active' ? "p.status='assessed'" : ($view === 'history' ? "p.status<>'assessed'" : '');
        return \Eclissi\Core\Page::query($this->db,
            'p.*,t.table_number,pay.id AS payment_id,pay.method AS payment_method,pay.settled_amount,pay.record_version AS payment_version',
            'FROM leftover_penalties p JOIN dining_sessions s ON s.id=p.session_id JOIN dining_tables t ON t.id=s.table_id LEFT JOIN payments pay ON pay.penalty_id=p.id',
            $where, [], $view === 'active' ? 'p.id ASC' : 'p.id DESC', $filters);
    }
    /** Checkout eligibility is independent of refill time. Expiry never releases a group. */
    public function candidates(array $actor, array $filters = []): array {
        $this->gate->check($actor, ['lead'], false, false, true);
        Problem::require($this->db->one("SELECT id FROM business_days WHERE active_slot=1 AND status='open'")!==null,
            'DAY_CLOSED', 'Open the business day before recording leftovers or collecting a penalty.', 409);
        $where="s.released_at IS NULL AND s.start_time IS NOT NULL AND s.status IN ('active','ended') AND o.status='paid' AND o.service_hold=0";
        $params=[];
        if(isset($filters['session_id'])){$where.=' AND s.id=?';$params[]=Input::id($filters['session_id']);}
        $result=\Eclissi\Core\Page::query($this->db,
            "s.id,s.id AS session_id,s.order_id,s.table_id,s.participants,s.status,s.start_time,s.deadline,s.end_time,s.released_at,s.record_version,t.table_number,
             (SELECT COUNT(*) FROM leftover_penalties p WHERE p.session_id=s.id) AS assessment_count,
             (SELECT COUNT(*) FROM leftover_penalties p WHERE p.session_id=s.id AND p.status='assessed') AS assessed_count,
             (SELECT COALESCE(SUM(p.penalty_amount),0) FROM leftover_penalties p WHERE p.session_id=s.id AND p.status='assessed') AS outstanding_amount",
            'FROM dining_sessions s JOIN dining_tables t ON t.id=s.table_id JOIN customer_orders o ON o.id=s.order_id',
            $where,$params,'s.id ASC',$filters);
        foreach($result['items'] as &$row){
            $counts=$this->db->one("SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status='waiting' THEN 1 ELSE 0 END),0) AS waiting,
                COALESCE(SUM(CASE WHEN status='active' AND deadline>? THEN 1 ELSE 0 END),0) AS active
                FROM dining_diners WHERE session_id=?",[$this->clock->now(),$row['id']]);
            $row['effective_status']=$row['status']==='active'&&$this->clock->expired($row['deadline'])?'ended':$row['status'];
            if((int)$counts['total']>0&&$row['status']!=='ended')$row['effective_status']=(int)$counts['active']>0?'active':((int)$counts['waiting']>0?'awaiting_diners':'ended');
            $row['time_limit_reached']=$row['effective_status']==='ended'&&$this->clock->expired($row['deadline']);
            // The bounded picker needs identifying labels, not the full service history.
            $row['diner_names']=array_column($this->db->rows('SELECT display_name FROM dining_diners WHERE session_id=? AND start_time IS NOT NULL ORDER BY slot_number LIMIT 8',[$row['id']]),'display_name');
            $row['diner_count']=(int)$counts['total'];
            foreach(['id','session_id','order_id','table_id','participants','record_version','assessment_count','assessed_count','outstanding_amount'] as $key)$row[$key]=(int)$row[$key];
        }unset($row);
        $result['penalty_per_piece']=Decimal::parse($this->cfg->get('PENALTY_PER_PIECE','25.00'));
        return $result;
    }
    public function detail(array $actor, int $id): array {
        $this->gate->check($actor, ['cashier','lead','administrator','owner'],false,false,true);
        $p = $this->db->record('leftover_penalties', $id);
        unset($p['submission_key'], $p['submission_hash']);
        $payment = $this->db->one('SELECT id,method,amount_paid,change_amount,settled_amount,status,record_version FROM payments WHERE penalty_id=?', [$id]);
        return ['penalty' => $p, 'payment' => $payment];
    }
    public function assess(array $actor,array $data):array{
        $this->gate->check($actor,['lead'],true,false,true);
        $session=Input::id($data['session_id']??0);
        $pieces=Input::integer($data['pieces']??0,1,1000);
        $details=Input::text($data['violation_details']??'',255);
        Problem::require(($data['confirmed']??false)===true,'PENALTY','Confirm the observed violation.');
        $warning=($data['warning_only']??false)===true;
        $version=array_key_exists('version',$data)?Input::integer($data['version'],1):null;
        $amount=$warning?0:$pieces*Decimal::parse($this->cfg->get('PENALTY_PER_PIECE','25.00'));
        $key=Input::key($data['submission_key']??'');
        $hash=hash('sha256',Crypto::canonical([$actor['id'],$session,$pieces,$details,$warning]));
        return $this->db->transaction(function()use($actor,$session,$pieces,$details,$amount,$key,$hash,$warning,$version){
            $this->gate->check($actor,['lead'],true,true,true);
            // Check the saved semantic key before any current-state restriction so a
            // confirmed retry remains safe even after checkout or business-day close.
            $old=$this->db->one('SELECT * FROM leftover_penalties WHERE submission_key=?',[$key]);
            if($old){
                Problem::require(hash_equals($hash,$old['submission_hash']),'IDEMPOTENCY_CONFLICT','Penalty request has changed.',409);
                return ['id'=>(int)$old['id'],'amount'=>(int)$old['penalty_amount'],'replayed'=>true];
            }
            // Match payment/closing lock order: operating day -> paid order -> group.
            $day=$this->db->lock("SELECT id FROM business_days WHERE active_slot=1 AND status='open'");
            Problem::require($day!==null,'DAY_CLOSED','Open the business day before recording leftovers or collecting a penalty.',409);
            $s=$this->db->record('dining_sessions',$session);
            $order=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $s=$this->db->record('dining_sessions',$session,true);
            $old=$this->db->lock('SELECT * FROM leftover_penalties WHERE submission_key=?',[$key]);
            if($old){
                Problem::require(hash_equals($hash,$old['submission_hash']),'IDEMPOTENCY_CONFLICT','Penalty request has changed.',409);
                return ['id'=>(int)$old['id'],'amount'=>(int)$old['penalty_amount'],'replayed'=>true];
            }
            Problem::require($s['released_at']===null&&$s['start_time']!==null&&in_array($s['status'],['active','ended'],true),
                'PENALTY','Record observed leftovers after service and before releasing the group. An ended two-hour timer remains eligible.');
            Problem::require($order['status']==='paid'&&!(int)$order['service_hold'],'SERVICE_HELD','Resolve the paid order or service hold before recording another assessment.',409);
            if($version!==null)Input::version($s,$version);
            $id=$this->db->insert('leftover_penalties',['session_id'=>$session,'recorded_by'=>$actor['id'],'penalty_amount'=>$amount,'pieces'=>$pieces,'violation_details'=>$details,'status'=>$warning?'voided':'assessed','submission_key'=>$key,'submission_hash'=>$hash,'created_at'=>$this->clock->now()]);
            $this->db->update('dining_sessions',$session,['record_version'=>(int)$s['record_version']+1]);
            $this->audit->record((int)$actor['id'],'penalty.assessed','penalty:'.$id,['amount'=>$amount,'warning_only'=>$warning]);
            return ['id'=>$id,'amount'=>$amount,'session_version'=>(int)$s['record_version']+1];
        });
    }
    public function void(array $actor,array $data):array{
        $this->gate->owner($actor,true);
        $id=Input::id($data['id']??0);
        $v=Input::integer($data['version']??0,1);
        return $this->db->transaction(function()use($actor,$data,$id,$v){
            $this->gate->owner($actor,true,true);
            $a=$this->gov->consume($actor,Input::id($data['approval_id']??0),'penalty.void',$id,$v,['confirm'=>true]);
            $p=$this->db->record('leftover_penalties',$id,true);
            Input::version($p,$v);
            Problem::require($p['status']==='assessed','PENALTY','Only an unpaid assessment can be voided. New refunds are currently unavailable.');
            $this->db->update('leftover_penalties',$id,['status'=>'voided','record_version'=>$v+1]);
            $this->audit->record((int)$actor['id'],'penalty.voided','penalty:'.$id,['approval_id'=>$a['id']]);
            return ['message'=>'Penalty voided; the assessment remains in history.'];
        });
    }
}
