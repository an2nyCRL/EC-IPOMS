<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal,Problem};
use EclissiTests\Fixture;

$results=[];$failed=0;
function penaltyTest(string $name,callable $run):void {
    global $results,$failed;
    try{$run();$results[]=['name'=>$name,'status'=>'PASS'];echo "PASS $name\n";}
    catch(Throwable $e){$failed++;$results[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: ".$e->getMessage()."\n";}
}
function penaltySame(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException('Expected '.json_encode($expected).' got '.json_encode($actual));}
function penaltyReject(callable $run,string $code):void {try{$run();}catch(Problem $e){penaltySame($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
function penaltySetup():Fixture {
    $f=new Fixture();$a=$f->app;$db=$a->db;
    $category=$a->inventory->category($f->actor('lead'),['name'=>'Synthetic penalty fixture']);
    $item=$a->inventory->create($f->actor('lead'),['name'=>'Synthetic raw wings','category_id'=>$category['id'],'unit'=>'piece','reorder_level'=>'0']);
    $a->inventory->receive($f->actor('lead'),['inventory_id'=>$item['id'],'quantity'=>'1000','submission_key'=>Crypto::token()]);
    $flavor=$a->catalog->flavor($f->actor('owner1'),['name'=>'Synthetic original','spice_level'=>0]);
    // An explicit existing recipe fixture remains valid if operational tracking is manual.
    $db->insert('stock_mappings',['flavor_id'=>$flavor['id'],'inventory_id'=>$item['id'],'quantity_per_unit'=>10000]);
    $db->insert('menu_items',['name'=>'Synthetic regular Unli','category'=>'Unli','price'=>44900,'is_unli'=>1,'stock_tracked'=>0,'status'=>'available']);
    $a->reports->open($f->actor('lead'),['opening_float'=>'0']);
    $a->catalog->table($f->actor('owner1'),['table_number'=>1]);
    return $f;
}
function penaltyGroup(Fixture $f,int $count=1,bool $serve=true,bool $named=true):int {
    $a=$f->app;$db=$a->db;$menu=$db->one("SELECT id FROM menu_items WHERE name='Synthetic regular Unli'");
    $created=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu['id'],'quantity'=>$count]],'submission_key'=>Crypto::token()]);
    $order=$db->record('customer_orders',(int)$created['id']);
    $a->pos->pay($f->actor('lead'),['id'=>$order['id'],'version'=>$order['record_version'],'target'=>'order','method'=>'cash','amount'=>Decimal::format((int)$order['total_amount']),'table_id'=>1,'submission_key'=>Crypto::token()]);
    $sid=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$order['id']])['id'];
    if($named)$f->registerDiners($sid,'Synthetic checkout diner');else $db->run('DELETE FROM dining_rosters WHERE session_id=?',[$sid]);
    $batch=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);
    $flavor=$db->one("SELECT id FROM flavors WHERE name='Synthetic original'");
    $a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>$batch['expected_pieces']]]]);
    foreach(['in_progress','ready']as $status){$batch=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$batch['id'],'version'=>$batch['record_version'],'status'=>$status]);}
    if($serve){
        if($named)penaltyHandoff($f,$sid,$f->dinerIds($sid));
        else{$batch=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$batch['id'],'version'=>$batch['record_version'],'status'=>'served','handoff_confirmed'=>true]);}
    }
    return $sid;
}
function penaltyHandoff(Fixture $f,int $sid,array $ids):void {
    $s=$f->app->db->record('dining_sessions',$sid);
    $f->app->sessions->handoffDiners($f->actor('lead'),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>$ids,'handoff_confirmed'=>true]);
}
function penaltyPayload(Fixture $f,int $sid,array $extra=[]):array {
    $s=$f->app->db->record('dining_sessions',$sid);
    return ['session_id'=>$sid,'version'=>$s['record_version'],'pieces'=>2,'violation_details'=>'Synthetic staff-observed leftover wing pieces','confirmed'=>true,'warning_only'=>false,'submission_key'=>Crypto::token(),...$extra];
}
function penaltyCandidates(Fixture $f,array $filters=[]):array {return $f->app->penalties->candidates($f->actor('lead'),$filters);}
function penaltyRelease(Fixture $f,int $sid):array {
    $s=$f->app->db->record('dining_sessions',$sid);
    return $f->app->sessions->release($f->actor('lead'),['id'=>$sid,'version'=>$s['record_version'],'group_departed'=>true]);
}

