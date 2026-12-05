<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Crypto,Decimal,Problem};
use EclissiTests\Fixture;

$results=[];
function ivTest(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()} at ".basename($e->getFile()).':'.$e->getLine()."\n";}}
function ivSame(mixed $a,mixed $b):void {if($a!==$b)throw new RuntimeException('Expected '.json_encode($b).' got '.json_encode($a));}
function ivTrue(bool $v,string $why='Assertion failed'):void {if(!$v)throw new RuntimeException($why);}
function ivReject(callable $fn,string $type):void {try{$fn();}catch(Problem $e){ivSame($e->type,$type);return;}throw new RuntimeException('Expected '.$type);}
function ivItem(Fixture $f,array $data=[]):int{return $f->app->inventory->create($f->actor('lead'),['name'=>'Test supplies','unit'=>'gram','expiry_mode'=>'required',...$data])['id'];}
function ivDate(Fixture $f,int $days):string {return gmdate('Y-m-d',$f->clock->timestamp()+$days*86400);}
function ivReceipt(Fixture $f,int $id,string $quantity='10',array $data=[]):array {return $f->app->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>$quantity,'submission_key'=>Crypto::token(),'lot_code'=>'Supplier batch','expires_on'=>ivDate($f,10),...$data]);}
function ivUse(Fixture $f,int $id,string $quantity='1',array $data=[]):array {return ['inventory_id'=>$id,'version'=>$f->app->db->record('inventory_items',$id)['record_version'],'quantity'=>$quantity,'kind'=>'usage','reason'=>'Actual kitchen preparation','submission_key'=>Crypto::token(),...$data];}
function ivRole(Fixture $f,string $name,int $role):array {$row=$f->app->db->record('staff',$f->users['lead']);unset($row['id']);$row['username']=$name;$row['full_name']=$name.' Test';$row['email']=$name.'@example.test';$row['email_key']=$row['email'];$row['role_id']=$role;$id=$f->app->db->insert('staff',$row);$f->users[$name]=$id;return $f->actor($name);}
function ivStock(Fixture $f,int $id):int {return (int)$f->app->db->record('inventory_items',$id)['current_stock'];}
function ivLedger(Fixture $f,int $id):void {$db=$f->app->db;ivSame((int)$db->one('SELECT COALESCE(SUM(quantity_delta),0) AS n FROM inventory_transactions WHERE inventory_id=?',[$id])['n'],ivStock($f,$id));ivSame((int)$db->one('SELECT COALESCE(SUM(quantity_remaining),0) AS n FROM inventory_lots WHERE inventory_id=?',[$id])['n'],ivStock($f,$id));foreach($db->rows('SELECT id,quantity_remaining FROM inventory_lots WHERE inventory_id=?',[$id])as $lot)ivSame((int)$db->one('SELECT COALESCE(SUM(quantity_delta),0) AS n FROM inventory_lot_movements WHERE lot_id=?',[$lot['id']])['n'],(int)$lot['quantity_remaining']);}
function ivSupplier(Fixture $f):int {return $f->app->inventory->supplier($f->actor('lead'),['name'=>'Test supplier','contact'=>'09000000000'])['id'];}
function ivOrder(Fixture $f,int $item,int $supplier,string $who='lead',string $quantity='10'):array {return $f->app->purchasing->save($f->actor($who),['supplier_id'=>$supplier,'lines'=>[['inventory_id'=>$item,'quantity'=>$quantity,'unit_cost'=>'3.50']],'submission_key'=>Crypto::token()]);}
function ivStep(Fixture $f,int $id,string $action,string $who='owner1',string $note=''):array {$o=$f->app->db->record('inventory_purchase_orders',$id);return $f->app->purchasing->transition($f->actor($who),['id'=>$id,'version'=>$o['record_version'],'action'=>$action,'notes'=>$note]);}
function ivOrdered(Fixture $f,int $id):void {ivStep($f,$id,'submit','lead');ivStep($f,$id,'approve');ivStep($f,$id,'order','lead');}

