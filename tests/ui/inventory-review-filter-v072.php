<?php
declare(strict_types=1);
/** Isolated service regression: changing expiry policy must expose affected batches for review. */
require dirname(__DIR__,2).'/bootstrap.php';
require dirname(__DIR__).'/Fixtures.php';
use EclissiTests\Fixture;
use Eclissi\Core\Crypto;
$f=new Fixture();$a=$f->app;$actor=$f->actor('lead');
$id=$a->inventory->create($actor,['name'=>'Policy review fixture','unit'=>'piece','expiry_mode'=>'none'])['id'];
$a->inventory->receive($actor,['inventory_id'=>$id,'quantity'=>'5','no_expiry'=>true,'lot_code'=>'ACTUAL-UNDATED','submission_key'=>Crypto::token()]);
$other=$a->inventory->create($actor,['name'=>'Packaging stays undated','unit'=>'piece','expiry_mode'=>'none'])['id'];
$a->inventory->receive($actor,['inventory_id'=>$other,'quantity'=>'2','no_expiry'=>true,'submission_key'=>Crypto::token()]);
$before=$a->inventory->list($actor,['lots_status'=>'unknown']);
if($before['lots']!==[])throw new RuntimeException('No-expiry packaging incorrectly needs review before a policy change.');
$item=$a->db->record('inventory_items',$id);
$a->inventory->update($actor,['id'=>$id,'version'=>$item['record_version'],'name'=>$item['name'],'expiry_mode'=>'required']);
$after=$a->inventory->list($actor,['lots_status'=>'unknown']);
if(count($after['lots'])!==1||(int)$after['lots'][0]['inventory_id']!==(int)$id)throw new RuntimeException('The review filter does not select exactly the batch now requiring a date.');
$lot=$after['lots'][0];$current=array_column($after['items'],null,'id')[$id];
if($lot['expires_on']!==null||$lot['expiry_status']!=='none'||(int)$lot['quantity_remaining']!==50000||(int)$current['current_stock']!==50000||(int)$current['usable_stock']!==0)throw new RuntimeException('Filtering changed the lot or stock instead of exposing it for review.');
echo json_encode(['passed'=>true,'remaining_q4'=>(int)$lot['quantity_remaining'],'expiry_status'=>$lot['expiry_status'],'usable_q4'=>$current['usable_stock']],JSON_THROW_ON_ERROR)."\n";