$f=penaltySetup();$a=$f->app;$db=$a->db;$sid=penaltyGroup($f,2);$other=penaltyGroup($f);$assessment=null;$request=null;
penaltyTest('Candidate query identifies served paid groups by table, order and diner without changing records',function()use($f,$a,$db,$sid,$other){
    $before=$db->rows('SELECT * FROM dining_sessions ORDER BY id');
    $r=penaltyCandidates($f);penaltySame(array_column($r['items'],'id'),[$sid,$other]);penaltySame($r['penalty_per_piece'],2500);
    penaltySame($r['items'][0]['effective_status'],'active');penaltySame($r['items'][0]['diner_count'],2);penaltySame(count($r['items'][0]['diner_names']),2);
    penaltySame($r['items'][0]['order_id'],(int)$db->record('dining_sessions',$sid)['order_id']);penaltySame($db->rows('SELECT * FROM dining_sessions ORDER BY id'),$before);
});
penaltyTest('Exact 7200-second deadline blocks a new refill but retains leftover eligibility before expiry worker runs',function()use($f,$a,$db,$sid){
    $f->clock->advance(7200);
    $r=penaltyCandidates($f,['session_id'=>$sid]);penaltySame(count($r['items']),1);penaltySame($r['items'][0]['effective_status'],'ended');penaltySame($r['items'][0]['time_limit_reached'],true);
    $flavor=$db->one("SELECT id FROM flavors WHERE name='Synthetic original'");
    penaltyReject(fn()=>$a->sessions->logRefill($f->actor('lead'),['session_id'=>$sid,'diner_ids'=>$f->dinerIds($sid),'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>3]],'submission_key'=>Crypto::token()]),'DINER_ENDED');
    penaltySame((int)$db->one('SELECT COUNT(*) AS n FROM leftover_penalties')['n'],0);
});
penaltyTest('Maintenance expiry ends named timers without releasing groups or removing them from checkout candidates',function()use($f,$a,$db,$sid,$other){
    $r=Eclissi\Tools\Maintenance::expire($a);penaltySame($r['dining_sessions'],2);
    foreach([$sid,$other]as $id){$s=$db->record('dining_sessions',$id);penaltySame($s['status'],'ended');penaltySame($s['released_at'],null);penaltySame($s['start_time']!==null,true);}
    penaltySame(array_column(penaltyCandidates($f)['items'],'id'),[$sid,$other]);penaltySame($db->record('dining_tables',1)['status'],'occupied');
    $oldPicker=array_values(array_filter($a->sessions->list($f->actor('lead'),['view'=>'active'])['items'],static fn($s)=>!$s['released_at']&&$s['start_time']));
    penaltySame(array_map('intval',array_column($oldPicker,'id')),[$sid,$other]);
});
penaltyTest('Staff can assess actual leftovers after two hours without adding service time, stock use or payment',function()use($f,$a,$db,$sid,&$assessment,&$request){
    $f->clock->advance(60);$before=$db->record('dining_sessions',$sid);$stock=$db->rows('SELECT * FROM inventory_transactions');$payments=$db->rows('SELECT * FROM payments');
    $request=penaltyPayload($f,$sid);$assessment=$a->penalties->assess($f->actor('lead'),$request);penaltySame($assessment['amount'],5000);
    $after=$db->record('dining_sessions',$sid);foreach(['start_time','deadline','end_time','status','released_at']as $key)penaltySame($after[$key],$before[$key]);
    penaltySame((int)$after['record_version'],(int)$before['record_version']+1);penaltySame($db->rows('SELECT * FROM inventory_transactions'),$stock);penaltySame($db->rows('SELECT * FROM payments'),$payments);
    $candidate=penaltyCandidates($f,['session_id'=>$sid])['items'][0];penaltySame($candidate['assessed_count'],1);penaltySame($candidate['outstanding_amount'],5000);
});
penaltyTest('Same-table groups keep separate assessments and pending penalty blocks only the assessed group release',function()use($f,$a,$db,$sid,$other){
    penaltySame(penaltyCandidates($f,['session_id'=>$other])['items'][0]['outstanding_amount'],0);
    penaltyReject(fn()=>penaltyRelease($f,$sid),'PENALTY_PENDING');
    $r=penaltyRelease($f,$other);penaltySame($r['table_available'],false);penaltySame($db->record('dining_tables',1)['status'],'occupied');
    penaltySame((int)$db->record('dining_tables',1)['current_session_id'],$sid);
});
penaltyTest('Penalty collection is separate, exact and repeat-safe; it does not change the original paid order',function()use($f,$a,$db,$sid,&$assessment){
    $s=$db->record('dining_sessions',$sid);$order=$db->record('customer_orders',(int)$s['order_id']);$p=$db->record('leftover_penalties',(int)$assessment['id']);
    $data=['target'=>'penalty','id'=>$p['id'],'version'=>$p['record_version'],'method'=>'cash','amount'=>'50.00','submission_key'=>Crypto::token()];
    $payment=$a->pos->pay($f->actor('lead'),$data);penaltySame($a->pos->pay($f->actor('lead'),$data)['payment_id'],$payment['payment_id']);
    penaltySame((int)$db->one("SELECT COUNT(*) AS n FROM financial_entries WHERE type='penalty'")['n'],1);penaltySame((int)$db->one("SELECT amount FROM financial_entries WHERE type='penalty'")['amount'],5000);
    penaltySame($db->record('customer_orders',(int)$s['order_id']),$order);
});
penaltyTest('Settled ended group can release and cannot receive a new late assessment',function()use($f,$a,$db,$sid){
    $r=penaltyRelease($f,$sid);penaltySame($r['table_available'],true);penaltySame($db->record('dining_tables',1)['status'],'available');
    penaltySame(penaltyCandidates($f,['session_id'=>$sid])['items'],[]);penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$sid)),'PENALTY');
});
penaltyTest('A lost successful response replays its original amount after release without a duplicate charge',function()use($f,$a,$db,&$assessment,&$request){
    $before=$db->rows('SELECT * FROM leftover_penalties');$r=$a->penalties->assess($f->actor('lead'),$request);
    penaltySame($r['id'],$assessment['id']);penaltySame($r['amount'],5000);penaltySame($r['replayed'],true);penaltySame($db->rows('SELECT * FROM leftover_penalties'),$before);
    penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),[...$request,'pieces'=>3]),'IDEMPOTENCY_CONFLICT');
});

