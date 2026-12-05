<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal,Problem};
use Eclissi\Tools\Maintenance;
use EclissiTests\Fixture;
$cases=[];$failures=0;
function cTest(string $name,callable $fn):void{global $cases,$failures;try{$fn();$cases[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$failures++;$cases[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function cSame(mixed $a,mixed $b):void{if($a!==$b)throw new RuntimeException(json_encode([$a,$b]));}
function cReject(callable $fn,string $code):void{try{$fn();}catch(Problem $e){cSame($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
$f=new Fixture();$a=$f->app;$db=$a->db;
$a->reports->open($f->actor('lead'),['opening_float'=>'100.00']);
$menu=$db->insert('menu_items',['name'=>'Synthetic Unli checkout','category'=>'Unli','price'=>44900,'is_unli'=>1,'stock_tracked'=>0]);
$flavor=$a->catalog->flavor($f->actor('owner1'),['name'=>'Synthetic original','spice_level'=>0])['id'];
$a->catalog->table($f->actor('owner1'),['table_number'=>1]);
$order=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
$day=$a->pos->openDay();
function cPreview():array{global $a,$f,$day;return $a->reports->previewClose($f->actor('lead'),(int)$day['id']);}
function cClose():array{global $a,$f,$day,$db;$r=cPreview();$d=$db->record('business_days',(int)$day['id']);return $a->reports->close($f->actor('lead'),['day_id'=>$d['id'],'version'=>$d['record_version'],'confirm'=>true,'counted_cash'=>Decimal::format($r['expected_cash']),'variance_reason'=>'','snapshot_hash'=>$r['snapshot_hash']]);}
cTest('Closing preview identifies an unfinished order without mutating the ledger',function()use($db){$before=$db->rows('SELECT * FROM financial_entries');cSame(in_array('PENDING_ORDERS',array_column(cPreview()['operational_blockers'],'code'),true),true);cSame($db->rows('SELECT * FROM financial_entries'),$before);cReject(fn()=>cClose(),'OPERATIONS_PENDING');});
$p=$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$order['id'],'version'=>1,'method'=>'cash','amount'=>'449.00','table_id'=>1,'submission_key'=>Crypto::token()]);$a->pos->invoice($f->actor('lead'),$p['payment_id']);
$sid=(int)$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$order['id']])['id'];$f->registerDiners($sid);
cTest('Paid but unserved groups keep closing blocked by group and kitchen state',function(){ $codes=array_column(cPreview()['operational_blockers'],'code');cSame(in_array('DINING_GROUPS',$codes,true),true);cSame(in_array('INITIAL_KITCHEN',$codes,true),true);cReject(fn()=>cClose(),'OPERATIONS_PENDING');});
$b=$db->one('SELECT * FROM initial_batches WHERE session_id=?',[$sid]);$a->sessions->setInitialFlavors($f->actor('lead'),['batch_id'=>$b['id'],'version'=>$b['record_version'],'flavors'=>[['flavor_id'=>$flavor,'pieces'=>$b['expected_pieces']]]]);
foreach(['in_progress','ready']as $status){$b=$db->record('initial_batches',(int)$b['id']);$a->sessions->updateInitial($f->actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status]);}
$s=$db->record('dining_sessions',$sid);$a->sessions->handoffDiners($f->actor('lead'),['session_id'=>$sid,'version'=>$s['record_version'],'diner_ids'=>$f->dinerIds($sid),'handoff_confirmed'=>true]);
$f->clock->advance(7201);Maintenance::expire($a);
cTest('Two-hour expiry does not permit closing before leftover review and group release',function()use($db,$sid){cSame($db->record('dining_sessions',$sid)['status'],'ended');cSame(array_column(cPreview()['operational_blockers'],'code'),['DINING_GROUPS']);cReject(fn()=>cClose(),'OPERATIONS_PENDING');});
$s=$db->record('dining_sessions',$sid);$penalty=$a->penalties->assess($f->actor('lead'),['session_id'=>$sid,'version'=>$s['record_version'],'pieces'=>2,'violation_details'=>'Synthetic leftover observation after timer expiry','confirmed'=>true,'submission_key'=>Crypto::token()]);
cTest('Unpaid leftover collection is visible in closing preview and preserves the open day',function()use($db,$day){cSame(in_array('UNPAID_PENALTIES',array_column(cPreview()['operational_blockers'],'code'),true),true);cReject(fn()=>cClose(),'OPERATIONS_PENDING');cSame($db->record('business_days',(int)$day['id'])['status'],'open');});
$p=$a->pos->pay($f->actor('lead'),['target'=>'penalty','id'=>$penalty['id'],'version'=>1,'method'=>'cash','amount'=>'50.00','submission_key'=>Crypto::token()]);$a->pos->invoice($f->actor('lead'),$p['payment_id']);$s=$db->record('dining_sessions',$sid);$a->sessions->release($f->actor('lead'),['id'=>$sid,'version'=>$s['record_version'],'group_departed'=>true]);
cTest('Settled and released group permits one balanced close with exact separate collections',function()use($db,$day){$r=cPreview();cSame($r['operational_blockers'],[]);cSame($r['food_sales'],44900);cSame($r['penalty_collections'],5000);cSame($r['expected_cash'],59900);cClose();cSame($db->record('business_days',(int)$day['id'])['status'],'closed');cReject(fn()=>cClose(),'DAY_CLOSED');});
cTest('Stored closing snapshot and its hash remain stable after close',function()use($a,$db,$day){$first=cPreview();cSame(cPreview(),$first);$row=$db->record('business_days',(int)$day['id']);cSame(hash('sha256',$row['snapshot_json']),$row['snapshot_digest']);$a->audit->verify();});
cTest('Suggested zero-stock items with a zero reorder threshold create no false low-stock alerts',function()use($f,$a){$a->inventory->create($f->actor('lead'),['name'=>'Synthetic unopened ingredient definition','unit'=>'gram','reorder_level'=>'0']);cSame($a->reports->dashboard($f->actor('lead'))['low_stock'],0);});
$out=['suite'=>'v0.6.2 closing and operational completion','passed'=>count($cases)-$failures,'failed'=>$failures,'total'=>count($cases),'scope'=>'Native PHP services with PDO SQLite, synthetic actors and clock. Not a MySQL concurrency or device test.','checks'=>$cases];
file_put_contents(__DIR__.'/closing-v062-results.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode($out,JSON_PRETTY_PRINT)."\n";exit($failures?1:0);
