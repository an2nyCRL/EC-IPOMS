<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Decimal,Input,Problem,Audit};
use Eclissi\Security\{Gate,Governance};
final class Catalog{
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Governance $governance,private Audit $audit){
    }
    public function menu(array $actor):array {
        $u=$this->gate->check($actor,['cashier','lead','administrator','owner'],false,false,true);
        $admin=(int)$u['is_owner']===1;
        $items=$this->db->rows("SELECT m.*,COALESCE(n.reason,'') AS availability_reason FROM menu_items m LEFT JOIN menu_availability_notes n ON n.menu_item_id=m.id ORDER BY m.category,m.name,m.id");
        $profiles=[];foreach($this->db->rows('SELECT * FROM menu_item_profiles ORDER BY id')as $p)$profiles[(int)$p['menu_item_id']]=$p;
        $categories=$this->db->rows('SELECT * FROM menu_categories ORDER BY sort_order,name,id');
        $byCategory=[];foreach($categories as $c)$byCategory[(int)$c['id']]=$c;
        $prices=[];foreach($items as $i)$prices[(int)$i['id']]=(int)$i['price'];
        $filters=['sections'=>[],'groups'=>[],'categories'=>[],'servings'=>[],'temperatures'=>[]];
        foreach($items as &$item){
            $p=$profiles[(int)$item['id']]??null;$path=[];$categoryActive=true;
            if($p){$id=(int)$p['category_id'];$seen=[];while($id){
                Problem::require(isset($byCategory[$id])&&!isset($seen[$id])&&count($seen)<12,'CATEGORY','The category hierarchy needs review.',409);
                $seen[$id]=true;$c=$byCategory[$id];array_unshift($path,$c['name']);$categoryActive=$categoryActive&&$c['status']==='active';$id=(int)($c['parent_id']??0);
            }}else $path=[$item['category']];
            $item['category_path']=$path;$item['section']=$path[0]??$item['category'];
            $item['subcategory']=count($path)>1?end($path):'';$item['menu_group']=count($path)>2?$path[1]:'';
            foreach(['category_id','serving','temperature','flavor_family','max_flavors','wing_pieces','chicken_pieces','student_rate','regular_menu_item_id','includes_rice','includes_drinks','includes_fries','recipe_status','recipe_notes','source_note']as $key)$item[$key]=$p[$key]??match($key){'serving','temperature'=>'unspecified','recipe_status'=>(int)$item['stock_tracked']?'partial':'pending','recipe_notes'=>'Ingredient usage has not been configured.',default=>null};
            $item['regular_price']=$p&&$p['regular_menu_item_id']?($prices[(int)$p['regular_menu_item_id']]??$item['price']):$item['price'];
            $item['legacy']=$p===null;$item['available_for_sale']=$item['status']==='available'&&$categoryActive;
            $item['tracking_status']='manual';
            $item['recipe_status']='manual';$item['recipe_notes']='Actual ingredient use is recorded separately in Inventory.';
            if($item['available_for_sale']){
                $section=$item['section'];$filters['sections'][$section]=true;
                foreach(['groups'=>'menu_group','categories'=>'subcategory','servings'=>'serving','temperatures'=>'temperature']as $type=>$key){
                    $value=(string)$item[$key];if($value!==''&&$value!=='unspecified')$filters[$type][$section][$value]=true;
                }
            }
        }unset($item);
        $items=MenuPresentation::decorate($this->db,$items);
        $filters['sections']=array_keys($filters['sections']);
        foreach(['groups','categories','servings','temperatures']as $type)foreach($filters['sections']as $section)$filters[$type][$section]=array_keys($filters[$type][$section]??[]);
        $tables=$this->db->rows('SELECT t.*, (SELECT id FROM table_visits v WHERE v.active_table_id=t.id) AS visit_id, (SELECT COUNT(*) FROM dining_sessions s WHERE s.table_id=t.id AND s.released_at IS NULL) AS active_session_count FROM dining_tables t ORDER BY table_number');
        foreach($tables as &$table)$table['table_session_count']=(int)$table['active_session_count'];unset($table);
        return ['inventory_mode'=>'manual','items'=>$items,'categories'=>$categories,'filter_options'=>$filters,'flavor_groups'=>['wing'=>'Wing flavors','heat'=>'Extreme heat','fries'=>'Fries flavors'],'serving_options'=>['solo','pitcher','group','unspecified'],'temperature_options'=>['hot','cold','unspecified'],
            'service_portions'=>$this->portionDefinitions(),'menu_import_applied'=>$this->db->one('SELECT id FROM catalog_imports WHERE source_key=?',[CatalogImport::SOURCE_KEY])!==null||count(array_filter($profiles,static fn($p)=>!empty($p['source_code'])))>=count(CatalogImport::source()['items']),
            'discounts'=>$this->db->rows("SELECT * FROM discounts WHERE status='active' ORDER BY name"),'tables'=>$tables,'mappings'=>[]];
    }
    public function flavors(array $actor):array{
        $this->gate->check($actor,['cashier','administrator','lead','kitchen','owner'],false,false,true);
        return $this->db->rows("SELECT f.*,COALESCE(NULLIF(p.display_name,''),f.name) AS name,COALESCE(p.family,'wing') AS family,p.recipe_notes FROM flavors f LEFT JOIN flavor_profiles p ON p.flavor_id=f.id ORDER BY family,name,f.id");
    }
    public function flavor(array $actor,array $data):array{
        $actor=$this->gate->check($actor,['owner','lead'],true,false,true);
        return $this->db->transaction(function()use($actor,$data){
            $actor=$this->gate->check($actor,['owner','lead'],true,true,true);
            $id=empty($data['id'])?0:Input::id($data['id']);
            if((int)$actor['is_owner']===0)Input::exactKeys($data,['id','version','status']);
            if((int)$actor['is_owner']===1&&(isset($data['name'])||isset($data['spice_level'])))$this->gate->owner($actor,true);
            if(!$id){
                $this->gate->owner($actor,true);
                $id=$this->db->insert('flavors',['name'=>Input::text($data['name']??'',100),'spice_level'=>Input::integer($data['spice_level']??0,0,10)]);
                $this->db->insert('flavor_profiles',['flavor_id'=>$id,'family'=>Input::choice($data['family']??'wing',['wing','heat','fries']),'display_name'=>Input::text($data['name']??'',100),'recipe_notes'=>'Recipe quantities require business confirmation.']);
            }
            else{
                $r=$this->db->record('flavors',$id,true);
                Input::version($r,$data['version']??0);
                $this->db->update('flavors',$id,['name'=>Input::text($data['name']??$r['name'],100),'spice_level'=>Input::integer($data['spice_level']??$r['spice_level'],0,10),'status'=>Input::choice($data['status']??$r['status'],['available','unavailable']),'record_version'=>(int)$r['record_version']+1]);
                if((int)$actor['is_owner']===1&&(isset($data['name'])||isset($data['family']))){
                    $this->gate->owner($actor,true);$p=$this->db->one('SELECT * FROM flavor_profiles WHERE flavor_id=?',[$id]);
                    $family=Input::choice($data['family']??($p['family']??'wing'),['wing','heat','fries']);
                    if($p&&$family!==$p['family'])Problem::require(!$this->db->one('SELECT id FROM initial_batch_flavors WHERE flavor_id=? LIMIT 1',[$id])&&!$this->db->one('SELECT id FROM refill_flavors WHERE flavor_id=? LIMIT 1',[$id])&&!$this->db->one('SELECT id FROM order_item_profiles WHERE flavor_id=? LIMIT 1',[$id])&&!$this->db->one('SELECT id FROM refill_service_details WHERE flavor_id=? LIMIT 1',[$id]),'FLAVOR_IN_USE','Create a new flavor instead of changing the family of a used flavor.');
                    $values=['family'=>$family,'display_name'=>Input::text($data['name']??($p['display_name']??$r['name']),100)];
                    if($p)$this->db->update('flavor_profiles',(int)$p['id'],$values);else $this->db->insert('flavor_profiles',['flavor_id'=>$id,...$values]);
                }
            }
            $this->audit->record((int)$actor['id'],'flavor.saved','flavor:'.$id);
            return ['id'=>$id];
        });
    }
    public function table(array $actor,array $data):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $num=Input::integer($data['table_number']??0,1,9999);
        return $this->db->transaction(function()use($actor,$num,$data){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $id=empty($data['id'])?0:Input::id($data['id']);
            if($id){
                $r=$this->db->record('dining_tables',$id,true);
                Input::version($r,$data['version']??0);
                Problem::require(!$this->db->lock('SELECT id FROM table_visits WHERE active_table_id=?',[$id]),'TABLE_OCCUPIED','Release the current table visit before changing this table.');
                Problem::require(!$this->db->lock('SELECT id FROM dining_sessions WHERE table_id=? AND released_at IS NULL ORDER BY id LIMIT 1',[$id]),'TABLE_OCCUPIED','A table with an unreleased group cannot be changed.');
                $status=Input::choice($data['status']??'available',['available','inactive']);
                $this->db->update('dining_tables',$id,['table_number'=>$num,'status'=>$status,'record_version'=>(int)$r['record_version']+1]);
            }
            else $id=$this->db->insert('dining_tables',['table_number'=>$num]);
            $this->audit->record((int)$actor['id'],'table.saved','table:'.$id);
            return ['id'=>$id];
        });
    }
    public function saveApproved(array $actor,array $data):array{
        $this->gate->check($actor,['administrator','owner'],true);
        $kind=Input::choice($data['kind']??'',['menu','discount','mapping']);
        Problem::require($kind!=='mapping','MANUAL_INVENTORY','Historical stock mappings are retained. Record actual ingredient use in Inventory.',409);
        $id=Input::integer($data['id']??0,0);
        $version=Input::integer($data['version']??0,0);
        $v=$data['values']??[];
        Problem::require(is_array($v),'INPUT','Invalid catalog data.');
        return $this->db->transaction(function()use($actor,$data,$kind,$id,$version,$v){
            $this->gate->check($actor,['administrator','owner'],true,true);
            $approval=$this->governance->consume($actor,Input::id($data['approval_id']??0),'catalog.'.$kind,$id,$version,$v);
            $table=match($kind){
                'menu'=>'menu_items','discount'=>'discounts','mapping'=>'stock_mappings'
            }
            ;
            if($id){
                $old=$this->db->record($table,$id,true);
                Input::version($old,$version);
            }
            if($kind==='menu'){
                $r=['name'=>Input::text($v['name']??'',100),'category'=>Input::text($v['category']??'',50),'price'=>Decimal::parse($v['price']??''),'is_unli'=>Input::integer($v['is_unli']??0,0,1),'stock_tracked'=>0,'status'=>Input::choice($v['status']??'available',['available','unavailable'])];
                Problem::require(!($r['is_unli']&&$r['stock_tracked']),'MENU','An Unli cover charge cannot also deduct regular-sale stock.');
            }
            elseif($kind==='discount'){
                $type=Input::choice($v['kind']??'',['senior','pwd','percentage','fixed']);
                $value=in_array($type,['senior','pwd'],true)?2000:($type==='percentage'?Input::integer($v['value']??0,0,10000):Decimal::parse($v['value']??''));
                $r=['name'=>Input::text($v['name']??'',100),'kind'=>$type,'value'=>$value,'requires_validation'=>in_array($type,['senior','pwd'],true)?1:0,'status'=>Input::choice($v['status']??'active',['active','inactive'])];
            }
            else{
                $source=Input::choice($v['source']??'',['menu','flavor']);
                $sourceId=Input::id($v['source_id']??0);
                $qty=Decimal::parse($v['quantity_per_unit']??'',4);
                Problem::require($qty>0,'STOCK','Conversion must be positive.');
                $r=['menu_item_id'=>$source==='menu'?$sourceId:null,'flavor_id'=>$source==='flavor'?$sourceId:null,'inventory_id'=>Input::id($v['inventory_id']??0),'quantity_per_unit'=>$qty,'status'=>Input::choice($v['status']??'active',['active','inactive'])];
                $inventory=$this->db->record('inventory_items',(int)$r['inventory_id'],true);
                Problem::require($inventory['status']==='active','INVENTORY','Use an active ingredient for a stock mapping.');
                Inventory::validateUnitQuantity($inventory,$qty);
                if($source==='menu'){
                    $menu=$this->db->record('menu_items',$sourceId);
                    Problem::require(!(int)$menu['is_unli'],'RECIPE','Map Unli consumption to flavors, not the cover charge.');
                }
                else $this->db->record('flavors',$sourceId);
            }
            if($id){
                $r['record_version']=$version+1;
                $this->db->update($table,$id,$r);
            }
            else $id=$this->db->insert($table,$r);
            if($kind==='menu'){$this->saveMenuProfile($id,$v,$r);if($r['status']==='available')$this->clearAvailabilityNote($id,$actor);}
            $this->audit->record((int)$actor['id'],'catalog.'.$kind,'catalog:'.$id,['approval_id'=>$approval['id']]);
            return ['id'=>$id];
        });
    }
    public function importPreview(array $actor,array $data=[]):array {return (new CatalogImport($this->db,$this->clock,$this->gate,$this->audit))->preview($actor,$data);}
    public function importApply(array $actor,array $data):array {return (new CatalogImport($this->db,$this->clock,$this->gate,$this->audit))->apply($actor,$data);}
    /** Ordinary menu maintenance belongs to the owner; no second-person proposal is needed. */
    public function saveMenu(array $actor,array $data):array {
        $this->gate->owner($actor,true);
        Input::exactKeys($data,['description','size_label','id','version','name','price','section','category','menu_group','serving','temperature','status','is_unli','flavor_family','wing_pieces','chicken_pieces','student_rate','regular_menu_item_id','includes_rice','includes_drinks','includes_fries']);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->owner($actor,true,true);
            $this->db->lock('SELECT id FROM system_state WHERE id=1');
            $id=Input::integer($data['id']??0,0);$old=$id?$this->db->record('menu_items',$id,true):null;
            if($old)Input::version($old,$data['version']??0);
            $profile=$old?$this->db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$id]):null;
            $oldPath=$profile?MenuOptions::categoryPath($this->db,(int)$profile['category_id']):[];
            $section=Input::choice($data['section']??($oldPath[0]??'Food'),['Food','Drinks']);
            $category=Input::text($data['category']??($oldPath?end($oldPath):($section==='Food'?'Other Food':'Other Drinks')),100);
            Problem::require(!in_array($category,['Food','Drinks'],true),'CATEGORY','Enter a menu category such as Rice Bowl Meals or Coffee.');
            $group=Input::text($data['menu_group']??(count($oldPath)>2?$oldPath[1]:''),100,false);
            Problem::require($section==='Food'||$group==='','CATEGORY','Drink categories do not use a food-meal group.');
            $flag=static fn($value)=>Input::integer(is_bool($value)?(int)$value:$value,0,1);
            $unli=$flag($data['is_unli']??($old['is_unli']??0));
            Problem::require(!$unli||$section==='Food','PACKAGE','Unli packages belong to Food.');
            $serving=Input::choice($data['serving']??($profile['serving']??($unli?'solo':'unspecified')),$section==='Food'?['solo','group','unspecified']:['solo','pitcher','unspecified']);
            $temperature=Input::choice($data['temperature']??($profile['temperature']??'unspecified'),$section==='Food'?['unspecified']:['hot','cold','unspecified']);
            $familyValue=array_key_exists('flavor_family',$data)?$data['flavor_family']:($profile['flavor_family']??null);
            $family=empty($familyValue)?null:Input::choice($familyValue,['wing','fries']);
            Problem::require($family===null||($section==='Food'&&!$unli),'FLAVOR_FAMILY','Food flavors apply to ordinary food items; choose Unli flavors during service.');
            $values=['category_id'=>0,'serving'=>$serving,'temperature'=>$temperature,'flavor_family'=>$family,'max_flavors'=>$family?1:0,
                'wing_pieces'=>Input::integer($data['wing_pieces']??($profile['wing_pieces']??0),0,1000),'chicken_pieces'=>Input::integer($data['chicken_pieces']??($profile['chicken_pieces']??0),0,1000),
                'student_rate'=>$flag($data['student_rate']??($profile['student_rate']??0)),
                'regular_menu_item_id'=>null];
            $regularValue=array_key_exists('regular_menu_item_id',$data)?$data['regular_menu_item_id']:($profile['regular_menu_item_id']??null);
            $values['regular_menu_item_id']=$values['student_rate']&&!empty($regularValue)?Input::id($regularValue):null;
            foreach(['includes_rice','includes_drinks','includes_fries']as $key)$values[$key]=$flag($data[$key]??($profile[$key]??($unli&&$key!=='includes_fries'?1:0)));
            Problem::require($unli||(!$values['student_rate']&&!$values['includes_rice']&&!$values['includes_drinks']&&!$values['includes_fries']),'PACKAGE','Unli entitlements require an Unli package.');
            Problem::require(!$unli||($values['wing_pieces']===0&&$values['chicken_pieces']===0),'PACKAGE','Unli wing quantities are recorded when served, not sold as a fixed-piece box.');
            Problem::require($family!=='wing'||$values['wing_pieces']>0,'WING_RECIPE','Enter the number of wing pieces included in this item.');
            if($old){
                $structuralChanged=$unli!==(int)$old['is_unli'];
                foreach(['flavor_family','wing_pieces','chicken_pieces','student_rate','regular_menu_item_id','includes_rice','includes_drinks','includes_fries']as $key){
                    $prior=$profile[$key]??(in_array($key,['flavor_family','regular_menu_item_id'],true)?null:0);
                    if($key!=='flavor_family'&&$prior!==null)$prior=(int)$prior;
                    $structuralChanged=$structuralChanged||$values[$key]!==$prior;
                }
                if($structuralChanged)Problem::require(!$this->db->one('SELECT id FROM order_items WHERE menu_item_id=? LIMIT 1',[$id]),'MENU_IN_USE','Create a new item for a changed package or portion. This item already has order history.',409);
            }
            $row=['name'=>Input::text($data['name']??($old['name']??''),100),'category'=>$section,'price'=>Decimal::parse($data['price']??($old?Decimal::format((int)$old['price']):'')),
                'is_unli'=>$unli,'stock_tracked'=>0,'status'=>Input::choice($data['status']??($old['status']??'available'),['available','unavailable'])];
            if($values['student_rate']){
                Problem::require($values['regular_menu_item_id']!==null&&$values['regular_menu_item_id']!==$id,'REGULAR_RATE_REQUIRED','Select the matching regular package.');
                $regular=$this->db->record('menu_items',$values['regular_menu_item_id']);$rp=$this->db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$regular['id']]);
                Problem::require($rp&&(int)$regular['is_unli']===1&&!(int)$rp['student_rate']&&(int)$regular['price']>=$row['price'],'REGULAR_RATE_REQUIRED','Use a matching regular package whose price is at least the student price.');
                foreach(['includes_rice','includes_drinks','includes_fries']as $key)Problem::require((int)$rp[$key]===$values[$key],'REGULAR_RATE_REQUIRED','Student and regular packages must include the same items.');
            }
            if($id)foreach($this->db->rows('SELECT m.price,p.includes_rice,p.includes_drinks,p.includes_fries FROM menu_item_profiles p JOIN menu_items m ON m.id=p.menu_item_id WHERE p.regular_menu_item_id=?',[$id])as $paired){
                Problem::require($unli===1&&!$values['student_rate']&&$row['price']>=(int)$paired['price'],'REGULAR_RATE_REQUIRED','This regular package must continue to support its student rate.');
                foreach(['includes_rice','includes_drinks','includes_fries']as $key)Problem::require((int)$paired[$key]===$values[$key],'REGULAR_RATE_REQUIRED','Keep paired package inclusions consistent.');
            }
            $path=[$section];if($group!=='')$path[]=$group;$path[]=$category;$values['category_id']=$this->simpleCategory($path);
            if($old)$this->db->update('menu_items',$id,[...$row,'record_version'=>(int)$old['record_version']+1]);else $id=$this->db->insert('menu_items',$row);
            $this->saveMenuProfile($id,$values,$row);
            if(array_key_exists('description',$data)||array_key_exists('size_label',$data))MenuPresentation::save($this->db,$this->clock,$id,(int)$actor['id'],(string)($data['description']??''),(string)($data['size_label']??''));
            if($row['status']==='available')$this->clearAvailabilityNote($id,$actor);
            $this->audit->record((int)$actor['id'],'catalog.menu_saved','menu:'.$id,['created'=>$old===null,'name'=>$row['name'],'price'=>$row['price'],'section'=>$section]);
            return ['id'=>$id,'version'=>(int)$this->db->record('menu_items',$id)['record_version'],'message'=>'Menu item saved. Existing paid orders keep their original details.'];
        });
    }
    private function simpleCategory(array $path):int {
        $parent=null;
        foreach($path as $name){
            $matches=$parent===null?$this->db->rows('SELECT * FROM menu_categories WHERE parent_id IS NULL ORDER BY id'):$this->db->rows('SELECT * FROM menu_categories WHERE parent_id=? ORDER BY id',[$parent]);
            $found=null;foreach($matches as $row)if(mb_strtolower(trim($row['name']),'UTF-8')===mb_strtolower(trim($name),'UTF-8')){$found=$row;break;}
            if($found){Problem::require($found['status']==='active','CATEGORY','That category is inactive. Choose an active category.');$parent=(int)$found['id'];}
            else $parent=$this->db->insert('menu_categories',['parent_id'=>$parent,'code'=>'owner-'.\Eclissi\Core\Crypto::token(18),'name'=>$name]);
        }
        return $parent;
    }
    private function clearAvailabilityNote(int $id,array $actor):void {
        $note=$this->db->one('SELECT id,reason FROM menu_availability_notes WHERE menu_item_id=?',[$id]);
        if($note&&$note['reason']!=='')$this->db->update('menu_availability_notes',(int)$note['id'],['reason'=>'','changed_by'=>$actor['id'],'changed_at'=>$this->clock->now()]);
    }
    public function setAvailability(array $actor,array $data):array {
        $this->gate->check($actor,['owner','lead'],false,false,true);Input::exactKeys($data,['id','version','status','reason']);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->check($actor,['owner','lead'],false,true,true);$id=Input::id($data['id']??0);$old=$this->db->record('menu_items',$id,true);Input::version($old,$data['version']??0);
            $status=Input::choice($data['status']??'',['available','unavailable']);$p=$this->db->one('SELECT category_id FROM menu_item_profiles WHERE menu_item_id=?',[$id]);
            if($status==='available'&&$p)MenuOptions::categoryPath($this->db,(int)$p['category_id'],true);
            $reason=$status==='available'?'':Input::text($data['reason']??'',255,false);
            $this->db->update('menu_items',$id,['status'=>$status,'record_version'=>(int)$old['record_version']+1]);
            $note=$this->db->one('SELECT id FROM menu_availability_notes WHERE menu_item_id=?',[$id]);
            $values=['reason'=>$reason,'changed_by'=>$actor['id'],'changed_at'=>$this->clock->now()];
            if($note)$this->db->update('menu_availability_notes',(int)$note['id'],$values);else $this->db->insert('menu_availability_notes',['menu_item_id'=>$id,...$values]);
            $this->audit->record((int)$actor['id'],'catalog.availability_changed','menu:'.$id,['status'=>$status,'reason'=>$reason]);return ['id'=>$id,'version'=>(int)$old['record_version']+1,'status'=>$status,'availability_reason'=>$reason];
        });
    }
    /** Retired recipe editor; stored historical mappings remain read-only. */
    public function saveRecipe(array $actor,array $data):array {
        $this->gate->owner($actor,true);
        throw new Problem('MANUAL_INVENTORY','Inventory is recorded separately. Historical ingredient recipes remain stored but cannot control availability or stock deduction.',409);
    }

    public function saveFlavorRecipe(array $actor,array $data):array {
        $this->gate->owner($actor,true);
        throw new Problem('MANUAL_INVENTORY','Inventory is recorded separately. Historical ingredient recipes remain stored but cannot control availability or stock deduction.',409);
    }

    public function category(array $actor,array $data):array {
        $actor=$this->gate->owner($actor,true);Input::exactKeys($data,['id','version','parent_id','name','status','sort_order']);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->owner($actor,true,true);$id=empty($data['id'])?0:Input::id($data['id']);$old=$id?$this->db->record('menu_categories',$id,true):null;
            if($old)Input::version($old,$data['version']??0);
            $parent=empty($data['parent_id'])?null:Input::id($data['parent_id']);$seen=[];$cursor=$parent;
            while($cursor){Problem::require($cursor!==$id&&!isset($seen[$cursor])&&count($seen)<11,'CATEGORY','A category cannot contain itself or an ancestor.');$seen[$cursor]=true;$p=$this->db->record('menu_categories',$cursor,true);Problem::require($p['status']==='active','CATEGORY','Select an active parent category.');$cursor=$p['parent_id']===null?null:(int)$p['parent_id'];}
            $status=Input::choice($data['status']??($old['status']??'active'),['active','inactive']);
            if($id&&$status==='inactive'){
                foreach($this->db->rows("SELECT p.category_id FROM menu_item_profiles p JOIN menu_items m ON m.id=p.menu_item_id WHERE m.status='available'")as $p){$cursor=(int)$p['category_id'];$visited=[];while($cursor&&!isset($visited[$cursor])){Problem::require($cursor!==$id,'CATEGORY_IN_USE','Make its menu items unavailable before deactivating this category.');$visited[$cursor]=true;$c=$this->db->record('menu_categories',$cursor);$cursor=(int)($c['parent_id']??0);}}
            }
            $values=['parent_id'=>$parent,'name'=>Input::text($data['name']??($old['name']??''),100),'status'=>$status,'sort_order'=>Input::integer($data['sort_order']??($old['sort_order']??0),0,10000)];
            if($old)$this->db->update('menu_categories',$id,[...$values,'record_version'=>(int)$old['record_version']+1]);else $id=$this->db->insert('menu_categories',['code'=>'owner-'.\Eclissi\Core\Crypto::token(18),...$values]);
            $this->audit->record((int)$actor['id'],'menu-category.saved','menu-category:'.$id);return ['id'=>$id];
        });
    }
    private function saveMenuProfile(int $id,array $values,array $menu):void {
        $old=$this->db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$id]);
        if(!$old&&!isset($values['category_id']))return;
        $category=Input::id($values['category_id']??$old['category_id']);MenuOptions::categoryPath($this->db,$category,true);
        $family=array_key_exists('flavor_family',$values)?$values['flavor_family']:($old['flavor_family']??null);
        $regular=array_key_exists('regular_menu_item_id',$values)?$values['regular_menu_item_id']:($old['regular_menu_item_id']??null);
        $row=['category_id'=>$category,'serving'=>Input::choice($values['serving']??($old['serving']??'unspecified'),['solo','group','pitcher','unspecified']),'temperature'=>Input::choice($values['temperature']??($old['temperature']??'unspecified'),['hot','cold','unspecified']),
            'flavor_family'=>empty($family)?null:Input::choice($family,['wing','fries']),
            'max_flavors'=>Input::integer($values['max_flavors']??($old['max_flavors']??0),0,1),'wing_pieces'=>Input::integer($values['wing_pieces']??($old['wing_pieces']??0),0,1000),'chicken_pieces'=>Input::integer($values['chicken_pieces']??($old['chicken_pieces']??0),0,1000),
            'student_rate'=>Input::integer($values['student_rate']??($old['student_rate']??0),0,1),'regular_menu_item_id'=>empty($regular)?null:Input::id($regular),
            'recipe_status'=>Input::choice($values['recipe_status']??($old['recipe_status']??'pending'),['pending','partial','confirmed']),'recipe_notes'=>Input::text($values['recipe_notes']??($old['recipe_notes']??''),500,false),'source_note'=>Input::text($values['source_note']??($old['source_note']??''),500,false)];
        foreach(['includes_rice','includes_drinks','includes_fries']as $key)$row[$key]=Input::integer($values[$key]??($old[$key]??0),0,1);
        Problem::require((int)$menu['is_unli']===1||(!$row['student_rate']&&!$row['includes_rice']&&!$row['includes_drinks']&&!$row['includes_fries']),'PACKAGE','Side entitlements and student package rates require an Unli item.');
        Problem::require(!$row['student_rate']||($row['regular_menu_item_id']!==null&&$row['regular_menu_item_id']!==$id),'REGULAR_RATE_REQUIRED','Pair the student item with a separate matching regular item.');
        if($row['regular_menu_item_id'])$this->db->record('menu_items',$row['regular_menu_item_id']);
        // Retained recipe metadata cannot block current menu edits.
        if($old)$this->db->update('menu_item_profiles',(int)$old['id'],$row);else $this->db->insert('menu_item_profiles',['menu_item_id'=>$id,...$row]);
    }
    private function portionDefinitions():array {
        $rows=$this->db->rows('SELECT * FROM service_portions ORDER BY service_kind');
        foreach($rows as &$r){$r['inventory_mode']='manual';$r['recipe']=[];}unset($r);
        return $rows;
    }
    /** Serving-label settings; historical recipes, served snapshots and stock remain unchanged. */
    public function savePortion(array $actor,array $data):array {
        $this->gate->owner($actor,true);Input::exactKeys($data,['id','version','service_kind','portion_label','recipe_notes','status','recipe']);
        Problem::require(empty($data['recipe']),'MANUAL_INVENTORY','Refill labels are separate from inventory. Record actual ingredient use in Inventory; historical recipes are retained.',409);
        return $this->db->transaction(function()use($actor,$data){
            $this->gate->owner($actor,true,true);
            $id=Input::integer($data['id']??0,0);$old=$id?$this->db->record('service_portions',$id,true):null;
            if($old)Input::version($old,$data['version']??0);
            $kind=Input::choice($data['service_kind']??($old['service_kind']??''),['rice','drinks','fries']);
            Problem::require(!$old||$old['service_kind']===$kind,'PORTION','A portion kind cannot be changed.');
            if(!$old)Problem::require(!$this->db->one('SELECT id FROM service_portions WHERE service_kind=?',[$kind]),'PORTION_EXISTS','Reload and edit the existing portion.',409);
            $status=Input::choice($data['status']??($old['status']??'confirmed'),['pending','confirmed','inactive']);
            $label=Input::text($data['portion_label']??($old['portion_label']??''),100,$status!=='inactive');
            $values=['portion_label'=>$label,'status'=>$status,'recipe_notes'=>Input::text($data['recipe_notes']??($old['recipe_notes']??''),500,false)];
            if($old)$this->db->update('service_portions',$id,[...$values,'record_version'=>(int)$old['record_version']+1]);
            else $id=$this->db->insert('service_portions',['service_kind'=>$kind,...$values]);
            $version=$old?(int)$old['record_version']+1:1;
            $this->audit->record((int)$actor['id'],'catalog.portion_saved','service-portion:'.$id,['service_kind'=>$kind,'status'=>$status,'portion_label'=>$label,'inventory_mode'=>'manual']);
            return ['id'=>$id,'version'=>$version,'status'=>$status,'message'=>'Refill serving label saved. Ingredient stock is recorded separately; previous servings and recipe records are unchanged.'];
        });
    }

    public function savePortionApproved(array $actor,array $data):array {
        $this->gate->owner($actor,true);
        throw new Problem('MANUAL_INVENTORY','Use the refill serving-label editor. Stock recipes are historical; record actual use or waste in Inventory.',409);
    }

}