$unstarted=penaltyGroup($f,2,false);$partial=penaltyGroup($f,2,false);$partialNames=$f->dinerIds($partial);penaltyHandoff($f,$partial,[$partialNames[0]]);
penaltyTest('Unstarted groups and cancelled initial service are excluded from assessment',function()use($f,$a,$db,$unstarted){
    penaltySame(penaltyCandidates($f,['session_id'=>$unstarted])['items'],[]);penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$unstarted)),'PENALTY');
    $b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$unstarted]);$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>'cancelled']);
    penaltySame($db->record('dining_sessions',$unstarted)['status'],'cancelled');penaltySame(penaltyCandidates($f,['session_id'=>$unstarted])['items'],[]);
    penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$unstarted)),'PENALTY');
});
penaltyTest('One expired named diner remains assessable while another paid diner awaits first service',function()use($f,$a,$db,$partial){
    $f->clock->advance(7200);Eclissi\Tools\Maintenance::expire($a);
    $r=penaltyCandidates($f,['session_id'=>$partial])['items'][0];penaltySame($r['effective_status'],'awaiting_diners');penaltySame($r['time_limit_reached'],false);
    penaltySame(count($r['diner_names']),1);penaltySame($r['diner_count'],2);penaltySame($db->record('dining_sessions',$partial)['released_at'],null);
    $saved=$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$partial,['warning_only'=>true]));penaltySame($saved['amount'],0);
});
penaltyTest('Held or no-longer-paid orders cannot be selected or charged by a stale client',function()use($f,$a,$db,$partial){
    $s=$db->record('dining_sessions',$partial);$oid=(int)$s['order_id'];$order=$db->record('customer_orders',$oid);
    foreach([['service_hold'=>1],['status'=>'cancelled']]as $bad){
        $db->update('customer_orders',$oid,$bad);penaltySame(penaltyCandidates($f,['session_id'=>$partial])['items'],[]);
        penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$partial)),'SERVICE_HELD');
        $restore=[];foreach($bad as $key=>$unused)$restore[$key]=$order[$key];$db->update('customer_orders',$oid,$restore);
    }
});
penaltyTest('A second stale assessment form cannot create a second charge after another operator records leftovers',function()use($f,$a,$db,$partial){
    $stale=penaltyPayload($f,$partial,['warning_only'=>true]);$first=$a->penalties->assess($f->actor('lead'),$stale);
    $count=(int)$db->one('SELECT COUNT(*) AS n FROM leftover_penalties')['n'];
    penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),[...$stale,'submission_key'=>Crypto::token()]),'STALE_RECORD');
    penaltySame((int)$db->one('SELECT COUNT(*) AS n FROM leftover_penalties')['n'],$count);
    penaltySame($a->penalties->assess($f->actor('lead'),$stale)['id'],$first['id']);
});
penaltyTest('Warning-only observation records no receivable or penalty payment',function()use($f,$a,$db,$partial){
    $data=penaltyPayload($f,$partial,['warning_only'=>true]);$r=$a->penalties->assess($f->actor('lead'),$data);
    $p=$db->record('leftover_penalties',(int)$r['id']);penaltySame($p['status'],'voided');penaltySame((int)$p['penalty_amount'],0);
    penaltyReject(fn()=>$a->pos->pay($f->actor('lead'),['target'=>'penalty','id'=>$p['id'],'version'=>1,'method'=>'cash','amount'=>'0.00','submission_key'=>Crypto::token()]),'PAYMENT_STATE');
});
penaltyTest('An expired legacy group retains assessment access without rewriting its original clock',function()use($f,$a,$db){
    $sid=penaltyGroup($f,1,true,false);$before=$db->record('dining_sessions',$sid);$f->clock->advance(7201);Eclissi\Tools\Maintenance::expire($a);
    penaltySame(penaltyCandidates($f,['session_id'=>$sid])['items'][0]['effective_status'],'ended');
    $data=penaltyPayload($f,$sid,['warning_only'=>true]);unset($data['version']);$a->penalties->assess($f->actor('lead'),$data);
    $after=$db->record('dining_sessions',$sid);penaltySame($after['start_time'],$before['start_time']);penaltySame($after['deadline'],$before['deadline']);penaltySame($after['released_at'],null);
});
penaltyTest('Candidate pagination is bounded and session filter cannot select a different shared-table group',function()use($f,$a,$partial){
    $all=penaltyCandidates($f);$one=penaltyCandidates($f,['page_size'=>1]);$two=penaltyCandidates($f,['page_size'=>1,'page'=>1]);
    penaltySame($one['total'],$all['total']);penaltySame(count($one['items']),1);penaltySame($one['has_more'],true);penaltySame($one['items'][0]['id']!==$two['items'][0]['id'],true);
    penaltySame(array_column(penaltyCandidates($f,['session_id'=>$partial])['items'],'id'),[$partial]);
    penaltySame(penaltyCandidates($f,['session_id'=>999999])['items'],[]);
    penaltyReject(fn()=>penaltyCandidates($f,['session_id'=>'1 OR 1=1']),'INPUT');penaltyReject(fn()=>penaltyCandidates($f,['page_size'=>101]),'INPUT');
});
penaltyTest('Candidate reads and assessment writes reject incomplete or revoked authentication',function()use($f,$a,$partial){
    $u=$f->actor('lead');$u['scope']='preauth';penaltyReject(fn()=>$a->penalties->candidates($u),'LOGIN_REQUIRED');penaltyReject(fn()=>$a->penalties->assess($u,penaltyPayload($f,$partial)),'LOGIN_REQUIRED');
    $u=$f->actor('lead');$u['access_version']=0;penaltyReject(fn()=>$a->penalties->candidates($u),'ACCESS_REVOKED');penaltyReject(fn()=>$a->penalties->assess($u,penaltyPayload($f,$partial)),'ACCESS_REVOKED');
});
penaltyTest('Explicit observed pieces and confirmation are required; timer expiry creates no automatic assessment',function()use($f,$a,$db,$partial){
    $n=(int)$db->one('SELECT COUNT(*) AS n FROM leftover_penalties')['n'];
    foreach([['pieces'=>0],['pieces'=>1001],['pieces'=>'2.5'],['violation_details'=>'']]as $bad)penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$partial,$bad)),'INPUT');
    penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$partial,['confirmed'=>false])),'PENALTY');
    Eclissi\Tools\Maintenance::expire($a);penaltySame((int)$db->one('SELECT COUNT(*) AS n FROM leftover_penalties')['n'],$n);
});
penaltyTest('Closed-day stale forms refuse new assessments while a previously successful request still replays',function()use($f,$a,$db,$partial,&$request,&$assessment){
    // Explicit corrupted/old-host fixture: normal closing is guarded separately.
    $day=$a->pos->openDay();$db->update('business_days',(int)$day['id'],['status'=>'closed','active_slot'=>null]);
    penaltyReject(fn()=>penaltyCandidates($f),'DAY_CLOSED');penaltyReject(fn()=>$a->penalties->assess($f->actor('lead'),penaltyPayload($f,$partial)),'DAY_CLOSED');
    $r=$a->penalties->assess($f->actor('lead'),$request);penaltySame($r['id'],$assessment['id']);penaltySame($r['amount'],5000);penaltySame($r['replayed'],true);
});
penaltyTest('Penalty flow leaves the retained audit chain valid',function()use($a){$a->audit->verify();});

$report=['suite'=>'v0.6.2 leftover checkout after timer expiry','passed'=>count($results)-$failed,'failed'=>$failed,'total'=>count($results),
    'environment'=>['php'=>PHP_VERSION,'database'=>'native PDO SQLite','data'=>'isolated synthetic paid groups, diners and observations','factor_provider'=>'test double'],
    'scope'=>'Actual PHP services, exact deadline and Maintenance expiry, separate payment, shared-table release, stale forms and replay. Does not test target-host MySQL concurrency or the physical tablet browser.',
    'results'=>$results];
file_put_contents(__DIR__.'/penalties-v062-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo $report['passed'].'/'.$report['total']." passed\n";exit($failed?1:0);
