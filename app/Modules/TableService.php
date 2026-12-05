<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Database,Clock,Crypto,Input,Problem,Audit};
use Eclissi\Security\Gate;

/** Physical table occupancy is separate from each paid customer's Unli entitlement. */
final class TableService {
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Audit $audit) {}

    public function list(array $actor):array {
        $u=$this->gate->check($actor,['owner','lead','cashier','kitchen'],false,false,true);
        $financial=in_array($u['role'],['owner','lead','cashier'],true);
        $rows=$this->db->rows("SELECT t.id,t.table_number,t.status,t.record_version,v.id AS visit_id,v.guest_label,v.opened_at,v.record_version AS visit_version,s.full_name AS opened_by_name FROM dining_tables t LEFT JOIN table_visits v ON v.active_table_id=t.id LEFT JOIN staff s ON s.id=v.opened_by WHERE t.status<>'inactive' ORDER BY t.table_number");
        foreach($rows as &$t){
            $orders=$t['visit_id']?$this->db->rows('SELECT o.id,o.status,o.service_hold,o.created_at,o.total_amount,s.full_name AS created_by_name,k.id AS ticket_id,k.status AS kitchen_status,k.record_version AS ticket_version FROM table_visit_orders x JOIN customer_orders o ON o.id=x.order_id JOIN staff s ON s.id=o.cashier_id LEFT JOIN kitchen_order_tickets k ON k.order_id=o.id WHERE x.visit_id=? ORDER BY o.id',[$t['visit_id']]):[];
            $t['pending_orders']=count(array_filter($orders,static fn($o)=>$o['status']==='pending'));
            $t['order_count']=count($orders);
            if($financial)$t['paid_total']=array_sum(array_map(static fn($o)=>$o['status']==='paid'?(int)$o['total_amount']:0,$orders));
            else foreach($orders as &$o)unset($o['total_amount']);
            unset($o);$t['orders']=$orders;
            $t['unli_groups']=$this->db->rows('SELECT id,order_id,status,participants,start_time,deadline FROM dining_sessions WHERE table_id=? AND released_at IS NULL ORDER BY id',[$t['id']]);
            $t['service_type']=$t['unli_groups']?'unli':($t['visit_id']?'regular':'available');
        }unset($t);
        return ['tables'=>$rows,'can_order'=>$financial,'server_time'=>$this->clock->now()];
    }

    /** Called inside order/payment transaction; callers serialize on business day first. */
    public function attach(array $actor,int $order,int $tableId,int $expectedVisit=0):array {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Table assignment requires a transaction.',500);
        $table=$this->db->record('dining_tables',$tableId,true);
        Problem::require(in_array($table['status'],['available','occupied'],true),'TABLE_UNAVAILABLE','Choose an available or occupied table.',409);
        $old=$this->db->one('SELECT x.*,v.table_id,v.status FROM table_visit_orders x JOIN table_visits v ON v.id=x.visit_id WHERE x.order_id=?',[$order]);
        if($old){Problem::require((int)$old['table_id']===$tableId&&$old['status']==='open','TABLE_CHANGED','This order belongs to another or closed table visit.',409);return $old;}
        $visit=$this->db->lock('SELECT * FROM table_visits WHERE active_table_id=?',[$tableId]);
        if($expectedVisit)Problem::require($visit&&(int)$visit['id']===$expectedVisit,'TABLE_CHANGED','This table visit ended. Refresh the table before adding an order.',409);
        if(!$visit){
            $vid=$this->db->insert('table_visits',['table_id'=>$tableId,'active_table_id'=>$tableId,'opened_by'=>$actor['id'],'opened_at'=>$this->clock->now()]);
            $visit=$this->db->record('table_visits',$vid);
            $this->audit->record((int)$actor['id'],'table_visit.opened','table_visit:'.$vid,['table_id'=>$tableId]);
        }
        $this->db->insert('table_visit_orders',['visit_id'=>$visit['id'],'order_id'=>$order,'linked_by'=>$actor['id'],'linked_at'=>$this->clock->now()]);
        $this->db->update('dining_tables',$tableId,['status'=>'occupied','record_version'=>(int)$table['record_version']+1]);
        $this->db->update('table_visits',(int)$visit['id'],['record_version'=>(int)$visit['record_version']+1]);
        $this->audit->record((int)$actor['id'],'table_visit.order_added','table_visit:'.$visit['id'],['order_id'=>$order,'table_id'=>$tableId]);
        return $visit;
    }

    public function orderContext(int $order):?array {
        return $this->db->one('SELECT v.*,t.table_number FROM table_visit_orders x JOIN table_visits v ON v.id=x.visit_id JOIN dining_tables t ON t.id=v.table_id WHERE x.order_id=?',[$order]);
    }

    public function savePlan(array $actor,array $d):array {
        $this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        Input::exactKeys($d,['order_id','version','first_flavors','service_note']);
        return $this->db->transaction(function()use($actor,$d){
            $this->gate->check($actor,['owner','lead','cashier'],false,true,true);
            $o=$this->db->record('customer_orders',Input::id($d['order_id']??0),true);Input::version($o,$d['version']??0);
            Problem::require($o['status']==='pending','ORDER_STATE','Update serving choices before payment.',409);
            $this->storePlan($actor,(int)$o['id'],$d['first_flavors']??[],Input::text($d['service_note']??'',300,false));
            $this->db->update('customer_orders',(int)$o['id'],['record_version'=>(int)$o['record_version']+1]);
            $this->audit->record((int)$actor['id'],'order.serving_choices','order:'.$o['id']);
            return ['id'=>(int)$o['id'],'version'=>(int)$o['record_version']+1];
        });
    }

    public function storePlan(array $actor,int $order,mixed $flavors,string $note=''):void {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Serving choices require a transaction.',500);
        $people=(int)$this->db->one('SELECT COALESCE(SUM(quantity),0) AS n FROM order_items WHERE order_id=? AND is_unli=1',[$order])['n'];
        $flavors=$this->validateFlavors($flavors,$people*6);
        $data=['first_flavors_json'=>Crypto::canonical($flavors),'service_note'=>$note,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now()];
        $old=$this->db->one('SELECT id FROM order_service_plans WHERE order_id=?',[$order]);
        if($old)$this->db->update('order_service_plans',(int)$old['id'],$data);else $this->db->insert('order_service_plans',['order_id'=>$order,...$data]);
    }

    public function validateFlavors(mixed $input,int $expected):array {
        Problem::require(is_array($input)&&array_is_list($input)&&count($input)<=30,'FLAVORS','Choose the first batch flavors.');
        if(!$input)return [];
        $seen=[];$out=[];
        foreach($input as $f){
            Problem::require(is_array($f),'FLAVORS','Invalid flavor choice.');Input::exactKeys($f,['flavor_id','pieces']);
            $id=Input::id($f['flavor_id']??0);$pieces=Input::integer($f['pieces']??0,1,600000);
            Problem::require(!isset($seen[$id]),'FLAVORS','Combine repeated flavors.');$seen[$id]=true;
            MenuOptions::flavor($this->db,$id,'wing');$out[]=['flavor_id'=>$id,'pieces'=>$pieces];
        }
        UnliPortions::initial($out,$expected);
        return $out;
    }

    public function plan(int $order):array {
        $p=$this->db->one('SELECT * FROM order_service_plans WHERE order_id=?',[$order]);
        return ['first_flavors'=>$p?json_decode($p['first_flavors_json'],true,32,JSON_THROW_ON_ERROR):[],'service_note'=>$p['service_note']??''];
    }

    /** Payment atomically queues regular food/drinks and the preselected Unli first batch. */
    public function paid(array $actor,int $order,?int $session=null):void {
        Problem::require($this->db->inTransaction(),'TRANSACTION','Kitchen tickets require a transaction.',500);
        $plan=$this->plan($order);
        if($session&&$plan['first_flavors']){
            $batch=$this->db->lock('SELECT * FROM initial_batches WHERE session_id=?',[$session]);
            try{$fs=$this->validateFlavors($plan['first_flavors'],(int)$batch['expected_pieces']);}
            catch(Problem $e){
                if(in_array($e->type,['FLAVOR_PIECES','FLAVOR_PORTIONS','FLAVOR_DINER_LIMIT'],true))
                    throw new Problem('FIRST_FLAVORS_REVIEW','Review First serving flavors before payment. Choose two flavors per diner, with 3 pieces of each flavor.',409);
                throw $e;
            }
            foreach($fs as $f)$this->db->insert('initial_batch_flavors',['batch_id'=>$batch['id'],...$f]);
            $this->audit->record((int)$actor['id'],'batch.flavors_from_order','batch:'.$batch['id'],['order_id'=>$order,'pieces'=>$batch['expected_pieces']]);
        }
        if($this->db->one('SELECT id FROM order_items WHERE order_id=? AND is_unli=0 LIMIT 1',[$order])){
            $id=$this->db->insert('kitchen_order_tickets',['order_id'=>$order,'created_by'=>$actor['id'],'updated_by'=>$actor['id'],'created_at'=>$this->clock->now(),'updated_at'=>$this->clock->now()]);
            $this->audit->record((int)$actor['id'],'kitchen.queued','kitchen_order:'.$id,['order_id'=>$order]);
        }
    }

    public function kitchen(array $actor):array {
        $this->gate->check($actor,['owner','lead','kitchen','cashier'],false,false,true);
        $rows=$this->db->rows("SELECT k.*,t.table_number,o.service_hold,s.full_name AS ordered_by,u.full_name AS updated_by_name,COALESCE(p.service_note,'') AS service_note FROM kitchen_order_tickets k JOIN customer_orders o ON o.id=k.order_id JOIN staff s ON s.id=o.cashier_id JOIN staff u ON u.id=k.updated_by LEFT JOIN table_visit_orders x ON x.order_id=o.id LEFT JOIN table_visits v ON v.id=x.visit_id LEFT JOIN dining_tables t ON t.id=v.table_id LEFT JOIN order_service_plans p ON p.order_id=o.id WHERE k.status NOT IN ('served','cancelled') ORDER BY k.id LIMIT 250");
        foreach($rows as &$k){
            $k['items']=$this->db->rows('SELECT id,name,quantity FROM order_items WHERE order_id=? AND is_unli=0 ORDER BY id',[$k['order_id']]);
            foreach($k['items'] as &$i){$i['option_label']=MenuOptions::snapshot($this->db,(int)$i['id'])['option_label']??'';}unset($i);
        }unset($k);
        return ['items'=>$rows,'server_time'=>$this->clock->now()];
    }

    public function kitchenStatus(array $actor,array $d):array {
        $target=Input::choice($d['status']??'',['preparing','ready','served','cancelled']);
        $roles=$target==='served'?['owner','lead','cashier','kitchen']:['owner','lead','kitchen'];
        $this->gate->check($actor,$roles,false,false,true);
        return $this->db->transaction(function()use($actor,$d,$target,$roles){
            $this->gate->check($actor,$roles,false,true,true);
            // Serialize with collection, service holds and closing before taking
            // ticket locks; a financial hold must not race a food handoff.
            $this->db->lock("SELECT id FROM business_days WHERE active_slot=1 AND status='open'");
            $k=$this->db->record('kitchen_order_tickets',Input::id($d['id']??0),true);Input::version($k,$d['version']??0);
            $allowed=['pending'=>['preparing','cancelled'],'preparing'=>['ready','cancelled'],'ready'=>['served','cancelled']];
            Problem::require(in_array($target,$allowed[$k['status']]??[],true),'KITCHEN_STATE','This ticket changed. Refresh before updating.',409);
            $o=$this->db->record('customer_orders',(int)$k['order_id']);
            Problem::require($target==='cancelled'||($o['status']==='paid'&&!(int)$o['service_hold']),'SERVICE_HELD','This order is on hold.',409);
            $reason=Input::text($d['reason']??'',255,$target==='cancelled');
            $this->db->update('kitchen_order_tickets',(int)$k['id'],['status'=>$target,'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now(),'served_at'=>$target==='served'?$this->clock->now():null,'reason'=>$reason,'record_version'=>(int)$k['record_version']+1]);
            $this->audit->record((int)$actor['id'],'kitchen.'.$target,'kitchen_order:'.$k['id'],['order_id'=>$k['order_id'],'reason'=>$reason]);
            return ['id'=>(int)$k['id'],'message'=>$target==='cancelled'?'Kitchen ticket cancelled. Its payment remains recorded; handle any refund separately.':'Kitchen ticket updated.'];
        });
    }

    public function close(array $actor,array $d):array {
        $this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        Problem::require(($d['confirmed']??false)===true,'CONFIRM','Confirm that the diners have left and the table is ready.');
        return $this->db->transaction(function()use($actor,$d){
            $this->gate->check($actor,['owner','lead','cashier'],false,true,true);
            // Match checkout/refund lock order so a financial hold cannot start
            // between the release checks and the table becoming available.
            $this->db->lock("SELECT id FROM business_days WHERE active_slot=1 AND status='open'");
            $v=$this->db->record('table_visits',Input::id($d['id']??0));$t=$this->db->record('dining_tables',(int)$v['table_id'],true);$v=$this->db->record('table_visits',(int)$v['id'],true);
            if($v['status']==='closed')return ['id'=>(int)$v['id'],'replayed'=>true];
            Input::version($v,$d['version']??0);
            Problem::require(!$this->db->one("SELECT o.id FROM table_visit_orders x JOIN customer_orders o ON o.id=x.order_id WHERE x.visit_id=? AND (o.status='pending' OR o.service_hold=1)",[$v['id']]),'TABLE_UNPAID','Pay or cancel all pending orders and resolve holds first.',409);
            Problem::require(!$this->db->one("SELECT k.id FROM table_visit_orders x JOIN kitchen_order_tickets k ON k.order_id=x.order_id WHERE x.visit_id=? AND k.status NOT IN ('served','cancelled')",[$v['id']]),'FOOD_PENDING','Serve or cancel the remaining kitchen tickets first.',409);
            $groups=$this->db->rows('SELECT id FROM dining_sessions WHERE table_id=? AND released_at IS NULL ORDER BY id',[$t['id']]);
            $groups=array_map(fn(array $row):array=>$this->db->record('dining_sessions',(int)$row['id'],true),$groups);
            foreach($groups as $s){
                Problem::require(in_array($s['status'],['ended','cancelled'],true)||($s['status']==='active'&&$this->clock->expired($s['deadline'])),'SESSION_ACTIVE','End the Unli groups before releasing the table.',409);
                Problem::require(!$this->db->one("SELECT id FROM initial_batches WHERE session_id=? AND status NOT IN ('served','cancelled')",[$s['id']])&&!$this->db->one("SELECT id FROM refill_requests WHERE session_id=? AND status NOT IN ('completed','cancelled')",[$s['id']]),'FOOD_PENDING','Finish the accepted Unli servings and refills first.',409);
                Problem::require(!$this->db->one("SELECT id FROM leftover_penalties WHERE session_id=? AND status='assessed'",[$s['id']]),'PENALTY_PENDING','Settle outstanding leftover charges first.',409);
            }
            Problem::require(!$this->db->one("SELECT f.id FROM financial_adjustments f JOIN payments p ON p.id=f.payment_id LEFT JOIN leftover_penalties l ON l.id=p.penalty_id LEFT JOIN dining_sessions s ON s.id=l.session_id LEFT JOIN table_visit_orders x ON x.order_id=p.order_id WHERE (x.visit_id=? OR s.table_id=?) AND f.status IN ('reserved','settling','reconciliation_required')",[$v['id'],$t['id']]),'RECONCILIATION','Resolve pending payment adjustments first.',409);
            foreach($groups as $s){
                // Closing a physical table also closes its service eligibility.
                // Keep the original start/deadline; do not grant another timer.
                foreach($this->db->rows("SELECT * FROM dining_diners WHERE session_id=? AND status IN ('waiting','active') ORDER BY id",[$s['id']])as $diner){
                    $ended=$diner['status']==='active';
                    $this->db->update('dining_diners',(int)$diner['id'],['status'=>$ended?'ended':'cancelled',
                        'end_time'=>$ended&&$this->clock->expired($diner['deadline'])?$diner['deadline']:$this->clock->now(),
                        'record_version'=>(int)$diner['record_version']+1]);
                }
                $this->db->update('dining_sessions',(int)$s['id'],['released_at'=>$this->clock->now(),'status'=>$s['status']==='active'?'ended':$s['status'],'end_time'=>$s['end_time']??$s['deadline']??$this->clock->now(),'record_version'=>(int)$s['record_version']+1]);
            }
            $this->db->update('table_visits',(int)$v['id'],['status'=>'closed','active_table_id'=>null,'closed_by'=>$actor['id'],'closed_at'=>$this->clock->now(),'record_version'=>(int)$v['record_version']+1]);
            $this->db->update('dining_tables',(int)$t['id'],['status'=>'available','current_session_id'=>null,'record_version'=>(int)$t['record_version']+1]);
            $this->audit->record((int)$actor['id'],'table_visit.closed','table_visit:'.$v['id'],['table_id'=>$t['id'],'unli_groups_released'=>count($groups)]);
            return ['id'=>(int)$v['id'],'message'=>'Table released and ready for the next guests.'];
        });
    }

    /** Idempotent upgrade adoption; no order, payment or customer timer is rewritten. */
    public static function adoptExisting(Database $db):void {
        $db->transaction(function()use($db){
            foreach($db->rows('SELECT DISTINCT table_id FROM dining_sessions WHERE released_at IS NULL')as $row){
                $opening=$db->one('SELECT o.cashier_id AS actor,o.created_at AS opened_at FROM dining_sessions s JOIN customer_orders o ON o.id=s.order_id WHERE s.table_id=? AND s.released_at IS NULL ORDER BY o.created_at,o.id LIMIT 1',[$row['table_id']]);
                $t=$db->record('dining_tables',(int)$row['table_id'],true);$v=$db->one('SELECT id FROM table_visits WHERE active_table_id=?',[$t['id']]);
                $id=$v?(int)$v['id']:$db->insert('table_visits',['table_id'=>$t['id'],'active_table_id'=>$t['id'],'opened_by'=>$opening['actor'],'opened_at'=>$opening['opened_at']]);
                foreach($db->rows('SELECT s.order_id,o.cashier_id,o.created_at FROM dining_sessions s JOIN customer_orders o ON o.id=s.order_id WHERE s.table_id=? AND s.released_at IS NULL',[$t['id']])as $o)if(!$db->one('SELECT id FROM table_visit_orders WHERE order_id=?',[$o['order_id']]))$db->insert('table_visit_orders',['visit_id'=>$id,'order_id'=>$o['order_id'],'linked_by'=>$o['cashier_id'],'linked_at'=>$o['created_at']]);
            }
        });
    }
}
