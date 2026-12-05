<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Crypto,Problem};

/** Paid-order cohorts share a physical table, never another order's service clock. */
final class DiningGroups {
    public static function attachPaidOrder(Database $db,Clock $clock,array $actor,int $orderId,int $tableId,array $lines):array {
        Problem::require($db->inTransaction(),'TRANSACTION','Dining assignment requires the payment transaction.',500);
        $old=$db->one('SELECT * FROM dining_sessions WHERE order_id=?',[$orderId]);
        if($old){Problem::require((int)$old['table_id']===$tableId,'TABLE_STATE','This paid order is already assigned to another table.',409);return ['session_id'=>(int)$old['id'],'replayed'=>true];}
        $order=$db->record('customer_orders',$orderId);
        Problem::require($order['status']==='paid','PAYMENT_REQUIRED','A dining entitlement requires a paid order.',409);
        $table=$db->record('dining_tables',$tableId,true);
        Problem::require(in_array($table['status'],['available','occupied'],true),'TABLE_INACTIVE','Select an active dining table.',409);
        $unli=array_values(array_filter($lines,static fn($line)=>(int)$line['is_unli']===1));
        $participants=array_sum(array_map(static fn($line)=>(int)$line['quantity'],$unli));
        Problem::require($participants>0&&$participants<=100000,'PARTICIPANTS','A paid Unli participant count is required.');
        $sid=$db->insert('dining_sessions',['order_id'=>$orderId,'table_id'=>$tableId,'participants'=>$participants]);
        // Only new v0.5.1 cohorts require a roster. Upgrade never labels old diners.
        $db->insert('dining_rosters',['session_id'=>$sid,'roster_required'=>1]);
        foreach($unli as $line){
            $snapshot=MenuOptions::snapshot($db,(int)$line['id']);
            $db->insert('session_entitlements',['session_id'=>$sid,'order_item_id'=>$line['id'],'menu_item_id'=>$line['menu_item_id'],'package_name'=>$line['name'],'participants'=>$line['quantity'],
                'student_rate'=>(int)($snapshot['student_rate']??0),'includes_rice'=>(int)($snapshot['includes_rice']??0),'includes_drinks'=>(int)($snapshot['includes_drinks']??0),'includes_fries'=>(int)($snapshot['includes_fries']??0),
                'unit_price'=>$line['unit_price'],'entitlement_snapshot'=>Crypto::canonical($snapshot)]);
        }
        $db->insert('initial_batches',['session_id'=>$sid,'expected_pieces'=>$participants*6,'recorded_by'=>$actor['id']]);
        $first=$db->lock('SELECT id FROM dining_sessions WHERE table_id=? AND released_at IS NULL ORDER BY id LIMIT 1',[$tableId]);
        $db->update('dining_tables',$tableId,['status'=>'occupied','current_session_id'=>(int)$first['id'],'record_version'=>(int)$table['record_version']+1]);
        return ['session_id'=>$sid,'participants'=>$participants,'replayed'=>false];
    }
    public static function entitlements(Database $db,array $session):array {
        $rows=$db->rows('SELECT * FROM session_entitlements WHERE session_id=? ORDER BY id',[$session['id']]);
        if($rows)return $rows;
        // Preserve old sessions exactly. Do not grant newly configured side packages to them.
        return [['id'=>null,'session_id'=>$session['id'],'order_item_id'=>null,'menu_item_id'=>null,'package_name'=>'Preserved Unli entitlement','participants'=>(int)$session['participants'],'student_rate'=>0,'includes_rice'=>0,'includes_drinks'=>0,'includes_fries'=>0,'unit_price'=>null,'legacy'=>true]];
    }
    public static function eligibleParticipants(Database $db,array $session,string $kind):int {
        if($kind==='wings')return (int)$session['participants'];
        $field=match($kind){'rice'=>'includes_rice','drinks'=>'includes_drinks','fries'=>'includes_fries',default=>throw new \LogicException('Unknown service kind.')};
        $n=0;foreach(self::entitlements($db,$session)as $row)if((int)$row[$field]===1)$n+=(int)$row['participants'];
        return $n;
    }
    public static function roster(Database $db,int $session):?array {
        // Mutations lock the cohort first. Read the current committed roster,
        // rather than a repeatable-read snapshot made before that lock waited.
        return $db->one('SELECT * FROM dining_rosters WHERE session_id=?'.($db->inTransaction()&&$db->driver->dialect()==='mysql'?' FOR SHARE':''),[$session]);
    }
    public static function diners(Database $db,Clock $clock,int $session):array {
        $rows=$db->rows('SELECT d.*,e.package_name,e.includes_rice,e.includes_drinks,e.includes_fries,e.student_rate FROM dining_diners d JOIN session_entitlements e ON e.id=d.entitlement_id WHERE d.session_id=? ORDER BY d.slot_number'.($db->inTransaction()&&$db->driver->dialect()==='mysql'?' FOR SHARE':''),[$session]);
        foreach($rows as &$r){
            $r['effective_status']=$r['status']==='active'&&$clock->expired($r['deadline'])?'ended':$r['status'];
            $r['remaining_seconds']=$r['effective_status']==='active'?max(0,strtotime($r['deadline'].' UTC')-$clock->timestamp()):0;
        }unset($r);
        return $rows;
    }
    /** Persist aggregate presentation fields without changing a single diner clock. */
    public static function synchronize(Database $db,Clock $clock,array $session):array {
        Problem::require($db->inTransaction(),'TRANSACTION','Diner synchronization requires a transaction.',500);
        $diners=self::diners($db,$clock,(int)$session['id']);
        if(!$diners)return $session;
        $starts=array_values(array_filter(array_column($diners,'start_time')));
        $deadlines=array_values(array_filter(array_column($diners,'deadline')));
        $pending=count(array_filter($diners,static fn($d)=>$d['status']==='waiting'));
        $active=count(array_filter($diners,static fn($d)=>$d['effective_status']==='active'));
        $updates=['record_version'=>(int)$session['record_version']+1];
        if($starts){
            sort($starts);sort($deadlines);$updates+=['start_time'=>$starts[0],'deadline'=>end($deadlines),'status'=>$active||$pending?'active':'ended'];
            if(!$active&&!$pending){$ends=array_values(array_filter(array_map(static fn($d)=>$d['end_time']??$d['deadline'],$diners)));sort($ends);$updates['end_time']=$ends?end($ends):$clock->now();}
        }elseif(!$pending)$updates+=['status'=>'cancelled','end_time'=>$clock->now()];
        $db->update('dining_sessions',(int)$session['id'],$updates);
        return [...$session,...$updates];
    }
}
