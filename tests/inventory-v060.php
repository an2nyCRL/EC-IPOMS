<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Crypto,Database,Migrator,Problem};
use Eclissi\Modules\StockReceiptImages;
use EclissiTests\{Fixture,SqlitePdoDriver,TestFactors};

$checks=[];
function ivTest(string $name,callable $fn):void {
    global $checks;
    try{$fn();$checks[]=['name'=>$name,'pass'=>true];}
    catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'at'=>basename($e->getFile()).':'.$e->getLine()];}
}
function ivSame(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException('Expected '.json_encode($expected).' got '.json_encode($actual));}
function ivTrue(bool $value):void {if(!$value)throw new RuntimeException('Assertion failed.');}
function ivReject(callable $fn,string $type):void {try{$fn();}catch(Problem $e){ivSame($e->type,$type);return;}throw new RuntimeException('Expected '.$type);}
function ivFixture(string $path=':memory:'):Fixture {
    $f=new Fixture($path);
    // The additive schema is also usable before its release registry is integrated.
    foreach(Migrator::tableSql(require dirname(__DIR__).'/database/008_simple_operations.php','sqlite')as $sql)$f->app->db->run($sql);
    return $f;
}
function ivItem(Fixture $f,string $name='Receipt test stock',string $unit='piece'):int {
    return $f->app->inventory->create($f->actor('lead'),['name'=>$name,'unit'=>$unit,'reorder_level'=>'0'])['id'];
}
function ivInput(int $id,array $extra=[]):array {
    return ['inventory_id'=>$id,'quantity'=>'2','submission_key'=>Crypto::token(),...$extra];
}
function ivRows(Fixture $f):array {
    $all=[];
    foreach(['purchases','purchase_receiving_details','purchase_receipt_images','supplier_name_keys','suppliers','inventory_items','inventory_transactions','audit_events']as $table)$all[$table]=$f->app->db->rows('SELECT * FROM '.$table);
    return $all;
}
function ivPng(string $name='supplier-receipt.png'):array {
    return ['name'=>$name,'data_url'=>'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAQAAAAGCAIAAABrW6giAAAAFElEQVR4nGOU8NRggAEmBiRADgcAKr4AlW1ujngAAAAASUVORK5CYII='];
}
function ivJpeg():array {
    return ['name'=>'supplier-receipt.jpg','data_url'=>'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAGAAQDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDzaiiisDyz/9k='];
}
function ivWebp():array {return ['name'=>'supplier-receipt.webp','data_url'=>'data:image/webp;base64,UklGRjIAAABXRUJQVlA4ICYAAABwAQCdASoEAAYAAUAmJYgCdAFAAAD++F99JdLkN/jf6tfJkOAAAA=='];}

