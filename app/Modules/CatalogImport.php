<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Crypto,Input,Problem,Audit};
use Eclissi\Security\Gate;

/** Fixed user-supplied menu; existing reviewed imports and CLI upgrades are repeat-safe. */
final class CatalogImport {
    public const SOURCE_KEY='user-menu-2026-11-18-v1';
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Audit $audit){}
    public static function source():array {
        return json_decode(file_get_contents(dirname(__DIR__,2).'/database/cafe_menu.json'),true,512,JSON_THROW_ON_ERROR);
    }
    /**
     * The installation upgrade applies the already supplied menu once. It does not
     * depend on a browser import button or pretend that a staff member approved it.
     * Installed source rows, custom items, quantities and existing recipes survive.
     */
    public function ensureSupplied():array {
        Problem::require(PHP_SAPI==='cli','FORBIDDEN','Automatic menu setup is an installation-console operation.',403);
        return $this->db->transaction(function(){
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $hash=hash_file('sha256',dirname(__DIR__,2).'/database/cafe_menu.json');
            $done=$this->db->one('SELECT * FROM catalog_setup_runs WHERE source_key=?',[self::SOURCE_KEY]);
            if($done){
                Problem::require(hash_equals($done['source_hash'],$hash),'IMPORT_SOURCE_CHANGED','Use a versioned menu upgrade; the installed source definition cannot be silently replaced.',409);
                return ['replayed'=>true,'summary'=>json_decode($done['summary_json'],true,32,JSON_THROW_ON_ERROR)];
            }
            $prior=$this->db->one('SELECT * FROM catalog_imports WHERE source_key=?',[self::SOURCE_KEY]);
            if($prior)Problem::require(hash_equals($prior['source_hash'],$hash),'IMPORT_SOURCE_CHANGED','The existing menu import came from a different source revision.',409);
            $archive=$this->demoCandidates();
            $summary=['source_items'=>count(self::source()['items']),'created'=>0,'linked'=>0,'archived_menu_ids'=>[],
                'archived_flavor_ids'=>[],'retired_discount_ids'=>[],'preserved_recipe_conflicts'=>[],
                'existing_import_preserved'=>$prior!==null,'stock_added'=>0];
            if($prior){
                $previous=json_decode($prior['summary_json'],true,32,JSON_THROW_ON_ERROR);
                $summary['wing_inventory_id']=(int)($previous['wing_inventory_id']??0);
            }else{
                $inventory=0;
                $plan=$this->plans(['wing_inventory_id'=>$inventory,'archive_menu_ids'=>[]]);
                $menuIds=[];
                foreach($plan['items']as $item){
                    $id=$item['menu_item_id'];
                    if($item['action']==='already_imported'){$menuIds[$item['source_code']]=(int)$id;continue;}
                    // A manual same-name row is never overwritten. Linking is limited
                    // to an exact unprofiled Food/Drinks row with untouched metadata.
                    if($id){
                        $candidate=$this->db->record('menu_items',(int)$id);
                        if($candidate['category']!==$item['category']||(int)$candidate['record_version']!==1||$candidate['status']!=='available')$id=null;
                    }
                    if(!$id){
                        $id=$this->db->insert('menu_items',['name'=>$item['name'],'category'=>$item['category'],'price'=>$item['price'],'is_unli'=>$item['is_unli'],'stock_tracked'=>$item['stock_tracked']]);
                        $summary['created']++;
                    }else $summary['linked']++;
                    $path=[$item['category']];if(!empty($item['menu_group']))$path[]=$item['menu_group'];$path[]=$item['subcategory'];
                    $unli=(int)$item['is_unli'];$wings=(int)($item['wing_pieces']??0);
                    $this->db->insert('menu_item_profiles',['menu_item_id'=>$id,'source_code'=>$item['source_code'],'category_id'=>$this->category($path),
                        'serving'=>$item['serving'],'temperature'=>$item['temperature'],
                        'flavor_family'=>($item['flavor_family']??null)==='wings'?'wing':($item['flavor_family']??null),
                        'max_flavors'=>!empty($item['flavor_family'])?1:0,'wing_pieces'=>$wings,'chicken_pieces'=>(int)($item['chicken_pieces']??0),
                        'student_rate'=>(int)($item['student_rate']??false),'includes_rice'=>$unli,'includes_drinks'=>$unli,
                        'includes_fries'=>(int)($item['includes_fries']??false),'recipe_status'=>'pending',
                        'recipe_notes'=>'Inventory use is recorded separately from menu sales and refills.',
                        'source_note'=>$item['source_note']??'']);
                    $menuIds[$item['source_code']]=(int)$id;
                }
                foreach($plan['items']as $item)if(!empty($item['student_rate'])){
                    $regular=null;foreach($plan['items']as $other)if($other['is_unli']&&!($other['student_rate']??false)&&(bool)($other['includes_fries']??false)===(bool)($item['includes_fries']??false)){$regular=$menuIds[$other['source_code']];break;}
                    Problem::require($regular!==null,'REGULAR_RATE_REQUIRED','The supplied student package needs its matching regular package.',409);
                    $p=$this->db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$menuIds[$item['source_code']]]);
                    if($p['regular_menu_item_id']===null)$this->db->update('menu_item_profiles',(int)$p['id'],['regular_menu_item_id'=>$regular]);
                }
                foreach($plan['flavors']as $f){
                    if($f['action']==='already_imported')continue;
                    $id=$f['flavor_id']??$this->db->insert('flavors',['name'=>$f['storage_name'],'spice_level'=>$f['family']==='heat'?(int)substr($f['name'],3):0]);
                    $p=$this->db->one('SELECT * FROM flavor_profiles WHERE flavor_id=?',[$id]);
                    $values=['family'=>$f['family'],'display_name'=>!empty($p['display_name'])?$p['display_name']:$f['name'],'source_code'=>$f['source_code'],
                        'recipe_notes'=>$p['recipe_notes']??'Inventory use is recorded separately.'];
                    if($p)$this->db->update('flavor_profiles',(int)$p['id'],$values);else $this->db->insert('flavor_profiles',['flavor_id'=>$id,...$values]);
                }
                foreach(['rice','drinks','fries']as $kind)if(!$this->db->one('SELECT id FROM service_portions WHERE service_kind=?',[$kind]))$this->db->insert('service_portions',['service_kind'=>$kind,'portion_label'=>['rice'=>'Rice portion','drinks'=>'Drink serving','fries'=>'Fries portion'][$kind],'status'=>'confirmed','recipe_notes'=>'Serving label only. Actual inventory use is recorded separately.']);
                $summary['wing_inventory_id']=$inventory;
            }
            foreach($archive as $row)if($row['status']!=='unavailable'){
                $this->db->update('menu_items',(int)$row['id'],['status'=>'unavailable','record_version'=>(int)$row['record_version']+1]);
                $summary['archived_menu_ids'][]=(int)$row['id'];
            }
            if($this->db->one("SELECT id FROM audit_events WHERE action='demo.seeded' AND target='development'")){
                foreach(['Classic Buffalo','Garlic Parmesan','Honey Soy','Smoky Barbecue','Salted Egg','Spicy Korean']as $n=>$name){
                    $f=$this->db->one('SELECT * FROM flavors WHERE id=?',[$n+1]);
                    if($f&&$f['name']===$name&&(int)$f['spice_level']===0&&(int)$f['record_version']===1&&$f['status']==='available'&&!$this->db->one('SELECT id FROM flavor_profiles WHERE flavor_id=?',[$f['id']])){
                        $this->db->update('flavors',(int)$f['id'],['status'=>'unavailable','record_version'=>2]);$summary['archived_flavor_ids'][]=(int)$f['id'];
                    }
                }
                $discount=$this->db->one('SELECT * FROM discounts WHERE id=3');
                if($discount&&in_array($discount['name'],['Demo employee promotion','Employee promotion'],true)&&$discount['kind']==='percentage'&&(int)$discount['value']===1000&&(int)$discount['requires_validation']===0&&(int)$discount['record_version']===1&&$discount['status']==='active'){
                    $this->db->update('discounts',3,['status'=>'inactive','record_version'=>2]);$summary['retired_discount_ids'][]=3;
                }
            }
            $summary['flavor_choices']=count(self::source()['wing_flavors'])+count(self::source()['extreme_heat_flavors'])+count(self::source()['fries_flavors']);
            $summary['inventory_mode']='manual';$summary['recipe_coverage']='Historical recipes are retained. Actual stock use is recorded independently.';
            $this->db->insert('catalog_setup_runs',['source_key'=>self::SOURCE_KEY,'source_hash'=>$hash,'summary_json'=>Crypto::canonical($summary),'applied_at'=>$this->clock->now()]);
            $this->audit->record(null,'catalog.installation_upgrade','catalog-source:'.self::SOURCE_KEY,$summary);
            return ['replayed'=>false,'summary'=>$summary,'message'=>'Supplied cafe menu is ready. Saved transactions, custom menu edits and stock balances were retained.'];
        });
    }
    private static function code(string $type,string $identity):string {return $type.'-'.substr(hash('sha256',$identity),0,32);}
    private static function normalized(string $name):string {return mb_strtolower(trim($name),'UTF-8');}
    private function request(array $data):array {
        $wing=Input::integer($data['wing_inventory_id']??0,0);
        $ids=$data['archive_menu_ids']??[];
        if(is_string($ids))$ids=$ids===''?[]:explode(',',$ids);
        Problem::require(is_array($ids)&&count($ids)<=200,'IMPORT','Select at most 200 legacy menu rows.');
        $ids=array_values(array_unique(array_map(static fn($id)=>Input::id($id),$ids)));sort($ids,SORT_NUMERIC);
        return ['wing_inventory_id'=>$wing,'archive_menu_ids'=>$ids];
    }
    private function plans(array $request):array {
        $source=self::source();$sourceHash=hash_file('sha256',dirname(__DIR__,2).'/database/cafe_menu.json');
        $done=$this->db->one('SELECT * FROM catalog_imports WHERE source_key=?',[self::SOURCE_KEY]);
        $existing=$this->db->rows('SELECT * FROM menu_items ORDER BY id');$profiles=$this->db->rows('SELECT * FROM menu_item_profiles ORDER BY id');
        $byCode=[];foreach($profiles as $p)if($p['source_code']!==null)$byCode[$p['source_code']]=$p;
        $items=[];$nameConflicts=0;
        foreach($source['items']as $item){
            $code=self::code('menu',implode('|',[$item['category'],$item['menu_group']??'',$item['subcategory'],$item['name']]));
            $row=[...$item,'source_code'=>$code,'price'=>(int)$item['price_pesos']*100,'is_unli'=>(int)($item['is_unli']??false),'stock_tracked'=>0,'menu_item_id'=>null,'action'=>'create','candidate_ids'=>[]];
            if(isset($byCode[$code])){$row['menu_item_id']=(int)$byCode[$code]['menu_item_id'];$row['action']='already_imported';}
            else{
                $same=array_values(array_filter($existing,static fn($r)=>self::normalized($r['name'])===self::normalized($item['name'])));
                $exact=array_values(array_filter($same,static fn($r)=>(int)$r['price']===$row['price']&&(int)$r['is_unli']===$row['is_unli']));
                $exact=array_values(array_filter($exact,fn($r)=>!$this->db->one('SELECT id FROM menu_item_profiles WHERE menu_item_id=?',[$r['id']])));
                if(count($exact)===1){$row['action']='link';$row['menu_item_id']=(int)$exact[0]['id'];}
                elseif($same){$row['action']='name_conflict';$row['candidate_ids']=array_map(static fn($r)=>(int)$r['id'],$same);$nameConflicts++;}
            }
            $items[]=$row;
        }
        $flavors=[];$allFlavors=$this->db->rows('SELECT f.*,p.family,p.source_code FROM flavors f LEFT JOIN flavor_profiles p ON p.flavor_id=f.id ORDER BY f.id');
        foreach(['wing'=>'wing_flavors','heat'=>'extreme_heat_flavors','fries'=>'fries_flavors']as $family=>$key)foreach($source[$key]as $name){
            $code=self::code('flavor',$family.'|'.$name);$target=null;$action='create';$storageName=$name;
            foreach($allFlavors as $f)if($f['source_code']===$code){$target=$f;$action='already_imported';break;}
            if(!$target){
                $same=array_values(array_filter($allFlavors,static fn($f)=>self::normalized($f['name'])===self::normalized($name)));
                foreach($same as $f){
                    if(($f['family']===$family||$f['family']===null)&&!($family==='fries'&&$f['family']===null)){$target=$f;$action='link';break;}
                }
                if(!$target&&$same)$storageName=$name.' — '.ucfirst($family);
            }
            $flavors[]=['name'=>$name,'storage_name'=>$storageName,'family'=>$family,'source_code'=>$code,'flavor_id'=>$target?(int)$target['id']:null,'action'=>$action];
        }
        $archive=[];
        foreach($request['archive_menu_ids']as $id){
            $row=$this->db->record('menu_items',$id);
            Problem::require(!in_array($id,array_column($items,'menu_item_id'),true),'ARCHIVE_CONFLICT','A row used by this supplied menu cannot be archived by its import.');
            $archive[]=['id'=>$id,'name'=>$row['name'],'price'=>(int)$row['price'],'status'=>$row['status'],'record_version'=>(int)$row['record_version']];
        }
        $wing=['action'=>'manual','id'=>null,'note'=>'Inventory is maintained separately; no menu recipes are created.'];$recipeConflicts=[];
        $plan=['source_key'=>self::SOURCE_KEY,'source_hash'=>$sourceHash,'items'=>$items,'flavors'=>$flavors,'wing_inventory'=>$wing,'archive_items'=>$archive,'name_conflicts'=>$nameConflicts,'recipe_conflicts'=>$recipeConflicts,'categories'=>$this->db->rows('SELECT * FROM menu_categories ORDER BY id')];
        // Preserve current catalog versions/recipes in the reviewed digest; do not silently overwrite.
        $state=['menu'=>$existing,'profiles'=>$profiles,'flavors'=>$allFlavors,'mappings'=>$this->db->rows('SELECT * FROM stock_mappings ORDER BY id')];
        $plan['plan_hash']=hash('sha256',Crypto::canonical([$plan,$state]));
        $plan['already_applied']=$done!==null;$plan['import_id']=$done?(int)$done['id']:null;
        $plan['unconfirmed']=$source['unconfirmed'];$plan['demo_archive_candidates']=$this->demoCandidates();
        $plan['request']=$request;
        return $plan;
    }
    public function preview(array $actor,array $data=[]):array {
        $this->gate->owner($actor,true);
        return $this->db->snapshot(fn()=>$this->plans($this->request($data)));
    }
    private function demoCandidates():array {
        if(!$this->db->one("SELECT id FROM audit_events WHERE action='demo.seeded' AND target='development'"))return [];
        $definitions=[['Unli Wings','Unli Wings',29900,1,0],['Chicken Rice Bowl','Rice meals',15900,0,1],['Bottled Iced Tea','Beverages',6500,0,1],['Cafe Latte','Coffee',12000,0,0],['Iced Americano','Coffee',9500,0,0],['Chocolate Waffle','Desserts',14500,0,0],['Fries','Sides',8500,0,0],['Pasta Alfredo','Pasta',19500,0,0]];
        $out=[];foreach($definitions as $n=>[$name,$category,$price,$unli,$tracked]){
            $r=$this->db->one('SELECT * FROM menu_items WHERE id=?',[$n+1]);
            if($r&&$r['name']===$name&&$r['category']===$category&&(int)$r['price']===$price&&(int)$r['is_unli']===$unli&&(int)$r['stock_tracked']===$tracked&&(int)$r['record_version']===1&&!$this->db->one('SELECT id FROM menu_item_profiles WHERE menu_item_id=?',[$r['id']]))$out[]=$r;
        }
        return $out;
    }
    private function category(array $path):int {
        $parent=null;$names=[];
        foreach($path as $name){
            $names[]=$name;$code=self::code('category',implode('|',$names));
            $row=$this->db->one('SELECT * FROM menu_categories WHERE code=?',[$code]);
            if($row){Problem::require($row['status']==='active','CATEGORY','An imported category was deactivated; review it before importing.');$parent=(int)$row['id'];}
            else $parent=$this->db->insert('menu_categories',['parent_id'=>$parent,'code'=>$code,'name'=>$name]);
        }
        return $parent;
    }
    public function apply(array $actor,array $data):array {
        $actor=$this->gate->owner($actor,true);
        Input::exactKeys($data,['plan_hash','wing_inventory_id','archive_menu_ids','confirm','allow_name_conflicts']);
        Problem::require(($data['confirm']??false)===true,'CONFIRM','Review and confirm the menu import and any selected archives.');
        $hash=Input::text($data['plan_hash']??'',64);$request=$this->request($data);
        return $this->db->transaction(function()use($actor,$data,$hash,$request){
            $actor=$this->gate->owner($actor,true,true);
            // Runtime already owns the system-state lock; migration metadata stays read-only.
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            Problem::require($this->db->one("SELECT id FROM schema_migrations WHERE id='004_cafe_catalog'")!==null,'UPGRADE_REQUIRED','Apply the catalog schema upgrade before importing.',409);
            $done=$this->db->one('SELECT * FROM catalog_imports WHERE source_key=?',[self::SOURCE_KEY]);
            if($done){Problem::require(hash_equals($done['source_hash'],hash_file('sha256',dirname(__DIR__,2).'/database/cafe_menu.json')),'IMPORT_SOURCE_CHANGED','This menu source was already imported from a different revision.',409);return ['id'=>(int)$done['id'],'replayed'=>true,'summary'=>json_decode($done['summary_json'],true),'message'=>'This menu source was already imported; no existing catalog values were overwritten.'];}
            $this->db->lock('SELECT id FROM menu_items ORDER BY id');
            $this->db->lock('SELECT id FROM menu_categories ORDER BY id');
            $this->db->lock('SELECT id FROM flavors ORDER BY id');
            $plan=$this->plans($request);
            Problem::require(hash_equals($plan['plan_hash'],$hash),'IMPORT_STALE','The catalog or selected stock changed. Preview the import again before applying.',409);
            Problem::require(!$plan['name_conflicts']||($data['allow_name_conflicts']??false)===true,'IMPORT_NAME_CONFLICT','Review the same-name legacy items and explicitly allow separate imported rows. Existing items will not be overwritten.',409);
            Problem::require($plan['recipe_conflicts']===[],'RECIPE_CONFLICT','Existing wing recipes use a different piece-count ingredient or conversion. Select the existing wing stock item and preview again, or review the conflicting recipes through protected editing. No recipe was overwritten or doubled.',409);
            $inventory=0; // Legacy request field is accepted without creating or modifying stock recipes.
            $created=0;$linked=0;$menuIds=[];
            foreach($plan['items']as $item){
                $id=$item['menu_item_id'];
                if($item['action']==='already_imported'){$menuIds[$item['source_code']]=$id;continue;}
                if(!$id){$id=$this->db->insert('menu_items',['name'=>$item['name'],'category'=>$item['category'],'price'=>$item['price'],'is_unli'=>$item['is_unli'],'stock_tracked'=>$item['stock_tracked']]);$created++;}else $linked++;
                $path=[$item['category']];if(!empty($item['menu_group']))$path[]=$item['menu_group'];$path[]=$item['subcategory'];
                $unli=(int)$item['is_unli'];$wings=(int)($item['wing_pieces']??0);
                $this->db->insert('menu_item_profiles',['menu_item_id'=>$id,'source_code'=>$item['source_code'],'category_id'=>$this->category($path),'serving'=>$item['serving'],'temperature'=>$item['temperature'],
                    'flavor_family'=>($item['flavor_family']??null)==='wings'?'wing':($item['flavor_family']??null),'max_flavors'=>!empty($item['flavor_family'])?1:0,'wing_pieces'=>$wings,'chicken_pieces'=>(int)($item['chicken_pieces']??0),
                    'student_rate'=>(int)($item['student_rate']??false),'includes_rice'=>$unli,'includes_drinks'=>$unli,'includes_fries'=>(int)($item['includes_fries']??false),
                    'recipe_status'=>'pending','recipe_notes'=>'Inventory use is recorded separately from menu sales and refills.',
                    'source_note'=>$item['source_note']??'' ]);
                $menuIds[$item['source_code']]=(int)$id;
            }
            // Pair the exact source regular/student packages, without guessing unrelated prices.
            foreach($plan['items']as $item)if(!empty($item['student_rate'])){
                $regular=null;foreach($plan['items']as $other)if($other['is_unli']&&!($other['student_rate']??false)&&(bool)($other['includes_fries']??false)===(bool)($item['includes_fries']??false)){$regular=$menuIds[$other['source_code']];break;}
                Problem::require($regular!==null,'REGULAR_RATE_REQUIRED','The supplied student package has no matching regular rate.');
                $p=$this->db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$menuIds[$item['source_code']]]);
                if($p['regular_menu_item_id']===null)$this->db->update('menu_item_profiles',(int)$p['id'],['regular_menu_item_id'=>$regular]);
            }
            foreach($plan['flavors']as $f){
                if($f['action']==='already_imported')continue;
                $id=$f['flavor_id']??$this->db->insert('flavors',['name'=>$f['storage_name'],'spice_level'=>$f['family']==='heat'?(int)substr($f['name'],3):0]);
                $old=$this->db->one('SELECT * FROM flavor_profiles WHERE flavor_id=?',[$id]);
                $values=['family'=>$f['family'],'display_name'=>$f['name'],'source_code'=>$f['source_code'],'recipe_notes'=>'Inventory use is recorded separately.'];
                if($old)$this->db->update('flavor_profiles',(int)$old['id'],$values);else $this->db->insert('flavor_profiles',['flavor_id'=>$id,...$values]);
            }
            foreach(['rice','drinks','fries']as $kind)if(!$this->db->one('SELECT id FROM service_portions WHERE service_kind=?',[$kind]))$this->db->insert('service_portions',['service_kind'=>$kind,'portion_label'=>['rice'=>'Rice portion','drinks'=>'Drink serving','fries'=>'Fries portion'][$kind],'status'=>'confirmed','recipe_notes'=>'Serving label only. Actual inventory use is recorded separately.']);
            foreach($plan['archive_items']as $r)if($r['status']!=='unavailable')$this->db->update('menu_items',$r['id'],['status'=>'unavailable','record_version'=>$r['record_version']+1]);
            $summary=['source_items'=>count($plan['items']),'created'=>$created,'linked'=>$linked,'archived_menu_ids'=>$request['archive_menu_ids'],'wing_inventory_id'=>$inventory,'flavor_choices'=>count($plan['flavors']),'inventory_mode'=>'manual','recipe_coverage'=>'Historical recipes are retained. Actual stock use is recorded independently.'];
            $id=$this->db->insert('catalog_imports',['source_key'=>self::SOURCE_KEY,'source_hash'=>$plan['source_hash'],'plan_hash'=>$hash,'applied_by'=>$actor['id'],'applied_at'=>$this->clock->now(),'summary_json'=>Crypto::canonical($summary)]);
            $this->audit->record((int)$actor['id'],'catalog.imported','catalog-import:'.$id,$summary);
            return ['id'=>$id,'replayed'=>false,'summary'=>$summary,'message'=>'Reviewed menu imported. Existing history is preserved; only explicitly selected legacy menu rows were made unavailable.'];
        });
    }
}
