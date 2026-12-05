<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Config,Clock,Crypto,Input,Problem,Audit};
use Eclissi\Security\Gate;

/** Optional teaching-menu display assumptions. No inventory, recipes or balances are invented. */
final class DefenseSetup {
    // Keep the original identifier so installed assumptions and their history remain identifiable.
    public const SOURCE_KEY='defense-samples-0.5.1-v1';
    public const DISPLAY_SOURCE_KEY='classroom-menu-display-0.6.2-v1';
    public const NOTICE='Classroom menu assumption; confirm this value with the cafe before business use.';
    public function __construct(private Database $db,private Config $cfg,private Clock $clock,private Gate $gate,private Audit $audit,private Inventory $inventory,private Billing $billing){}
    public static function samples():array {
        return [
            'pitchers'=>[
                ['code'=>'lemongrass','name'=>'Lemon Grass - Pitcher (1.5 L)','price'=>22800],
                ['code'=>'kasemonade','name'=>'Kasemonade - Pitcher (1.5 L)','price'=>22800],
                ['code'=>'wintertea','name'=>'Winter Iced Tea - Pitcher (1.5 L)','price'=>24800]
            ],
            'temperatures'=>['Oreo Latte'=>'cold','Thai Tea'=>'cold','Steamed Milk'=>'hot','Espresso'=>'hot','Extra Espresso Shot'=>'hot'],
            'ingredients'=>[],
            'portions'=>['rice'=>['label'=>'Rice portion'],'drinks'=>['label'=>'Drink serving'],'fries'=>['label'=>'Fries portion']],
            'student_policy'=>'Operator views a current school-issued student ID; no ID image is collected. Owner must confirm the actual promotion policy.',
            'notice'=>self::NOTICE
        ];
    }
    private function guard(array $actor,bool $lock=false):array {
        $u=$this->gate->owner($actor,true,$lock);
        Problem::require($this->cfg->get('APP_ENV')==='development'&&$this->billing->profile()['mode']==='demo','DEFENSE_ONLY','Classroom menu setup requires a development installation with demonstration billing.',403);
        Problem::require($this->db->one("SELECT id FROM audit_events WHERE action='demo.seeded' AND target='development'")!==null,'DEFENSE_ONLY','Classroom menu setup is limited to the existing synthetic teaching installation.',403);
        return $u;
    }
    private function existing():?array {
        return $this->db->one('SELECT * FROM catalog_imports WHERE source_key=?',[self::DISPLAY_SOURCE_KEY])
            ??$this->db->one('SELECT * FROM catalog_imports WHERE source_key=?',[self::SOURCE_KEY]);
    }
    private function plan():array {
        $done=$this->existing();
        Problem::require($this->db->one('SELECT id FROM catalog_imports WHERE source_key=?',[CatalogImport::SOURCE_KEY])!==null||$this->db->one('SELECT id FROM catalog_setup_runs WHERE source_key=?',[CatalogImport::SOURCE_KEY])!==null,'BASE_MENU_REQUIRED','Complete the supplied cafe menu installation first.',409);
        $s=self::samples();$changes=[];$preserved=[];$conflicts=[];
        foreach($s['temperatures'] as $name=>$temperature){
            $rows=$this->db->rows('SELECT p.*,m.name,m.record_version FROM menu_item_profiles p JOIN menu_items m ON m.id=p.menu_item_id WHERE m.name=? ORDER BY p.id',[$name]);
            $r=count($rows)===1?$rows[0]:null;
            if($r&&$r['temperature']==='unspecified'&&str_starts_with((string)$r['source_code'],'menu-'))$changes[]=['profile_id'=>(int)$r['id'],'menu_item_id'=>(int)$r['menu_item_id'],'name'=>$name,'temperature'=>$temperature];
            else $preserved[]=$name.': existing classification or ambiguous/missing item retained.';
        }
        if(!$done)foreach($s['pitchers'] as $v)if($this->db->one('SELECT id FROM menu_items WHERE name=?',[$v['name']]))$conflicts[]=$v['name'].' already exists; it is preserved for separate review.';
        $state=[];foreach(['menu_items','menu_item_profiles','menu_categories','service_portions'] as $table)$state[$table]=$this->db->rows("SELECT * FROM $table ORDER BY id");
        $plan=['source_key'=>self::DISPLAY_SOURCE_KEY,'samples'=>$s,'include_sample_stock'=>false,'temperature_changes'=>$changes,'portion_changes'=>[],
            'preserved'=>$preserved,'conflicts'=>$conflicts,'already_applied'=>$done!==null,'import_id'=>$done?(int)$done['id']:null];
        $plan['plan_hash']=hash('sha256',Crypto::canonical([$plan,$state]));
        return $plan;
    }
    public function preview(array $actor,array $data=[]):array {
        $this->guard($actor);
        return $this->db->snapshot(fn()=>$this->plan());
    }
    public function apply(array $actor,array $data):array {
        $u=$this->guard($actor);Input::exactKeys($data,['plan_hash','confirm_demo_values','include_sample_stock']);
        Problem::require(($data['confirm_demo_values']??false)===true,'CONFIRM','Confirm the optional classroom menu values before applying.');
        return $this->db->transaction(function()use($u,$data){
            $this->guard($u,true);$this->db->lock('SELECT id FROM system_state WHERE id=1');
            $done=$this->existing();
            if($done)return ['id'=>(int)$done['id'],'replayed'=>true,'summary'=>json_decode($done['summary_json'],true),'message'=>'Existing menu assumptions and all historical inventory records are retained.'];
            Problem::require(!in_array($data['include_sample_stock']??false,[true,1,'1'],true),'MANUAL_INVENTORY','Stock is not fabricated. Record actual receiving or an approved opening count.',409);
            $plan=$this->plan();
            Problem::require($plan['conflicts']===[],'DEFENSE_CONFLICT',implode(' ',$plan['conflicts']),409);
            Problem::require(hash_equals($plan['plan_hash'],(string)($data['plan_hash']??'')),'STALE_PLAN','The catalog changed. Review the current display setup before applying.',409);
            $s=$plan['samples'];
            $parent=$this->db->one("SELECT * FROM menu_categories WHERE parent_id IS NULL AND name='Drinks' ORDER BY id");
            Problem::require($parent&&$parent['status']==='active','DEFENSE_CATEGORY','The active Drinks category is required.',409);
            $category=$this->db->one("SELECT * FROM menu_categories WHERE parent_id=? AND name='Pitchers' AND status='active' ORDER BY id",[$parent['id']]);
            $categoryId=$category?(int)$category['id']:$this->db->insert('menu_categories',['parent_id'=>$parent['id'],'code'=>'classroom062-pitchers','name'=>'Pitchers','sort_order'=>90]);
            $menuIds=[];
            foreach($s['pitchers'] as $v){
                $id=$this->db->insert('menu_items',['name'=>$v['name'],'category'=>'Drinks','price'=>$v['price'],'is_unli'=>0,'stock_tracked'=>0]);
                $this->db->insert('menu_item_profiles',['menu_item_id'=>$id,'source_code'=>'classroom062-'.$v['code'],'category_id'=>$categoryId,'serving'=>'pitcher','temperature'=>'cold','recipe_status'=>'pending','recipe_notes'=>'Actual stock use is recorded independently.','source_note'=>self::NOTICE]);$menuIds[]=$id;
            }
            foreach($plan['temperature_changes'] as $v){
                $profile=$this->db->record('menu_item_profiles',$v['profile_id']);
                $this->db->update('menu_item_profiles',$v['profile_id'],['temperature'=>$v['temperature'],'source_note'=>mb_substr(trim($profile['source_note'].' '.self::NOTICE.' Temperature: '.$v['temperature']),0,500)]);
                $item=$this->db->record('menu_items',$v['menu_item_id']);$this->db->update('menu_items',$v['menu_item_id'],['record_version'=>(int)$item['record_version']+1]);
            }
            foreach($s['portions']as $kind=>$v)if(!$this->db->one('SELECT id FROM service_portions WHERE service_kind=?',[$kind]))
                $this->db->insert('service_portions',['service_kind'=>$kind,'portion_label'=>$v['label'],'status'=>'confirmed','recipe_notes'=>'Serving label only. Actual stock use is recorded independently.']);
            $summary=['sample_menu_ids'=>$menuIds,'sample_inventory_ids'=>[],'sample_receiving'=>false,'inventory_mode'=>'manual','temperature_changes'=>$plan['temperature_changes'],'preserved'=>$plan['preserved'],'notice'=>self::NOTICE];
            $id=$this->db->insert('catalog_imports',['source_key'=>self::DISPLAY_SOURCE_KEY,'source_hash'=>hash('sha256',Crypto::canonical($s)),'plan_hash'=>$plan['plan_hash'],'applied_by'=>$u['id'],'applied_at'=>$this->clock->now(),'summary_json'=>Crypto::canonical($summary)]);
            $this->audit->record((int)$u['id'],'classroom.display.applied','catalog-import:'.$id,['sample_menu_ids'=>$menuIds,'stock_added'=>0,'recipes_added'=>0,'notice'=>self::NOTICE]);
            return ['id'=>$id,'replayed'=>false,'summary'=>$summary,'message'=>'Optional pitcher and temperature classifications saved. Inventory remains independent and starts at zero.'];
        });
    }
}