ivTest('Receiving records actual expiry, preserves replay and rejects expired/future receipts',function(){
    $f=new Fixture();$id=ivItem($f);$payload=['inventory_id'=>$id,'quantity'=>'25.5','unit_cost'=>'1.25','submission_key'=>Crypto::token(),'lot_code'=>'B-101','expires_on'=>ivDate($f,8)];
    $first=$f->app->inventory->receive($f->actor('lead'),$payload);$again=$f->app->inventory->receive($f->actor('lead'),$payload);ivSame((int)$first['id'],(int)$again['id']);ivSame($again['replayed'],true);ivSame(ivStock($f,$id),255000);
    ivReject(fn()=>$f->app->inventory->receive($f->actor('lead'),[...$payload,'quantity'=>'26']),'IDEMPOTENCY_CONFLICT');
    ivReject(fn()=>ivReceipt($f,$id,'1',['expires_on'=>ivDate($f,-1)]),'EXPIRED_RECEIPT');ivReject(fn()=>ivReceipt($f,$id,'1',['purchase_date'=>ivDate($f,1)]),'DATE');ivReject(fn()=>ivReceipt($f,$id,'1',['expires_on'=>null]),'EXPIRY_REQUIRED');
    $lot=$f->app->db->one('SELECT * FROM inventory_lots WHERE inventory_id=?',[$id]);ivSame($lot['expires_on'],ivDate($f,8));ivSame($lot['origin'],'receipt');ivLedger($f,$id);
});

ivTest('Preparation consumes earliest expiry across batches while expired stock remains for waste',function(){
    $f=new Fixture();$id=ivItem($f);ivReceipt($f,$id,'5',['lot_code'=>'Later','expires_on'=>ivDate($f,20)]);ivReceipt($f,$id,'4',['lot_code'=>'Earlier','expires_on'=>ivDate($f,2)]);ivReceipt($f,$id,'3',['lot_code'=>'Expires soon','expires_on'=>ivDate($f,1)]);
    $f->clock->advance(2*86400);$a=$f->app;$a->inventory->useStock($f->actor('lead'),ivUse($f,$id,'6'));
    $lots=array_column($a->db->rows('SELECT * FROM inventory_lots ORDER BY id'),null,'lot_code');ivSame((int)$lots['Earlier']['quantity_remaining'],0);ivSame((int)$lots['Later']['quantity_remaining'],30000);ivSame((int)$lots['Expires soon']['quantity_remaining'],30000);
    ivReject(fn()=>$a->inventory->useStock($f->actor('lead'),ivUse($f,$id,'4')),'INSUFFICIENT_USABLE_STOCK');
    $a->inventory->useStock($f->actor('lead'),ivUse($f,$id,'3',['kind'=>'waste','lot_id'=>$lots['Expires soon']['id'],'reason'=>'Expired batch discarded']));ivSame(ivStock($f,$id),30000);ivLedger($f,$id);
});

ivTest('Unverified old stock cannot be used; classification and splitting preserve total quantity',function(){
    $f=new Fixture();$id=ivItem($f);$a=$f->app;$a->db->update('inventory_items',$id,['current_stock'=>100000]);$a->db->insert('inventory_transactions',['inventory_id'=>$id,'type'=>'opening','quantity'=>100000,'quantity_delta'=>100000,'balance_after'=>100000,'source_key'=>'preserved:1','recorded_by'=>$f->users['lead'],'created_at'=>$f->clock->now()]);
    $row=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id')[$id];ivSame($row['unallocated_stock'],100000);ivSame($row['usable_stock'],0);ivSame($a->db->one('SELECT id FROM inventory_lots'),null);
    ivReject(fn()=>$a->inventory->useStock($f->actor('lead'),ivUse($f,$id,'1')),'INSUFFICIENT_USABLE_STOCK');ivSame($a->db->one('SELECT id FROM inventory_lots'),null);
    $a->inventory->saveLot($f->actor('lead'),['inventory_id'=>$id,'inventory_version'=>1,'lot_code'=>'Observed A','quantity'=>'4','expires_on'=>ivDate($f,10),'reason'=>'Read label during physical stock review']);
    ivSame(ivStock($f,$id),100000);$row=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id')[$id];ivSame($row['usable_stock'],40000);ivSame($row['unknown_expiry_stock'],60000);ivLedger($f,$id);
});

