<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Crypto,Clock,Input,Problem,Audit};
use Eclissi\Security\Gate;
final class Sessions {
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Inventory $inventory,private Pos $pos,private Audit $audit){
    }
    public function list(array $actor, array $filters = []): array {
        $current=$this->gate->check($actor, ['cashier','lead','kitchen','administrator','owner'],false,false,true);
        $view = Input::choice($filters['view'] ?? 'active', ['active','history','initial','all']);
        $where = match ($view) {
            'active' => "s.released_at IS NULL OR b.status NOT IN ('served','cancelled')",
            'initial' => "b.status NOT IN ('served','cancelled')",
            'history' => "s.released_at IS NOT NULL AND b.status IN ('served','cancelled')",
            default => '',
        };
        $params=[];
        if(!empty($filters['table_id'])){$where=($where!==''?'('.$where.') AND ':'').'s.table_id=?';$params[]=Input::id($filters['table_id']);}
        if(isset($filters['session_id'])){$id=Input::id($filters['session_id']);$where=($where!==''?'('.$where.') AND ':'').'s.id=?';$params[]=$id;}
        $result = \Eclissi\Core\Page::query($this->db,
            's.*,t.table_number,o.service_hold,b.id AS batch_id,b.status AS batch_status,b.expected_pieces,b.record_version AS batch_version',
            'FROM dining_sessions s JOIN dining_tables t ON t.id=s.table_id JOIN customer_orders o ON o.id=s.order_id JOIN initial_batches b ON b.session_id=s.id',
            $where, $params, in_array($view, ['active','initial'], true) ? 's.id ASC' : 's.id DESC', $filters);
        foreach ($result['items'] as &$r) {
            $r['effective_status'] = $r['status']==='active' && $this->clock->expired($r['deadline']) ? 'ended' : $r['status'];
            $r['remaining_seconds'] = $r['status']==='active' ? max(0, strtotime($r['deadline'].' UTC')-$this->clock->timestamp()) : 0;
            $r['batch_flavors'] = $this->db->rows("SELECT bf.id,bf.flavor_id,COALESCE(NULLIF(fp.display_name,''),f.name) AS name,bf.pieces FROM initial_batch_flavors bf JOIN flavors f ON f.id=bf.flavor_id LEFT JOIN flavor_profiles fp ON fp.flavor_id=f.id WHERE bf.batch_id=?", [$r['batch_id']]);
            $r['entitlements']=DiningGroups::entitlements($this->db,$r);
            if($current['role']==='kitchen')foreach($r['entitlements'] as &$entitlement){unset($entitlement['unit_price'],$entitlement['entitlement_snapshot']);}unset($entitlement);
            $roster=DiningGroups::roster($this->db,(int)$r['id']);
            $r['diners']=DiningGroups::diners($this->db,$this->clock,(int)$r['id']);
            $r['roster_required']=$roster&&(int)$roster['roster_required']===1;
            $r['roster_registered']=$roster&&$roster['registered_at']!==null;
            $r['naming_mode']=$r['roster_registered']?'named':($r['roster_required']?'registration_required':'legacy_group');
            $r['waiting_diners']=0;$r['active_diners']=0;
            if($r['diners']){
                $r['waiting_diners']=count(array_filter($r['diners'],static fn($d)=>$d['status']==='waiting'));
                $r['active_diners']=count(array_filter($r['diners'],static fn($d)=>$d['effective_status']==='active'));
                if(!in_array($r['status'],['ended','cancelled'],true))$r['effective_status']=$r['active_diners']?'active':($r['waiting_diners']?'awaiting_diners':'ended');
            }
            $r['fries_participants']=DiningGroups::eligibleParticipants($this->db,$r,'fries');
            $r['rice_participants']=DiningGroups::eligibleParticipants($this->db,$r,'rice');
            $r['drinks_participants']=DiningGroups::eligibleParticipants($this->db,$r,'drinks');
            $r['table_session_count']=(int)$this->db->one('SELECT COUNT(*) AS n FROM dining_sessions WHERE table_id=? AND released_at IS NULL',[$r['table_id']])['n'];
        }
        return $result;
    }
    public function refills(array $actor, int $session = 0, array $filters = []): array {
        $this->gate->check($actor, ['cashier','lead','kitchen','administrator','owner'],false,false,true);
        $view = Input::choice($filters['view'] ?? ($session ? 'all' : 'active'), ['active','history','all']);
        $where = []; $params = [];
        if ($session) { $where[] = 'r.session_id=?'; $params[] = $session; }
        if ($view === 'active') $where[] = "r.status IN ('pending_kitchen','in_progress')";
        if ($view === 'history') $where[] = "r.status IN ('completed','cancelled')";
        $result = \Eclissi\Core\Page::query($this->db, 'r.*,s.table_id,t.table_number,o.service_hold',
            'FROM refill_requests r JOIN dining_sessions s ON s.id=r.session_id JOIN dining_tables t ON t.id=s.table_id JOIN customer_orders o ON o.id=s.order_id',
            implode(' AND ', $where), $params, $view === 'active' ? 'r.id ASC' : 'r.id DESC', $filters);
        foreach ($result['items'] as &$r){
            $r['diners']=$this->db->rows('SELECT d.diner_id,d.display_name_snapshot AS display_name,d.package_name_snapshot AS package_name,g.slot_number FROM refill_diners d JOIN dining_diners g ON g.id=d.diner_id WHERE d.refill_id=? ORDER BY g.slot_number',[$r['id']]);
            $r['flavors'] = $this->db->rows("SELECT rf.flavor_id,COALESCE(NULLIF(fp.display_name,''),f.name) AS name,rf.pieces FROM refill_flavors rf JOIN flavors f ON f.id=rf.flavor_id LEFT JOIN flavor_profiles fp ON fp.flavor_id=f.id WHERE rf.refill_id=?", [$r['id']]);
            $detail=$this->db->one("SELECT d.*,COALESCE(NULLIF(fp.display_name,''),f.name) AS flavor_name FROM refill_service_details d LEFT JOIN flavors f ON f.id=d.flavor_id LEFT JOIN flavor_profiles fp ON fp.flavor_id=f.id WHERE d.refill_id=?",[$r['id']]);
            $r['service_kind']=$detail['service_kind']??'wings';$r['quantity']=$detail?(int)$detail['quantity']:array_sum(array_column($r['flavors'],'pieces'));
            $r['portion_label']=$detail['portion_label']??'wing pieces';$r['flavor_id']=$detail['flavor_id']??null;$r['flavor_name']=$detail['flavor_name']??null;
            $r['inventory_mode']='manual';
            $r['recipe_status']='manual';
            $r['recipe_notes']='Ingredient stock is recorded separately in Inventory.';
            if($r['service_kind']!=='wings'&&$r['portion_label']==='')$r['portion_label']=self::defaultPortionLabel($r['service_kind']);

        }
        return $result;
    }
    /** Names identify service slots, not legal identity. Each slot retains its paid package. */
    public function saveDiners(array $actor,array $data):array {
        $this->gate->check($actor,['lead','cashier','kitchen'],false,false,true);
        Input::exactKeys($data,['session_id','version','diners']);$sid=Input::id($data['session_id']??0);
        $input=$data['diners']??null;Problem::require(is_array($input)&&array_is_list($input)&&count($input)>0&&count($input)<=100000,'DINERS','Enter one name or nickname for each paid Unli customer.');
        $names=[];foreach($input as $d){Problem::require(is_array($d),'DINERS','Enter each diner as a name and package.');Input::exactKeys($d,['entitlement_id','display_name']);$names[]=['entitlement_id'=>Input::id($d['entitlement_id']??0),'display_name'=>Input::text($d['display_name']??'',80)];}
        return $this->db->transaction(function()use($actor,$data,$sid,$names){
            $this->gate->check($actor,['lead','cashier','kitchen'],false,true,true);$s=$this->db->record('dining_sessions',$sid);$o=$this->db->record('customer_orders',(int)$s['order_id'],true);$s=$this->db->record('dining_sessions',$sid,true);Input::version($s,$data['version']??0);
            Problem::require(in_array($s['status'],['not_started','active'],true)&&$s['released_at']===null&&!(int)$o['service_hold'],'SESSION_ENDED','Only an open paid group can register diners.',409);
            $policy=DiningGroups::roster($this->db,$sid);Problem::require(!$policy||$policy['registered_at']===null,'ROSTER_EXISTS','This group already has a roster. Correct a diner name without replacing the paid slots or clocks.',409);
            Problem::require(!$this->db->one('SELECT id FROM dining_diners WHERE session_id=?',[$sid]),'ROSTER_EXISTS','This group already has diner records.',409);
            Problem::require(count($names)===(int)$s['participants'],'DINER_COUNT','Register exactly one diner for every paid Unli participant.');
            $entitlements=$this->db->rows('SELECT * FROM session_entitlements WHERE session_id=? ORDER BY id',[$sid]);$expected=[];$actual=[];
            foreach($entitlements as $e)$expected[(int)$e['id']]=(int)$e['participants'];
            Problem::require($expected!==[],'LEGACY_ENTITLEMENT','This historical group has no saved package allocation. Preserve its existing group timer.');
            foreach($names as $d){Problem::require(isset($expected[$d['entitlement_id']]),'DINER_PACKAGE','Choose a paid package from this group.');$actual[$d['entitlement_id']]=($actual[$d['entitlement_id']]??0)+1;}
            ksort($actual);ksort($expected);Problem::require($actual===$expected,'DINER_PACKAGE','Names must match the participant count of every paid package.');
            if(!$policy){$pid=$this->db->insert('dining_rosters',['session_id'=>$sid,'roster_required'=>0]);$policy=$this->db->record('dining_rosters',$pid);}
            foreach($names as $index=>$d){
                $legacyStarted=$s['start_time']!==null;
                $this->db->insert('dining_diners',['session_id'=>$sid,'entitlement_id'=>$d['entitlement_id'],'slot_number'=>$index+1,'display_name'=>$d['display_name'],'status'=>$legacyStarted?($this->clock->expired($s['deadline'])?'ended':'active'):'waiting','start_time'=>$s['start_time'],'deadline'=>$s['deadline'],'end_time'=>$legacyStarted&&$this->clock->expired($s['deadline'])?$s['deadline']:null,'started_by'=>$s['started_by']]);
            }
            $this->db->update('dining_rosters',(int)$policy['id'],['registered_by'=>$actor['id'],'registered_at'=>$this->clock->now(),'record_version'=>(int)$policy['record_version']+1]);
            $this->db->update('dining_sessions',$sid,['record_version'=>(int)$s['record_version']+1]);
            $this->audit->record((int)$actor['id'],'diner.roster_registered','session:'.$sid,['participants'=>count($names),'inherited_original_clock'=>$s['start_time']!==null]);
            return ['session_id'=>$sid,'diners'=>DiningGroups::diners($this->db,$this->clock,$sid),'message'=>'Diners registered. Each first handoff starts that person\'s two-hour timer.'];
        });
    }
    private function dinerIds(mixed $input):array {
        Problem::require(is_array($input)&&array_is_list($input)&&count($input)>0&&count($input)<=100000,'DINERS','Select at least one named diner.');$ids=[];
        foreach($input as $value){$id=Input::id($value);Problem::require(!isset($ids[$id]),'DINERS','Select each diner only once.');$ids[$id]=$id;}
        sort($ids,SORT_NUMERIC);return $ids;
    }
    public function renameDiner(array $actor,array $data):array {
        $this->gate->check($actor,['lead','cashier','kitchen'],false,false,true);Input::exactKeys($data,['id','version','display_name']);$id=Input::id($data['id']??0);$name=Input::text($data['display_name']??'',80);
        return $this->db->transaction(function()use($actor,$data,$id,$name){
            $this->gate->check($actor,['lead','cashier','kitchen'],false,true,true);$d=$this->db->record('dining_diners',$id);$s=$this->db->record('dining_sessions',(int)$d['session_id'],true);$d=$this->db->record('dining_diners',$id,true);Input::version($d,$data['version']??0);
            Problem::require($s['released_at']===null,'SESSION_ENDED','A departed group\'s names are retained as recorded.',409);
            $this->db->update('dining_diners',$id,['display_name'=>$name,'record_version'=>(int)$d['record_version']+1]);
            $this->audit->record((int)$actor['id'],'diner.name_corrected','diner:'.$id,['clock_unchanged'=>true]);return ['id'=>$id,'message'=>'Name corrected. The paid package and timer are unchanged.'];
        });
    }
    /** Called after locking order -> session -> initial batch, with no stock mutation. */
    private function handoffNamed(array $actor,array $s,array $batch,array $ids):array {
        $policy=DiningGroups::roster($this->db,(int)$s['id']);
        Problem::require($policy&&$policy['registered_at']!==null,'DINERS_REQUIRED','Register a name or nickname for every paid diner before the first handoff.',409);
        Problem::require($batch['status']==='ready'&&in_array($s['status'],['not_started','active'],true)&&$s['released_at']===null,'BATCH_STATE','The prepared initial batch must be ready before a diner receives it.',409);
        $rows=DiningGroups::diners($this->db,$this->clock,(int)$s['id']);$byId=array_column($rows,null,'id');
        foreach($ids as $id){Problem::require(isset($byId[$id]),'DINER_GROUP','Select diners from this paid group.',403);Problem::require($byId[$id]['status']==='waiting'&&$byId[$id]['start_time']===null,'DINER_STARTED','This diner already received the initial serving. Its timer cannot restart.',409);}
        foreach($ids as $id){$d=$byId[$id];$this->db->update('dining_diners',$id,['status'=>'active','start_time'=>$this->clock->now(),'deadline'=>$this->clock->after(7200),'started_by'=>$actor['id'],'record_version'=>(int)$d['record_version']+1]);}
        $allServed=count($ids)===count(array_filter($rows,static fn($d)=>$d['status']==='waiting'));
        $this->db->update('initial_batches',(int)$batch['id'],['status'=>$allServed?'served':'ready','served_at'=>$allServed?$this->clock->now():null,'record_version'=>(int)$batch['record_version']+1]);
        if($s['started_by']===null){$this->db->update('dining_sessions',(int)$s['id'],['started_by'=>$actor['id']]);$s['started_by']=$actor['id'];}
        DiningGroups::synchronize($this->db,$this->clock,$s);
        $this->audit->record((int)$actor['id'],'diner.initial_handoff','session:'.$s['id'],['diner_ids'=>$ids,'all_served'=>$allServed,'duration_seconds'=>7200]);
        return ['session_id'=>(int)$s['id'],'diner_ids'=>$ids,'all_served'=>$allServed,'message'=>'Two-hour timers started for the selected diners.'];
    }
    public function handoffDiners(array $actor,array $data):array {
        $this->gate->check($actor,['lead','cashier','kitchen'],false,false,true);Input::exactKeys($data,['session_id','version','diner_ids','handoff_confirmed']);$sid=Input::id($data['session_id']??0);$ids=$this->dinerIds($data['diner_ids']??null);
        Problem::require(($data['handoff_confirmed']??false)===true,'HANDOFF','Confirm the initial serving was actually handed to the selected diners.');
        return $this->db->transaction(function()use($actor,$data,$sid,$ids){
            $this->gate->check($actor,['lead','cashier','kitchen'],false,true,true);$s=$this->db->record('dining_sessions',$sid);$o=$this->db->record('customer_orders',(int)$s['order_id'],true);$s=$this->db->record('dining_sessions',$sid,true);Input::version($s,$data['version']??0);$batch=$this->db->lock('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);
            Problem::require(!(int)$o['service_hold'],'SERVICE_HELD','Resolve the order hold before handing off food.',409);
            return $this->handoffNamed($actor,$s,$batch,$ids);
        });
    }
    public function endDiner(array $actor,array $data):array {
        $this->gate->check($actor,['lead','cashier','kitchen'],false,false,true);Input::exactKeys($data,['id','version','confirmed']);$id=Input::id($data['id']??0);Problem::require(($data['confirmed']??false)===true,'CONFIRM','Confirm this diner has finished.');
        return $this->db->transaction(function()use($actor,$data,$id){
            $this->gate->check($actor,['lead','cashier','kitchen'],false,true,true);$d=$this->db->record('dining_diners',$id);$s=$this->db->record('dining_sessions',(int)$d['session_id'],true);$d=$this->db->record('dining_diners',$id,true);Input::version($d,$data['version']??0);Problem::require($d['status']==='active','DINER_STATE','Only a diner whose timer has started can finish.',409);
            $this->db->update('dining_diners',$id,['status'=>'ended','end_time'=>$this->clock->expired($d['deadline'])?$d['deadline']:$this->clock->now(),'record_version'=>(int)$d['record_version']+1]);DiningGroups::synchronize($this->db,$this->clock,$s);
            $this->audit->record((int)$actor['id'],'diner.ended','diner:'.$id);return ['id'=>$id,'message'=>'This diner can no longer request a refill. Accepted food requests remain recorded.'];
        });
    }
    private function allocations(mixed $values):array{
        Problem::require(is_array($values)&&array_is_list($values)&&count($values)>0&&count($values)<=30,'FLAVORS','Choose at least one available flavor.');
        $seen=[];
        $out=[];
        foreach($values as $v){
            Problem::require(is_array($v),'FLAVORS','Choose a flavor and its 3-piece portions.');
            Input::exactKeys($v,['flavor_id','pieces']);
            $id=Input::id($v['flavor_id']??0);
            $qty=Input::integer($v['pieces']??0,1,600000);
            Problem::require(!isset($seen[$id]),'FLAVORS','Combine repeated flavors.');
            $seen[$id]=true;
            MenuOptions::flavor($this->db,$id,'wing');
            $out[]=['flavor_id'=>$id,'pieces'=>$qty];
        }
        return $out;
    }
    public function setInitialFlavors(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead','kitchen'],true,false,true);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['cashier','lead','kitchen'],true,true,true);
            $id=Input::id($data['batch_id']??0);
            $r=$this->db->record('initial_batches',$id);
            $s=$this->db->record('dining_sessions',(int)$r['session_id']);
            $o=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $s=$this->db->record('dining_sessions',(int)$s['id'],true);
            $r=$this->db->record('initial_batches',$id,true);
            Input::version($r,$data['version']??0);
            Problem::require($r['status']==='pending_kitchen'&&$s['status']==='not_started'&&!(int)$o['service_hold'],'BATCH_STATE','Initial flavors cannot change after preparation or while service is held.',409);
            $flavors=$this->allocations($data['flavors']??null);
            UnliPortions::initial($flavors,(int)$r['expected_pieces'],'PIECES');
            $this->db->run('DELETE FROM initial_batch_flavors WHERE batch_id=?',[$id]);
            foreach($flavors as $f)$this->db->insert('initial_batch_flavors',['batch_id'=>$id,...$f]);
            $this->db->update('initial_batches',$id,['record_version'=>(int)$r['record_version']+1]);
            $this->audit->record((int)$actor['id'],'batch.flavors_set','batch:'.$id,['pieces'=>$r['expected_pieces']]);
            return ['id'=>$id];
        });
    }
    public function updateInitial(array $actor,array $data):array{
        $target=Input::choice($data['status']??'',['in_progress','ready','served','cancelled']);
        $roles=$target==='served'?['cashier','lead','kitchen']:['kitchen','lead'];
        $this->gate->check($actor,$roles,true,false,true);
        return $this->db->transaction(function()use($actor,$data,$target,$roles){
            $this->gate->check($actor,$roles,true,true,true);
            $id=Input::id($data['id']??0);
            $b=$this->db->record('initial_batches',$id);
            $s=$this->db->record('dining_sessions',(int)$b['session_id']);
            $o=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $s=$this->db->record('dining_sessions',(int)$s['id'],true);
            $b=$this->db->record('initial_batches',$id,true);
            Input::version($b,$data['version']??0);
            $allowed=['pending_kitchen'=>['in_progress','cancelled'],'in_progress'=>['ready','cancelled'],'ready'=>['served','cancelled']];
            Problem::require(in_array($target,$allowed[$b['status']]??[],true),'BATCH_STATE','That initial-batch transition is not allowed.',409);
            Problem::require(!(int)$o['service_hold']||$target==='cancelled','SERVICE_HELD','Refund/reconciliation hold blocks preparation and handoff.',409);
            if($target==='served'){
                $policy=DiningGroups::roster($this->db,(int)$s['id']);
                Problem::require(!$policy||(int)$policy['roster_required']===0||$policy['registered_at']!==null,'DINERS_REQUIRED','Register one name or nickname for every paid diner before handoff.',409);
                if($policy&&$policy['registered_at']!==null){
                    Problem::require(($data['handoff_confirmed']??false)===true,'HANDOFF','Confirm the initial serving was actually handed to every remaining named diner.');
                    $ids=array_map(static fn($d)=>(int)$d['id'],array_values(array_filter(DiningGroups::diners($this->db,$this->clock,(int)$s['id']),static fn($d)=>$d['status']==='waiting')));
                    Problem::require($ids!==[],'DINER_STARTED','Every named diner already received the initial serving.',409);
                    return ['id'=>$id,...$this->handoffNamed($actor,$s,$b,$ids)];
                }
            }
            $updates=['status'=>$target,'record_version'=>(int)$b['record_version']+1];
            if($target==='in_progress'){
                $flavors=$this->db->rows('SELECT * FROM initial_batch_flavors WHERE batch_id=? ORDER BY id',[$id]);
                Problem::require(array_sum(array_column($flavors,'pieces'))===(int)$b['expected_pieces'],'FLAVORS','Complete the initial flavor allocation first.');
                // Preparation is a kitchen event; actual stock use is logged separately.
                $updates['prepared_at']=$this->clock->now();
            }
            if($target==='served'){
                Problem::require($s['status']==='not_started'&&($data['handoff_confirmed']??false)===true,'HANDOFF','Confirm the first batch was actually handed to the group.');
                $this->db->update('dining_sessions',(int)$s['id'],['status'=>'active','started_by'=>$actor['id'],'start_time'=>$this->clock->now(),'deadline'=>$this->clock->after(7200),'record_version'=>(int)$s['record_version']+1]);
                $updates['served_at']=$this->clock->now();
            }
            if($target==='cancelled'){
                $this->db->run("UPDATE dining_diners SET status='cancelled',end_time=?,record_version=record_version+1 WHERE session_id=? AND status='waiting'",[$this->clock->now(),$s['id']]);
                if($s['status']==='not_started')$this->db->update('dining_sessions',(int)$s['id'],['status'=>'cancelled','end_time'=>$this->clock->now(),'record_version'=>(int)$s['record_version']+1]);
                elseif($this->db->one('SELECT id FROM dining_diners WHERE session_id=?',[$s['id']]))DiningGroups::synchronize($this->db,$this->clock,$s);
            }
            $this->db->update('initial_batches',$id,$updates);
            $this->audit->record((int)$actor['id'],'batch.'.$target,'batch:'.$id,['stock_reversed'=>false]);
            return ['id'=>$id];
        });
    }
    public function logRefill(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead','kitchen'],true,false,true);
        $sid=Input::id($data['session_id']??0);
        $key=Input::key($data['submission_key']??'');
        $kind=Input::choice($data['kind']??'wings',['wings','rice','drinks','fries']);
        $input=$data['flavors']??[];$quantity=$kind==='wings'?0:Input::integer($data['quantity']??0,1,1000);
        $flavor=$kind==='fries'?Input::id($data['flavor_id']??0):null;
        if($kind!=='wings')Problem::require($input===[],'REFILL_KIND','Side portions do not accept wing-piece allocations.');
        if($kind!=='fries')Problem::require(empty($data['flavor_id']),'REFILL_KIND','Only a fries portion uses the side flavor field.');
        $dinerIds=array_key_exists('diner_ids',$data)?$this->dinerIds($data['diner_ids']):[];
        $request=$kind==='wings'?['session'=>$sid,'flavors'=>$input,'actor'=>(int)$actor['id']]:['session'=>$sid,'kind'=>$kind,'quantity'=>$quantity,'flavor_id'=>$flavor,'actor'=>(int)$actor['id']];
        if($dinerIds)$request['diner_ids']=$dinerIds;$hash=hash('sha256',Crypto::canonical($request));
        return $this->db->transaction(function()use($actor,$sid,$key,$input,$hash,$kind,$quantity,$flavor,$dinerIds){
            $this->gate->check($actor,['cashier','lead','kitchen'],true,true,true);
            $old=$this->db->one('SELECT * FROM refill_requests WHERE submission_key=?',[$key]);
            if($old){
                Problem::require(hash_equals($old['submission_hash'],$hash),'IDEMPOTENCY_CONFLICT','Refill key already contains another request.',409);
                return ['id'=>(int)$old['id'],'replayed'=>true];
            }
            $s=$this->db->record('dining_sessions',$sid);
            $o=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $s=$this->db->record('dining_sessions',$sid,true);
            // Recheck after serializing the cohort; a concurrent retry may now be visible.
            $old=$this->db->lock('SELECT * FROM refill_requests WHERE submission_key=?',[$key]);
            if($old){Problem::require(hash_equals($old['submission_hash'],$hash),'IDEMPOTENCY_CONFLICT','Refill key already contains another request.',409);return ['id'=>(int)$old['id'],'replayed'=>true];}
            $policy=DiningGroups::roster($this->db,$sid);
            Problem::require(!$policy||(int)$policy['roster_required']===0||$policy['registered_at']!==null,'DINERS_REQUIRED','Register the paid diner roster before requesting refills.',409);
            $named=$policy&&$policy['registered_at']!==null;$selected=[];
            Problem::require($s['status']==='active'&&($named||!$this->clock->expired($s['deadline']))&&$s['released_at']===null&&!(int)$o['service_hold'],'SESSION_ENDED','The session can no longer accept a new refill.',409);
            if($named){
                Problem::require($dinerIds!==[],'DINERS_REQUIRED','Choose which named diners are receiving this refill.');
                $all=array_column(DiningGroups::diners($this->db,$this->clock,$sid),null,'id');
                foreach($dinerIds as $did){
                    Problem::require(isset($all[$did]),'DINER_GROUP','A refill cannot use another group\'s diner.',403);$d=$all[$did];
                    Problem::require($d['effective_status']==='active','DINER_ENDED','A selected diner has not received the initial serving or has finished the two-hour session.',409);
                    Problem::require($kind==='wings'||(int)$d['includes_'.$kind]===1,'ENTITLEMENT','A selected diner\'s paid package does not include '.$kind.'.',403);$selected[]=$d;
                }
                $eligible=count($selected);
            }else{Problem::require($dinerIds===[],'DINER_GROUP','Register this historical group before selecting diner records.');$eligible=DiningGroups::eligibleParticipants($this->db,$s,$kind);}
            Problem::require($eligible>0,'ENTITLEMENT','This paid order does not include '.$kind.' portions. Another group at the same table cannot supply its entitlement.',403);
            if($named){
                $marks=implode(',',array_fill(0,count($dinerIds),'?'));
                // The cohort is already locked. A current shared read sees a
                // preceding round committed while this transaction waited,
                // without granting UPDATE rights on immutable diner snapshots.
                $sql="SELECT r.id FROM refill_requests r LEFT JOIN refill_service_details d ON d.refill_id=r.id LEFT JOIN refill_diners rd ON rd.refill_id=r.id WHERE r.session_id=? AND r.status IN ('pending_kitchen','in_progress') AND COALESCE(d.service_kind,'wings')=? AND (rd.diner_id IN ($marks) OR rd.id IS NULL) ORDER BY r.id LIMIT 1";
                $pending=$this->db->one($sql.($this->db->driver->dialect()==='mysql'?' FOR SHARE':''),[$sid,$kind,...$dinerIds]);
            }
            else $pending=$this->db->lock("SELECT r.id FROM refill_requests r LEFT JOIN refill_service_details d ON d.refill_id=r.id WHERE r.session_id=? AND r.status IN ('pending_kitchen','in_progress') AND COALESCE(d.service_kind,'wings')=? ORDER BY r.id LIMIT 1",[$sid,$kind]);
            Problem::require(!$pending,'REFILL_PENDING','Finish or cancel the selected diners\' pending '.$kind.' request before another round.',409);
            $flavors=$kind==='wings'?$this->allocations($input):[];
            if($kind==='wings'){
                UnliPortions::refill($flavors,$eligible);
                $quantity=array_sum(array_column($flavors,'pieces'));
            }
            else Problem::require($quantity<=$eligible,'PORTION_LIMIT','A side round cannot exceed the number of participants with that paid entitlement.');
            if($flavor!==null)MenuOptions::flavor($this->db,$flavor,'fries');
            $portion=$kind==='wings'?null:$this->servingLabel($kind,true);
            $id=$this->db->insert('refill_requests',['session_id'=>$sid,'staff_id'=>$actor['id'],'refill_number'=>$s['next_refill_number'],'submission_key'=>$key,'submission_hash'=>$hash,'created_at'=>$this->clock->now()]);
            foreach($selected as $d)$this->db->insert('refill_diners',['refill_id'=>$id,'diner_id'=>$d['id'],'display_name_snapshot'=>$d['display_name'],'package_name_snapshot'=>$d['package_name']]);
            foreach($flavors as $f)$this->db->insert('refill_flavors',['refill_id'=>$id,...$f]);
            $this->db->insert('refill_service_details',['refill_id'=>$id,'service_kind'=>$kind,'quantity'=>$quantity,'flavor_id'=>$flavor,'portion_id'=>$portion['portion_id']??null,'portion_version'=>$portion['portion_version']??null,'portion_label'=>$kind==='wings'?'wing pieces':($portion['portion_label']??'')]);
            $this->db->update('dining_sessions',$sid,['next_refill_number'=>(int)$s['next_refill_number']+1,'record_version'=>(int)$s['record_version']+1]);
            $this->audit->record((int)$actor['id'],'refill.created','refill:'.$id,['session_id'=>$sid,'service_kind'=>$kind,'quantity'=>$quantity,'portion_label'=>$portion['portion_label']??null,'diner_ids'=>$dinerIds]);
            return ['id'=>$id,'replayed'=>false,'service_kind'=>$kind,'quantity'=>$quantity,'recipe_status'=>'manual','inventory_mode'=>'manual','message'=>'Refill queued for this paid order. Ingredient use is recorded separately.'];
        });
    }
    public function updateRefill(array $actor,array $data):array{
        $this->gate->check($actor,['kitchen','lead'],true,false,true);
        $target=Input::choice($data['status']??'',['in_progress','completed','cancelled']);
        return $this->db->transaction(function()use($actor,$data,$target){
            $this->gate->check($actor,['kitchen','lead'],true,true,true);
            $id=Input::id($data['id']??0);
            $r=$this->db->record('refill_requests',$id);
            $s=$this->db->record('dining_sessions',(int)$r['session_id']);
            $o=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $this->db->record('dining_sessions',(int)$s['id'],true);
            $r=$this->db->record('refill_requests',$id,true);
            Input::version($r,$data['version']??0);
            $allowed=['pending_kitchen'=>['in_progress','cancelled'],'in_progress'=>['completed','cancelled']];
            Problem::require(in_array($target,$allowed[$r['status']]??[],true),'REFILL_STATE','A terminal refill cannot reopen or skip preparation.',409);
            Problem::require(!(int)$o['service_hold']||$target==='cancelled','SERVICE_HELD','Only cancellation is available while this order is held.',409);
            $updates=['status'=>$target,'record_version'=>(int)$r['record_version']+1];
            if($target==='in_progress'){
                $detail=$this->db->one('SELECT * FROM refill_service_details WHERE refill_id=?',[$id]);
                if($detail&&$detail['service_kind']!=='wings'){
                    // Keep the accepted label: later label or availability edits do
                    // not invalidate work already accepted by the kitchen.
                    $label=$detail['portion_label']!==''?$detail['portion_label']:self::defaultPortionLabel($detail['service_kind']);
                    $snapshot=['inventory_mode'=>'manual','service_kind'=>$detail['service_kind'],'quantity'=>(int)$detail['quantity'],'portion_label'=>$label];
                    $this->db->update('refill_service_details',(int)$detail['id'],['portion_label'=>$label,'recipe_snapshot'=>Crypto::canonical($snapshot)]);
                }else{
                    $flavors=$this->db->rows('SELECT * FROM refill_flavors WHERE refill_id=? ORDER BY id',[$id]);
                    Problem::require($flavors!==[],'FLAVORS','A wing request must have its saved flavor allocation.',409);
                }
                $updates['prepared_at']=$this->clock->now();
            }
            if($target==='completed')$updates['completed_at']=$this->clock->now();
            $this->db->update('refill_requests',$id,$updates);
            $this->audit->record((int)$actor['id'],'refill.'.$target,'refill:'.$id,['accepted_before_expiry'=>true,'stock_reversed'=>false]);
            return ['id'=>$id];
        });
    }
    private static function defaultPortionLabel(string $kind):string {
        return match($kind){'rice'=>'Rice portion','drinks'=>'Drink serving','fries'=>'Fries portion',default=>'Wing pieces'};
    }
    /** Staff-facing serving labels never require an ingredient recipe. */
    private function servingLabel(string $kind,bool $requireAvailable):array {
        $p=$this->db->one('SELECT * FROM service_portions WHERE service_kind=?',[$kind]);
        if($requireAvailable)Problem::require(!$p||$p['status']!=='inactive','PORTION_UNAVAILABLE','This refill type is currently unavailable. Confirm its availability with the operator.',409);
        return ['portion_id'=>$p?(int)$p['id']:null,'portion_version'=>$p?(int)$p['record_version']:null,'portion_label'=>$p&&$p['portion_label']!==''?$p['portion_label']:self::defaultPortionLabel($kind)];
    }
    public function end(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['id']??0);
        Problem::require(($data['confirmed']??false)===true,'CONFIRM','Confirm ending the session.');
        return $this->db->transaction(function()use($actor,$id,$data){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $s=$this->db->record('dining_sessions',$id,true);
            if($s['status']==='ended')return ['id'=>$id,'replayed'=>true];
            Input::version($s,$data['version']??0);
            Problem::require($s['status']==='active','SESSION_STATE','Only an active session can be ended.');
            $end=$this->clock->expired($s['deadline'])?$s['deadline']:$this->clock->now();
            foreach(DiningGroups::diners($this->db,$this->clock,$id)as $d)if(in_array($d['status'],['waiting','active'],true))$this->db->update('dining_diners',(int)$d['id'],['status'=>$d['status']==='waiting'?'cancelled':'ended','end_time'=>$d['status']==='active'&&$this->clock->expired($d['deadline'])?$d['deadline']:$this->clock->now(),'record_version'=>(int)$d['record_version']+1]);
            $this->db->update('dining_sessions',$id,['status'=>'ended','end_time'=>$end,'record_version'=>(int)$s['record_version']+1]);
            $this->audit->record((int)$actor['id'],'session.ended','session:'.$id);
            return ['id'=>$id,'message'=>'Refill eligibility ended. The table is still occupied.'];
        });
    }
    public function release(array $actor,array $data):array{
        $this->gate->check($actor,['cashier','lead'],true,false,true);
        $id=Input::id($data['id']??0);
        Problem::require(($data['group_departed']??false)===true,'DEPARTURE','Confirm that the group has departed.');
        return $this->db->transaction(function()use($actor,$id,$data){
            $this->gate->check($actor,['cashier','lead'],true,true,true);
            $s=$this->db->record('dining_sessions',$id);
            $t=$this->db->record('dining_tables',(int)$s['table_id'],true);
            // All table membership changes serialize on the physical table before cohort locks.
            $o=$this->db->record('customer_orders',(int)$s['order_id'],true);
            $s=$this->db->record('dining_sessions',$id,true);
            if($s['released_at']!==null)return ['id'=>$id,'replayed'=>true];
            Input::version($s,$data['version']??0);
            Problem::require(in_array($s['status'],['ended','cancelled'],true)||($s['status']==='active'&&$this->clock->expired($s['deadline'])),'SESSION_ACTIVE','End the session before releasing the table.');
            Problem::require(!$this->db->lock("SELECT id FROM initial_batches WHERE session_id=? AND status NOT IN ('served','cancelled')",[$id])&&!$this->db->lock("SELECT id FROM refill_requests WHERE session_id=? AND status NOT IN ('completed','cancelled')",[$id]),'FOOD_PENDING','Finish or cancel all accepted food requests first.');
            Problem::require(!$this->db->lock("SELECT id FROM leftover_penalties WHERE session_id=? AND status='assessed'",[$id]),'PENALTY_PENDING','Collect or independently void outstanding penalties first.');
            $pending=$this->db->lock("SELECT fa.id FROM financial_adjustments fa JOIN payments p ON p.id=fa.payment_id LEFT JOIN leftover_penalties lp ON lp.id=p.penalty_id WHERE (p.order_id=? OR lp.session_id=?) AND fa.status IN ('reserved','settling','reconciliation_required')",[$s['order_id'],$id]);
            Problem::require(!$pending,'RECONCILIATION','Resolve the pending settlement before table release.');
            $updates=['released_at'=>$this->clock->now(),'record_version'=>(int)$s['record_version']+1];
            if($s['status']==='active')$updates+=[ 'status'=>'ended','end_time'=>$s['deadline'] ];
            $this->db->update('dining_sessions',$id,$updates);
            $remaining=$this->db->lock('SELECT id FROM dining_sessions WHERE table_id=? AND released_at IS NULL ORDER BY id LIMIT 1',[$t['id']]);
            $visit=$this->db->one('SELECT id FROM table_visits WHERE active_table_id=?',[$t['id']]);
            $this->db->update('dining_tables',(int)$t['id'],['current_session_id'=>$remaining?(int)$remaining['id']:null,'status'=>$remaining||$visit?'occupied':'available','record_version'=>(int)$t['record_version']+1]);
            $this->audit->record((int)$actor['id'],'table.released','session:'.$id,['table_id'=>$t['id'],'other_group_remains'=>$remaining!==null]);
            return ['id'=>$id,'table_available'=>$remaining===null&&$visit===null,'message'=>$remaining?'Group released. Other paid groups still occupy this table.':($visit?'Unli group released. Release the table visit when all guests have left.':'Last group released; the table is available.')];
        });
    }
    public function expire():int{
        $count=0;
        // A waiting named diner keeps the cohort open; their own clock has not begun.
        foreach($this->db->rows("SELECT DISTINCT session_id FROM dining_diners WHERE status='active' AND deadline<=?",[$this->clock->now()])as $r){
            $this->db->transaction(function()use($r,&$count){
                $s=$this->db->record('dining_sessions',(int)$r['session_id'],true);$changed=false;
                foreach(DiningGroups::diners($this->db,$this->clock,(int)$s['id'])as $d)if($d['status']==='active'&&$this->clock->expired($d['deadline'])){
                    $this->db->update('dining_diners',(int)$d['id'],['status'=>'ended','end_time'=>$d['deadline'],'record_version'=>(int)$d['record_version']+1]);$this->audit->record(null,'diner.expired','diner:'.$d['id']);$changed=true;
                }
                if($changed){$updated=DiningGroups::synchronize($this->db,$this->clock,$s);if($s['status']!=='ended'&&$updated['status']==='ended'){$this->audit->record(null,'session.expired','session:'.$s['id']);$count++;}}
            });
        }
        foreach($this->db->rows("SELECT s.id FROM dining_sessions s WHERE s.status='active' AND s.deadline<=? AND NOT EXISTS (SELECT 1 FROM dining_diners d WHERE d.session_id=s.id)",[$this->clock->now()])as $r){
            $this->db->transaction(function()use($r,&$count){
                $s=$this->db->record('dining_sessions',(int)$r['id'],true);
                if($s['status']==='active'&&$this->clock->expired($s['deadline'])){
                    $this->db->update('dining_sessions',(int)$s['id'],['status'=>'ended','end_time'=>$s['deadline'],'record_version'=>(int)$s['record_version']+1]);
                    $this->audit->record(null,'session.expired','session:'.$s['id']);
                    $count++;
                }
            });
        }
        return $count;
    }
}
