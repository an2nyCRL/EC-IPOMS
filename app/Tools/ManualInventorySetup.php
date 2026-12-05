<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Application;
use Eclissi\Core\{Crypto,Problem};
use Eclissi\Modules\{CatalogImport,DefenseSetup};

/** Add definitions only. Never convert balances, infer purchases or rewrite recipes. */
final class ManualInventorySetup {
    public const SOURCE_KEY='proposed-purchased-stock-0.6.2-v1';
    public static function run(Application $app):array {
        Problem::require(PHP_SAPI==='cli','FORBIDDEN','Use the local installation console.',403);
        $file=dirname(__DIR__,2).'/database/cafe_inventory.json';
        $source=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        $hash=hash_file('sha256',$file);
        Problem::require(($source['source_key']??'')===self::SOURCE_KEY,'INVENTORY_SOURCE','The proposed inventory definition has an unexpected version.',500);
        return $app->db->transaction(function()use($app,$source,$hash){
            $db=$app->db;$db->lock('SELECT id FROM system_state WHERE id=1');
            $done=$db->one('SELECT * FROM catalog_setup_runs WHERE source_key=?',[self::SOURCE_KEY]);
            if($done){
                Problem::require(hash_equals($done['source_hash'],$hash),'IMPORT_SOURCE_CHANGED','Use a versioned inventory upgrade; existing proposed definitions cannot be silently replaced.',409);
                return ['replayed'=>true,'summary'=>json_decode($done['summary_json'],true,64,JSON_THROW_ON_ERROR)];
            }
            $summary=['tracking_mode'=>'manual','created_ids'=>[],'matched_existing_ids'=>[],'review_needed'=>[],
                'legacy_item_ids'=>[],'archived_empty_legacy_ids'=>[],'stock_added'=>0,'recipes_changed'=>0,
                'notice'=>$source['notice']];
            self::markLegacy($app,$summary);
            $category=self::category($app);
            $existing=$db->rows('SELECT * FROM inventory_items ORDER BY id');
            $knownWing=self::knownWing($app);
            foreach($source['items'] as $definition){
                $code='purchased062-'.$definition['code'];
                $same=array_values(array_filter($existing,static fn($r)=>self::name($r['name'])===self::name($definition['name'])));
                // A known earlier wing item remains in its existing unit. We never
                // call grams "pieces", convert its balance, or create a second stock pool.
                if($definition['code']==='raw-wings'&&$same===[]&&$knownWing)$same=[$knownWing];
                $match=count($same)===1?$same[0]:null;
                $knownMatch=$match&&$knownWing&&(int)$match['id']===(int)$knownWing['id']&&$definition['code']==='raw-wings';
                if($same&&(!$match||(!$knownMatch&&$match['unit']!==$definition['unit'])||$match['status']!=='active')){
                    $summary['review_needed'][]=['name'=>$definition['name'],'reason'=>'An existing same-name definition has a different unit, inactive state, or multiple matches. All existing rows are retained; no duplicate is added.'];
                    continue;
                }
                if($match&&$db->one('SELECT id FROM inventory_item_setup WHERE inventory_id=?',[$match['id']])){
                    $summary['review_needed'][]=['name'=>$definition['name'],'reason'=>'The matching stock row already has retained setup metadata. It is preserved without adding a duplicate.'];
                    continue;
                }
                $id=$match?(int)$match['id']:$db->insert('inventory_items',['category_id'=>$category,'name'=>$definition['name'],
                    'unit'=>$definition['unit'],'created_at'=>$app->clock->now(),'updated_at'=>$app->clock->now()]);
                $note=$match?'Existing stock definition, unit, balance and history retained. Review it against the proposed purchased ingredient.':$definition['note'];
                $db->insert('inventory_item_setup',['inventory_id'=>$id,'source_key'=>self::SOURCE_KEY,'source_code'=>$code,
                    'origin'=>$match?'matched_existing':'suggested','note'=>$note,'created_at'=>$app->clock->now()]);
                $summary[$match?'matched_existing_ids':'created_ids'][]=$id;
            }
            $summary['proposed_definitions']=count($source['items']);
            $summary['created']=count($summary['created_ids']);$summary['matched_existing']=count($summary['matched_existing_ids']);
            $db->insert('catalog_setup_runs',['source_key'=>self::SOURCE_KEY,'source_hash'=>$hash,'summary_json'=>Crypto::canonical($summary),'applied_at'=>$app->clock->now()]);
            $app->audit->record(null,'inventory.manual_setup','inventory-source:'.self::SOURCE_KEY,$summary);
            return ['replayed'=>false,'summary'=>$summary];
        });
    }
    private static function name(string $v):string {return mb_strtolower(trim($v),'UTF-8');}
    private static function category(Application $app):int {
        $db=$app->db;$category=$db->one("SELECT * FROM inventory_categories WHERE name='General'");
        if(!$category)return $db->insert('inventory_categories',['name'=>'General','description'=>'Purchased ingredients and packaging; definitions require cafe review.']);
        if($category['status']==='active')return (int)$category['id'];
        $active=$db->one("SELECT id FROM inventory_categories WHERE status='active' ORDER BY id LIMIT 1");
        if($active)return (int)$active['id'];
        for($n=1;$n<=100;$n++){
            $name=$n===1?'General stock':'General stock '.$n;
            if(!$db->one('SELECT id FROM inventory_categories WHERE name=?',[$name]))return $db->insert('inventory_categories',['name'=>$name,'description'=>'Purchased ingredients and packaging; definitions require cafe review.']);
        }
        throw new Problem('CATEGORY','Review existing stock categories before adding the proposed definitions.',409);
    }
    private static function knownWing(Application $app):?array {
        $db=$app->db;
        $ids=[];
        foreach(['catalog_setup_runs','catalog_imports']as $table){
            $row=$db->one("SELECT summary_json FROM $table WHERE source_key=?",[CatalogImport::SOURCE_KEY]);
            if($row){$summary=json_decode($row['summary_json'],true);$id=(int)($summary['wing_inventory_id']??0);if($id)$ids[]=$id;}
        }
        $seed=$db->one("SELECT inventory_id FROM inventory_transactions WHERE source_key='demo:opening:1'");
        if($seed)$ids[]=(int)$seed['inventory_id'];
        foreach(array_unique($ids)as $id){
            $row=$db->one('SELECT * FROM inventory_items WHERE id=?',[$id]);
            if($row&&$row['status']==='active'&&in_array($row['name'],['Wings','Chicken wing pieces','Raw chicken wings'],true)&&in_array($row['unit'],['piece','gram'],true))return $row;
        }
        return null;
    }
    private static function markLegacy(Application $app,array &$summary):void {
        $db=$app->db;$candidates=[];
        foreach([['demo:opening:2','Rice portions','portion'],['demo:opening:3','Bottled drinks','bottle']]as [$key,$name,$unit]){
            $row=$db->one('SELECT i.* FROM inventory_items i JOIN inventory_transactions t ON t.inventory_id=i.id WHERE t.source_key=?',[$key]);
            if($row&&$row['name']===$name&&$row['unit']===$unit)$candidates[(int)$row['id']]=$row;
        }
        $old=$db->one('SELECT summary_json FROM catalog_imports WHERE source_key=?',[DefenseSetup::SOURCE_KEY]);
        if($old){
            $saved=json_decode($old['summary_json'],true);
            foreach(['rice'=>['Cooked rice','gram'],'drinks'=>['Prepared iced tea','millilitre'],'fries'=>['Plain fries','gram']]as $key=>[$name,$unit]){
                $id=(int)($saved['sample_inventory_ids'][$key]??0);
                $row=$id?$db->one('SELECT * FROM inventory_items WHERE id=?',[$id]):null;
                if($row&&$row['name']===$name&&$row['unit']===$unit)$candidates[$id]=$row;
            }
        }
        foreach($candidates as $id=>$row){
            if($db->one('SELECT id FROM inventory_item_setup WHERE inventory_id=?',[$id]))continue;
            $db->insert('inventory_item_setup',['inventory_id'=>$id,'source_key'=>self::SOURCE_KEY,'source_code'=>'legacy062-'.$id,
                'origin'=>'legacy_sample','note'=>'Retained earlier setup example. Its original name, unit, stock and history are preserved; it is not a recommended purchased ingredient. Review any balance before archiving.','created_at'=>$app->clock->now()]);
            $summary['legacy_item_ids'][]=$id;
            $used=false;foreach(['inventory_transactions','purchases','inventory_counts']as $table)if($db->one("SELECT id FROM $table WHERE inventory_id=? LIMIT 1",[$id])){$used=true;break;}
            if(!$used&&(int)$row['current_stock']===0&&(int)$row['record_version']===1&&$row['status']==='active'){
                $db->update('inventory_items',$id,['status'=>'inactive','record_version'=>2,'updated_at'=>$app->clock->now()]);
                $summary['archived_empty_legacy_ids'][]=$id;
            }
        }
    }
}