ivTest('No-expiry packaging is explicit and unknown batches are blocked even before item review',function(){
    $f=new Fixture();$id=ivItem($f,['name'=>'Paper bags','unit'=>'piece','expiry_mode'=>'none']);ivReceipt($f,$id,'10',['expires_on'=>null,'no_expiry'=>true]);$f->app->inventory->useStock($f->actor('lead'),ivUse($f,$id,'2'));ivStock($f,$id);ivLedger($f,$id);
    $unknown=ivItem($f,['name'=>'Unreviewed stock','expiry_mode'=>'unreviewed']);ivReceipt($f,$unknown,'2',['expires_on'=>null]);ivReject(fn()=>$f->app->inventory->useStock($f->actor('lead'),ivUse($f,$unknown)),'INSUFFICIENT_USABLE_STOCK');
    ivReject(fn()=>ivReceipt($f,$id,'0.5',['expires_on'=>null,'no_expiry'=>true]),'WHOLE_STOCK_UNIT');ivReject(fn()=>ivReceipt($f,$id,'1',['no_expiry'=>true]),'EXPIRY');
});

ivTest('A stock count records an observation; independent approval applies it once with lot accounting',function(){
    $f=new Fixture();$id=ivItem($f);ivReceipt($f,$id);$a=$f->app;$version=$a->db->record('inventory_items',$id)['record_version'];
    $count=$a->inventory->count($f->actor('lead'),['inventory_id'=>$id,'version'=>$version,'counted_quantity'=>'7','notes'=>'Measured actual remaining stock','submission_key'=>Crypto::token()]);ivSame(ivStock($f,$id),100000);
    $payload=['id'=>$count['id'],'version'=>$version,'reason'=>'Reviewed the physical count'];ivReject(fn()=>$a->inventory->applyCount($f->actor('lead'),$payload),'INDEPENDENT_REVIEW');
    $first=$a->inventory->applyCount($f->actor('owner1'),$payload);$replay=$a->inventory->applyCount($f->actor('owner1'),$payload);ivSame($first['id'],$replay['id']);ivSame($replay['replayed'],true);ivSame(ivStock($f,$id),70000);ivLedger($f,$id);
});

ivTest('Count corrections reject changed stock and positive corrections require real expiry details',function(){
    $f=new Fixture();$id=ivItem($f);ivReceipt($f,$id);$a=$f->app;$version=$a->db->record('inventory_items',$id)['record_version'];
    $count=$a->inventory->count($f->actor('lead'),['inventory_id'=>$id,'version'=>$version,'counted_quantity'=>'12','submission_key'=>Crypto::token()]);
    ivReject(fn()=>$a->inventory->applyCount($f->actor('owner1'),['id'=>$count['id'],'version'=>$version,'reason'=>'Found two units']),'EXPIRY_REQUIRED');
    $a->inventory->useStock($f->actor('lead'),ivUse($f,$id));$current=$a->db->record('inventory_items',$id)['record_version'];
    ivReject(fn()=>$a->inventory->applyCount($f->actor('owner1'),['id'=>$count['id'],'version'=>$current,'reason'=>'Outdated observation','expires_on'=>ivDate($f,20)]),'COUNT_STALE');
    $fresh=$a->inventory->count($f->actor('lead'),['inventory_id'=>$id,'version'=>$current,'counted_quantity'=>'11','submission_key'=>Crypto::token()]);
    $a->inventory->applyCount($f->actor('owner1'),['id'=>$fresh['id'],'version'=>$current,'reason'=>'Confirmed extra unopened batch','lot_code'=>'Found B','expires_on'=>ivDate($f,12)]);ivSame(ivStock($f,$id),110000);ivLedger($f,$id);
});

