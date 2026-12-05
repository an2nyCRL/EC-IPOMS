<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Crypto,Input,Problem};

/** Validated sale options and immutable-at-payment catalog/pricing snapshots. */
final class MenuOptions {
    public static function categoryPath(Database $db,int $id,bool $requireActive=false):array {
        $path=[];$seen=[];
        while($id){
            Problem::require(!isset($seen[$id])&&count($seen)<12,'CATEGORY','The category hierarchy is invalid.',409);
            $seen[$id]=true;$row=$db->record('menu_categories',$id);
            if($requireActive)Problem::require($row['status']==='active','UNAVAILABLE','An item category is inactive.');
            array_unshift($path,$row['name']);$id=(int)($row['parent_id']??0);
        }
        return $path;
    }
    public static function flavor(Database $db,int $id,string $requiredFamily):array {
        $f=$db->record('flavors',$id);
        $p=$db->one('SELECT * FROM flavor_profiles WHERE flavor_id=?',[$id]);
        // Preserved, unclassified legacy flavors remain wing choices only.
        $family=$p['family']??'wing';
        $allowed=$requiredFamily==='wing'?['wing','heat']:['fries'];
        Problem::require(in_array($family,$allowed,true),'FLAVOR_FAMILY','Choose a flavor from the correct food family.');
        Problem::require($f['status']==='available','UNAVAILABLE','A selected flavor is unavailable.');
        return [...$f,'name'=>!empty($p['display_name'])?$p['display_name']:$f['name'],'family'=>$family];
    }
    /** $options carries flavor choice and the staff's student-evidence confirmation only. */
    public static function quote(Database $db,array $menu,array $options=[]):array {
        Input::exactKeys($options,['flavor_id','student_verified']);
        $p=$db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$menu['id']]);
        $out=['menu_item_id'=>(int)$menu['id'],'name'=>$menu['name'],'category_id'=>$p?(int)$p['category_id']:null,'category_path'=>$p?self::categoryPath($db,(int)$p['category_id'],true):[$menu['category']],
            'serving'=>$p['serving']??'unspecified','temperature'=>$p['temperature']??'unspecified','flavor_family'=>$p['flavor_family']??null,'wing_pieces'=>(int)($p['wing_pieces']??0),'chicken_pieces'=>(int)($p['chicken_pieces']??0),
            'student_rate'=>(int)($p['student_rate']??0),'regular_menu_item_id'=>empty($p['regular_menu_item_id'])?null:(int)$p['regular_menu_item_id'],'regular_unit_price'=>(int)$menu['price'],
            'includes_rice'=>(int)($p['includes_rice']??0),'includes_drinks'=>(int)($p['includes_drinks']??0),'includes_fries'=>(int)($p['includes_fries']??0),
            'inventory_mode'=>'manual','recipe_status'=>'manual','recipe_notes'=>'Actual ingredient use is recorded separately in Inventory.',
            'source_note'=>$p['source_note']??'','flavor_id'=>null,'flavor_name'=>null,'option_label'=>'','selected_options'=>[],'legacy'=>$p===null,'base_unit_price'=>(int)$menu['price']];
        if($out['student_rate']){
            Problem::require(($options['student_verified']??false)===true,'STUDENT_VERIFICATION','Confirm current student evidence for every participant on this student-rate line. Do not retain an ID image.');
            Problem::require($out['regular_menu_item_id']!==null,'REGULAR_RATE_REQUIRED','Pair the student package with its matching regular package before sale.',409);
            $regular=$db->record('menu_items',$out['regular_menu_item_id']);
            $rp=$db->one('SELECT * FROM menu_item_profiles WHERE menu_item_id=?',[$regular['id']]);
            Problem::require($rp&&(int)$regular['is_unli']===(int)$menu['is_unli']&&!(int)$rp['student_rate']&&(int)$rp['includes_fries']===$out['includes_fries']&&(int)$rp['includes_rice']===$out['includes_rice']&&(int)$rp['includes_drinks']===$out['includes_drinks'],'REGULAR_RATE_REQUIRED','The regular-rate pairing does not match this package.',409);
            $out['regular_unit_price']=(int)$regular['price'];
        }
        if($out['flavor_family']!==null){
            Problem::require(!empty($options['flavor_id']),'FLAVOR_REQUIRED','Choose the flavor for this order line.');
            $flavor=self::flavor($db,Input::id($options['flavor_id']),$out['flavor_family']);
            $out['flavor_id']=(int)$flavor['id'];$out['flavor_name']=$flavor['name'];$out['option_label']=$flavor['name'];
            $out['selected_options']=['flavor_id'=>(int)$flavor['id']];
        }else Problem::require(empty($options['flavor_id']),'OPTIONS','This item does not accept a flavor option.');
        $out['student_verified']=$out['student_rate']===1;
        if($out['student_verified'])$out['selected_options']['student_verified']=true;
        return $out;
    }
    public static function lineKey(int $menuId,array $snapshot):string {
        return $menuId.':'.hash('sha256',Crypto::canonical($snapshot['selected_options']??[]));
    }
    /** Pending orders may be intentionally repriced/edited; paid snapshots are immutable. */
    public static function store(Database $db,int $orderItemId,array $snapshot):void {
        Problem::require($db->inTransaction(),'TRANSACTION','Option snapshots require a transaction.',500);
        $line=$db->record('order_items',$orderItemId);
        $order=$db->record('customer_orders',(int)$line['order_id']);
        Problem::require($order['status']==='pending','ORDER_STATE','A paid order option snapshot cannot change.',409);
        $row=['order_item_id'=>$orderItemId,'student_rate'=>(int)($snapshot['student_rate']??0),'regular_menu_item_id'=>$snapshot['regular_menu_item_id']??null,'regular_unit_price'=>(int)($snapshot['regular_unit_price']??$line['unit_price']),
            'includes_rice'=>(int)($snapshot['includes_rice']??0),'includes_drinks'=>(int)($snapshot['includes_drinks']??0),'includes_fries'=>(int)($snapshot['includes_fries']??0),'flavor_id'=>$snapshot['flavor_id']??null,
            'option_label'=>(string)($snapshot['option_label']??''),'option_snapshot'=>Crypto::canonical($snapshot)];
        $old=$db->one('SELECT id FROM order_item_profiles WHERE order_item_id=?',[$orderItemId]);
        if($old)$db->update('order_item_profiles',(int)$old['id'],$row);else $db->insert('order_item_profiles',$row);
    }
    public static function snapshot(Database $db,int $orderItemId):array {
        $p=$db->one('SELECT * FROM order_item_profiles WHERE order_item_id=?',[$orderItemId]);
        if($p){
            $out=json_decode($p['option_snapshot'],true,512,JSON_THROW_ON_ERROR);
            return [...$out,'student_rate'=>(int)$p['student_rate'],'regular_menu_item_id'=>$p['regular_menu_item_id']===null?null:(int)$p['regular_menu_item_id'],'regular_unit_price'=>(int)$p['regular_unit_price'],
                'includes_rice'=>(int)$p['includes_rice'],'includes_drinks'=>(int)$p['includes_drinks'],'includes_fries'=>(int)$p['includes_fries'],'flavor_id'=>$p['flavor_id']===null?null:(int)$p['flavor_id'],'option_label'=>$p['option_label']];
        }
        $line=$db->record('order_items',$orderItemId);
        return ['menu_item_id'=>(int)$line['menu_item_id'],'name'=>$line['name'],'student_rate'=>0,'regular_menu_item_id'=>null,'regular_unit_price'=>(int)$line['unit_price'],'base_unit_price'=>(int)$line['unit_price'],
            'includes_rice'=>0,'includes_drinks'=>0,'includes_fries'=>0,'flavor_id'=>null,'option_label'=>'','selected_options'=>[],'legacy'=>true,'recipe_status'=>'pending','recipe_notes'=>'Preserved legacy line; no unrecorded side entitlement or ingredient ratio is inferred.'];
    }
    public static function removeForPendingOrder(Database $db,int $orderId):void {
        $order=$db->record('customer_orders',$orderId);
        Problem::require($order['status']==='pending','ORDER_STATE','Only pending option snapshots may be replaced.',409);
        $db->run('DELETE FROM order_item_profiles WHERE order_item_id IN (SELECT id FROM order_items WHERE order_id=?)',[$orderId]);
    }
}