ivTest('An operator creates an uncategorized item at zero stock without changing older categories',function(){
    $f=ivFixture();$a=$f->app;$db=$a->db;$old=$a->inventory->category($f->actor('lead'),['name'=>'Legacy ingredients'])['id'];$before=$db->record('inventory_categories',$old);
    $id=ivItem($f);$item=$db->record('inventory_items',$id);
    ivSame((int)$item['current_stock'],0);ivSame($db->record('inventory_categories',(int)$item['category_id'])['name'],'General');ivSame($db->record('inventory_categories',$old),$before);
    ivReject(fn()=>$a->inventory->create($f->actor('lead'),['name'=>'Spoofed balance','unit'=>'piece','current_stock'=>'30']),'INPUT');
});
ivTest('Hidden legacy category is retained during ordinary item edits',function(){
    $f=ivFixture();$a=$f->app;$db=$a->db;$cat=$a->inventory->category($f->actor('lead'),['name'=>'Earlier category'])['id'];$id=$a->inventory->create($f->actor('lead'),['name'=>'Earlier item','category_id'=>$cat,'unit'=>'bottle'])['id'];
    $a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>1,'name'=>'Renamed item','reorder_level'=>'3']);
    ivSame((int)$db->record('inventory_items',$id)['category_id'],$cat);ivSame((int)$db->record('inventory_items',$id)['reorder_level'],30000);
});
ivTest('Archived internal category is preserved when a new default is needed',function(){
    $f=ivFixture();$a=$f->app;$db=$a->db;$id=ivItem($f);$item=$db->record('inventory_items',$id);
    $a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'inactive']);$cat=$db->record('inventory_categories',(int)$item['category_id']);
    $a->inventory->category($f->actor('lead'),['id'=>$cat['id'],'version'=>$cat['record_version'],'name'=>$cat['name'],'status'=>'inactive']);$before=$db->record('inventory_categories',(int)$cat['id']);
    $next=ivItem($f,'New item');ivSame($db->record('inventory_categories',(int)$cat['id']),$before);ivTrue((int)$db->record('inventory_items',$next)['category_id']!==(int)$cat['id']);
});
ivTest('Typing an existing supplier reuses normalized name without overwriting contact details',function(){
    $f=ivFixture();$a=$f->app;$v=$a->inventory->supplier($f->actor('lead'),['name'=>'Baguio  Market','contact'=>'Original contact']);
    $second=$a->inventory->supplier($f->actor('lead'),['name'=>'  BAGUIO market ','contact'=>'Ignored replacement']);ivSame($v['id'],$second['id']);ivSame($second['reused'],true);ivSame($a->db->record('suppliers',$v['id'])['contact'],'Original contact');
});
ivTest('Receiving with a selected supplier requires no supplier receipt number',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$vendor=$a->inventory->supplier($f->actor('lead'),['name'=>'Selected supplier'])['id'];
    $r=$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_id'=>$vendor,'unit_cost'=>'12.50']));$p=$a->db->record('purchases',$r['id']);
    ivTrue(str_starts_with($r['internal_reference'],'RCV-'));ivSame($p['reference'],$r['internal_reference']);ivSame((int)$p['supplier_id'],$vendor);ivSame((int)$p['unit_cost'],1250);ivSame((int)$a->db->record('inventory_items',$id)['current_stock'],20000);
});
ivTest('Typing a new supplier and uploading a photo commits stock and documentation together',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_name'=>'New local supplier','receipt_image'=>ivPng()]));
    ivSame($a->db->record('suppliers',$r['supplier_id'])['name'],'New local supplier');ivSame($r['has_image'],true);
    $photo=$a->inventory->receiptImage($f->actor('owner1'),$r['id']);$expected=StockReceiptImages::validate(ivPng());ivSame($photo['sha256'],$expected['sha256']);ivSame($photo['bytes'],base64_decode($expected['content_base64']));
    ivSame($a->db->one('SELECT supplier_name_snapshot FROM purchase_receiving_details WHERE purchase_id=?',[$r['id']])['supplier_name_snapshot'],'New local supplier');$a->audit->verify();
});
ivTest('Exact repeat creates no extra supplier, receiving row, image, stock movement or audit entry',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$data=ivInput($id,['supplier_name'=>'Replay vendor','receipt_image'=>ivPng()]);$first=$a->inventory->receive($f->actor('lead'),$data);$before=ivRows($f);$second=$a->inventory->receive($f->actor('lead'),$data);
    ivSame($second['id'],$first['id']);ivSame($second['replayed'],true);ivSame(ivRows($f),$before);
});
ivTest('Changed data under the same submission key rejects without side effects',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$other=ivItem($f,'Other item');$data=ivInput($id,['supplier_name'=>'One vendor','receipt_image'=>ivPng()]);$a->inventory->receive($f->actor('lead'),$data);$before=ivRows($f);
    foreach([['quantity'=>'3'],['inventory_id'=>$other],['supplier_name'=>'Another vendor'],['unit_cost'=>'0'],['supplier_reference'=>'A new number'],['receipt_image'=>ivJpeg()]]as $change){ivReject(fn()=>$a->inventory->receive($f->actor('lead'),[...$data,...$change]),'IDEMPOTENCY_CONFLICT');ivSame(ivRows($f),$before);}
});
ivTest('Invalid receipt operation rolls back the newly typed supplier and reserved request',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$a->inventory->update($f->actor('lead'),['id'=>$id,'version'=>1,'status'=>'inactive']);$before=ivRows($f);
    ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_name'=>'Must not remain','receipt_image'=>ivPng()])),'INVENTORY');ivSame(ivRows($f),$before);
});
ivTest('A copied receipt photo cannot post the same stock line twice with a new key',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$extra=['supplier_name'=>'Photo vendor','receipt_image'=>ivPng()];$a->inventory->receive($f->actor('lead'),ivInput($id,$extra));$before=ivRows($f);
    ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,$extra)),'DUPLICATE_RECEIPT_IMAGE');ivSame(ivRows($f),$before);
});
ivTest('One supplier receipt photo can document separate inventory items',function(){
    $f=ivFixture();$a=$f->app;$one=ivItem($f);$two=ivItem($f,'Second line');$extra=['supplier_name'=>'Two-line supplier','receipt_image'=>ivPng(),'supplier_reference'=>'INV-18'];
    $a->inventory->receive($f->actor('lead'),ivInput($one,$extra));$a->inventory->receive($f->actor('lead'),ivInput($two,$extra));ivSame((int)$a->db->one('SELECT COUNT(*) AS n FROM purchases')['n'],2);ivSame((int)$a->db->one('SELECT COUNT(*) AS n FROM suppliers')['n'],1);
});
ivTest('Optional supplier number preserves duplicate-receipt protection',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$data=['supplier_name'=>'Numbered supplier','supplier_reference'=>'PAPER-42'];$a->inventory->receive($f->actor('lead'),ivInput($id,$data));$before=ivRows($f);
    ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,$data)),'DUPLICATE_RECEIPT');ivSame(ivRows($f),$before);
});
ivTest('Quantity, unknown cost and supplier selection retain validation',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$v=$a->inventory->supplier($f->actor('lead'),['name'=>'Supplier'])['id'];$before=ivRows($f);
    ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_id'=>$v,'supplier_name'=>'Other'])),'SUPPLIER');
    ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,['quantity'=>'0.5'])),'WHOLE_STOCK_UNIT');ivSame(ivRows($f),$before);
    $r=$a->inventory->receive($f->actor('lead'),ivInput($id));ivSame($a->db->record('purchases',$r['id'])['unit_cost'],null);ivSame($a->db->record('purchases',$r['id'])['supplier_id'],null);
});
ivTest('Original pre-upgrade receiving records replay without backfilling or rewriting them',function(){
    $f=ivFixture();$a=$f->app;$db=$a->db;$id=ivItem($f);$key=Crypto::token();$legacy=$db->insert('purchases',['inventory_id'=>$id,'supplier_id'=>null,'quantity'=>20000,'unit_cost'=>null,'purchase_date'=>$f->clock->date(),'reference'=>'Earlier reference','submission_key'=>$key,'recorded_by'=>$f->users['lead'],'created_at'=>$f->clock->now()]);$before=ivRows($f);
    $r=$a->inventory->receive($f->actor('lead'),['inventory_id'=>$id,'quantity'=>'2','reference'=>'Earlier reference','submission_key'=>$key]);ivSame($r['id'],$legacy);ivSame($r['replayed'],true);ivSame(ivRows($f),$before);
});
ivTest('All three permitted image formats pass actual MIME, signature and dimensions checks',function(){
    foreach([[ivPng(),'image/png'],[ivJpeg(),'image/jpeg'],[ivWebp(),'image/webp']]as [$input,$mime]){$v=StockReceiptImages::validate($input);ivSame($v['mime_type'],$mime);ivSame($v['pixel_width'],4);ivSame($v['pixel_height'],6);ivSame($v['sha256'],hash('sha256',base64_decode($v['content_base64'])));}
});
ivTest('SVG, remote URLs, false MIME and malformed image contents are rejected',function(){
    foreach(['data:image/svg+xml;base64,'.base64_encode('<svg/>'),'https://example.test/receipt.png','data:image/png;base64,'.base64_encode('<?php echo "not an image"; ?>')]as $url)ivReject(fn()=>StockReceiptImages::validate(['name'=>'receipt.png','data_url'=>$url]),'RECEIPT_IMAGE');
    ivReject(fn()=>StockReceiptImages::validate(['name'=>'receipt.jpg','data_url'=>str_replace('image/png','image/jpeg',ivPng()['data_url'])]),'RECEIPT_IMAGE');
});
ivTest('Oversized and excessive-dimension uploads reject before any stock mutation',function(){
    $large='data:image/png;base64,'.base64_encode(str_repeat('x',StockReceiptImages::MAX_BYTES+1));ivReject(fn()=>StockReceiptImages::validate(['name'=>'large.png','data_url'=>$large]),'RECEIPT_IMAGE_SIZE');
    $raw=base64_decode(explode(',',ivPng()['data_url'],2)[1]);$raw=substr_replace($raw,pack('N',9000),16,4);ivReject(fn()=>StockReceiptImages::validate(['name'=>'wide.png','data_url'=>'data:image/png;base64,'.base64_encode($raw)]),'RECEIPT_IMAGE_DIMENSIONS');
});
ivTest('Truncated image containers are rejected',function(){
    foreach([ivPng(),ivJpeg(),ivWebp()]as $input){[$head,$body]=explode(',',$input['data_url'],2);$raw=base64_decode($body);$input['data_url']=$head.','.base64_encode(substr($raw,0,-1));ivReject(fn()=>StockReceiptImages::validate($input),'RECEIPT_IMAGE');}
});
ivTest('Stored names cannot become response paths or unsafe download filenames',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['receipt_image'=>ivPng('../../receipt<script>.png')]));$photo=$a->inventory->receiptImage($f->actor('lead'),$r['id']);
    ivSame($photo['file_name'],'supplier-receipt-'.$r['id'].'.png');$name=$a->db->one('SELECT original_name FROM purchase_receipt_images')['original_name'];ivTrue(!str_contains($name,'<')&&!str_contains($name,'/')&&!str_contains($name,'..'));
});
ivTest('Photo read requires current authenticated operational access',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['receipt_image'=>ivPng()]));$actor=$f->actor('lead');
    ivReject(fn()=>$a->inventory->receiptImage([...$actor,'scope'=>'onboarding'],$r['id']),'LOGIN_REQUIRED');$a->db->update('staff',(int)$actor['id'],['access_version'=>(int)$actor['access_version']+1]);ivReject(fn()=>$a->inventory->receiptImage($actor,$r['id']),'ACCESS_REVOKED');ivSame($a->inventory->receiptImage($f->actor('owner1'),$r['id'])['mime_type'],'image/png');
});
ivTest('Receiving history pages omit image bytes and preserve supplier-at-receipt snapshot',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_name'=>'Name at receipt','receipt_image'=>ivPng()]));$a->db->update('suppliers',$r['supplier_id'],['name'=>'Later supplier name']);$a->inventory->receive($f->actor('lead'),ivInput($id));
    $first=$a->inventory->list($f->actor('owner1'),['receipts_page_size'=>1]);ivSame($first['receipts_page']['total'],2);ivSame($first['receipts_page']['has_more'],true);ivSame(count($first['receipts']),1);ivTrue(!str_contains(json_encode($first),'content_base64'));
    $second=$a->inventory->list($f->actor('owner1'),['receipts_page'=>1,'receipts_page_size'=>1]);ivSame($second['receipts'][0]['supplier_name'],'Name at receipt');ivTrue((int)$second['receipts'][0]['receipt_image_id']>0);
});
ivTest('Tampered stored image is rejected by integrity check',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['receipt_image'=>ivPng()]));$row=$a->db->one('SELECT id FROM purchase_receipt_images');$a->db->update('purchase_receipt_images',(int)$row['id'],['content_base64'=>base64_encode('changed')]);ivReject(fn()=>$a->inventory->receiptImage($f->actor('owner1'),$r['id']),'RECEIPT_IMAGE_INTEGRITY');
});
ivTest('Inactive supplier is not duplicated by typed receiving',function(){
    $f=ivFixture();$a=$f->app;$id=ivItem($f);$vendor=$a->inventory->supplier($f->actor('lead'),['name'=>'Inactive vendor'])['id'];$a->db->update('suppliers',$vendor,['status'=>'inactive']);$before=ivRows($f);ivReject(fn()=>$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_name'=>'INACTIVE VENDOR'])),'SUPPLIER');ivSame(ivRows($f),$before);
});
ivTest('Photo and its stock document survive closing and reopening a persisted database copy',function(){
    $dir=sys_get_temp_dir().'/ecipoms-v060-stock-'.bin2hex(random_bytes(6));mkdir($dir,0700);$path=$dir.'/source.sqlite';$copy=$dir.'/copy.sqlite';
    try{$f=ivFixture($path);$a=$f->app;$id=ivItem($f);$r=$a->inventory->receive($f->actor('lead'),ivInput($id,['supplier_name'=>'Persisted supplier','receipt_image'=>ivJpeg()]));$original=$a->inventory->receiptImage($f->actor('owner1'),$r['id']);ivTrue(copy($path,$copy));$restored=new Application($a->config,new Database(new SqlitePdoDriver($copy)),$f->clock,new TestFactors());ivSame($restored->inventory->receiptImage($f->actor('owner1'),$r['id']),$original);ivSame((int)$restored->db->record('inventory_items',$id)['current_stock'],20000);$restored->audit->verify();unset($restored,$f,$a);}finally{foreach(glob($dir.'/*')as $file)unlink($file);rmdir($dir);}
});

$failed=count(array_filter($checks,fn($r)=>!$r['pass']));
$report=['suite'=>'v0.6.0 simplified inventory receiving and private receipt photos','php'=>PHP_VERSION,'database'=>'native PDO SQLite','passed'=>count($checks)-$failed,'failed'=>$failed,'total'=>count($checks),'checks'=>$checks,'scope'=>'Actual inventory service, private raster validation/read, SQLite persistence and immutable historical receiving. Synthetic suppliers and images only. HTTP routing, browser upload/camera, MySQL parallel locking and encrypted mysqldump restore require separate integration checks.'];
$destination=getenv('ECIPOMS_INVENTORY_QA_REPORT')?:__DIR__.'/inventory-v060-results.json';
file_put_contents($destination,json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";exit($failed?1:0);