ivTest('Inventory staff can work, viewers can only read, and cashier/kitchen cannot reach inventory',function(){
    $f=new Fixture();$staff=ivRole($f,'inventorytester',5);$viewer=ivRole($f,'inventoryviewer',6);$a=$f->app;
    $id=$a->inventory->create($staff,['name'=>'Napkins','unit'=>'piece','expiry_mode'=>'none'])['id'];$a->inventory->receive($staff,['inventory_id'=>$id,'quantity'=>'10','no_expiry'=>true,'submission_key'=>Crypto::token()]);ivSame(count($a->inventory->list($viewer)['items']),1);ivSame($a->purchasing->list($viewer)['orders'],[]);
    ivReject(fn()=>$a->inventory->create($viewer,['name'=>'Denied','unit'=>'gram']),'FORBIDDEN');ivReject(fn()=>$a->inventory->receive($viewer,['inventory_id'=>$id,'quantity'=>'1','submission_key'=>Crypto::token()]),'FORBIDDEN');
    foreach(['cashier','kitchen']as $who){ivReject(fn()=>$a->inventory->list($f->actor($who)),'FORBIDDEN');ivReject(fn()=>$a->purchasing->list($f->actor($who)),'FORBIDDEN');}
});

ivTest('Purchase approval is separate from receipt and Lead Operators cannot approve their own request',function(){
    $f=new Fixture();$id=ivItem($f);$supplier=ivSupplier($f);$po=ivOrder($f,$id,$supplier);ivSame(ivStock($f,$id),0);ivStep($f,$po['id'],'submit','lead');ivReject(fn()=>ivStep($f,$po['id'],'approve','lead'),'INDEPENDENT_REVIEW');ivStep($f,$po['id'],'approve');
    $o=$f->app->purchasing->list($f->actor('lead'),['id'=>$po['id']])['orders'][0];ivSame($o['status'],'approved');ivSame($o['estimated_total'],3500);ivSame(ivStock($f,$id),0);
    $item=array_column($f->app->inventory->list($f->actor('lead'))['items'],null,'id')[$id];ivSame($item['incoming_stock'],100000);ivStep($f,$po['id'],'order','lead');
});

ivTest('Partial deliveries update stock once, reject overreceipts, and preserve cancelled remainder history',function(){
    $f=new Fixture();$id=ivItem($f);$supplier=ivSupplier($f);$po=ivOrder($f,$id,$supplier);ivOrdered($f,$po['id']);$a=$f->app;
    $o=$a->purchasing->list($f->actor('lead'),['id'=>$po['id']])['orders'][0];$line=$o['lines'][0];$payload=['id'=>$o['id'],'version'=>$o['record_version'],'submission_key'=>Crypto::token(),'supplier_reference'=>'Actual delivery A','lines'=>[['order_line_id'=>$line['id'],'quantity'=>'4','lot_code'=>'A','expires_on'=>ivDate($f,10)]]];
    $first=$a->purchasing->receive($f->actor('lead'),$payload);ivSame($first['status'],'partially_received');$retry=$a->purchasing->receive($f->actor('lead'),$payload);ivSame($retry['receipt_id'],$first['receipt_id']);ivSame($retry['replayed'],true);ivSame(ivStock($f,$id),40000);
    $bad=$payload;$bad['submission_key']=Crypto::token();$bad['version']=$first['version'];$bad['lines'][0]['quantity']='7';ivReject(fn()=>$a->purchasing->receive($f->actor('lead'),$bad),'OVER_RECEIPT');ivSame(ivStock($f,$id),40000);
    ivStep($f,$po['id'],'cancel','owner1','Supplier cannot fulfill remaining stock');ivSame(ivStock($f,$id),40000);ivLedger($f,$id);ivSame((int)$a->db->one('SELECT COUNT(*) AS n FROM inventory_po_receipts')['n'],1);
    $item=array_column($a->inventory->list($f->actor('lead'))['items'],null,'id')[$id];ivSame($item['incoming_stock'],0);
});

ivTest('Multi-item receipt is atomic when one batch is invalid and closes after all quantities arrive',function(){
    $f=new Fixture();$a=$f->app;$aId=ivItem($f,['name'=>'Chicken']);$bId=ivItem($f,['name'=>'Milk']);$supplier=ivSupplier($f);
    $po=$a->purchasing->save($f->actor('lead'),['supplier_id'=>$supplier,'submission_key'=>Crypto::token(),'lines'=>[['inventory_id'=>$aId,'quantity'=>'2','unit_cost'=>'1'],['inventory_id'=>$bId,'quantity'=>'3','unit_cost'=>'2']]]);ivOrdered($f,$po['id']);$o=$a->purchasing->list($f->actor('lead'),['id'=>$po['id']])['orders'][0];
    $payload=['id'=>$po['id'],'version'=>$o['record_version'],'submission_key'=>Crypto::token(),'lines'=>array_map(fn($l)=>['order_line_id'=>$l['id'],'quantity'=>Decimal::format((int)$l['quantity_ordered'],4),'expires_on'=>ivDate($f,10)],$o['lines'])];$payload['lines'][1]['expires_on']=ivDate($f,-1);
    ivReject(fn()=>$a->purchasing->receive($f->actor('lead'),$payload),'EXPIRED_RECEIPT');ivSame(ivStock($f,$aId),0);ivSame(ivStock($f,$bId),0);ivSame((int)$a->db->one('SELECT COUNT(*) AS n FROM purchases')['n'],0);
    $payload['lines'][1]['expires_on']=ivDate($f,10);$r=$a->purchasing->receive($f->actor('lead'),$payload);ivSame($r['status'],'received');ivLedger($f,$aId);ivLedger($f,$bId);
});

ivTest('Reorder recommendations subtract usable stock and approved incoming without inventing orders',function(){
    $f=new Fixture();$id=ivItem($f,['reorder_level'=>'10','target_stock'=>'30']);ivReceipt($f,$id,'5',['expires_on'=>ivDate($f,0)]);ivReceipt($f,$id,'3');$f->clock->advance(86400);$po=ivOrder($f,$id,ivSupplier($f),'lead','7');ivOrdered($f,$po['id']);
    $r=array_column($f->app->inventory->list($f->actor('lead'))['items'],null,'id')[$id];ivSame($r['current_stock'],80000);ivSame($r['expired_stock'],50000);ivSame($r['usable_stock'],30000);ivSame($r['incoming_stock'],70000);ivSame($r['suggested_order'],200000);ivSame((int)$f->app->db->one('SELECT COUNT(*) AS n FROM inventory_purchase_orders')['n'],1);
});

ivTest('Supplier edits retain historical names and archive blocks open purchase orders',function(){
    $f=new Fixture();$id=ivItem($f);$supplier=ivSupplier($f);ivReceipt($f,$id,'1',['supplier_id'=>$supplier]);$po=ivOrder($f,$id,$supplier);$a=$f->app;
    ivReject(fn()=>$a->inventory->supplier($f->actor('lead'),['id'=>$supplier,'version'=>1,'name'=>'Test supplier','status'=>'inactive']),'SUPPLIER_IN_USE');
    $a->inventory->supplier($f->actor('lead'),['id'=>$supplier,'version'=>1,'name'=>'Renamed supplier','status'=>'active']);$history=$a->inventory->list($f->actor('lead'))['receipts'];ivSame($history[0]['supplier_name'],'Test supplier');
    ivStep($f,$po['id'],'cancel','lead','Request no longer needed');$a->inventory->supplier($f->actor('lead'),['id'=>$supplier,'version'=>2,'name'=>'Renamed supplier','status'=>'inactive']);ivSame($a->db->record('suppliers',$supplier)['status'],'inactive');
    ivReject(fn()=>ivReceipt($f,$id,'1',['supplier_id'=>$supplier]),'SUPPLIER');
});

ivTest('Inventory audit history includes the employee who received, used, counted and reviewed stock',function(){
    $f=new Fixture();$id=ivItem($f,['expiry_mode'=>'none']);ivReceipt($f,$id,'5',['expires_on'=>null,'no_expiry'=>true]);$f->app->inventory->useStock($f->actor('lead'),ivUse($f,$id));$r=$f->app->inventory->list($f->actor('owner1'));
    ivSame($r['movements'][0]['recorded_by_name'],'Lead Test');ivSame($r['usage_entries'][0]['recorded_by_name'],'Lead Test');ivSame($r['receipts'][0]['recorded_by_name'],'Lead Test');ivTrue($f->app->audit->verify()['events']>0);
});

file_put_contents(__DIR__.'/inventory-v064-results.json',json_encode(['suite'=>'Inventory and purchasing v0.6.4','results'=>$results,'passed'=>count(array_filter($results,static fn($r)=>$r['pass'])),'total'=>count($results)],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
exit(count(array_filter($results,static fn($r)=>!$r['pass']))?1:0);
