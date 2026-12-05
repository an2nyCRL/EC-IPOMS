<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Input};

/** Editable suggested descriptions/sizes; prices and historical receipts stay unchanged. */
final class MenuPresentation {
    public static function decorate(Database $db,array $items):array {
        $saved=array_column($db->rows('SELECT * FROM menu_presentations'),null,'menu_item_id');
        foreach($items as &$m){
            $defaults=self::suggest($m);$p=$saved[$m['id']]??$defaults;
            $m['description']=$p['description'];$m['size_label']=$p['size_label'];
        }unset($m);return $items;
    }
    public static function save(Database $db,Clock $clock,int $id,int $actor,string $description,string $size):void {
        $values=['description'=>Input::text($description,300,false),'size_label'=>Input::text($size,40,false),'updated_by'=>$actor,'updated_at'=>$clock->now()];
        $old=$db->one('SELECT id FROM menu_presentations WHERE menu_item_id=?',[$id]);
        if($old)$db->update('menu_presentations',(int)$old['id'],$values);else $db->insert('menu_presentations',['menu_item_id'=>$id,...$values]);
    }
    private static function suggest(array $m):array {
        $name=strtolower($m['name']);$cat=strtolower(($m['subcategory']??'').' '.($m['category']??''));
        if(($m['section']??$m['category'])==='Drinks'){
            $size=($m['serving']??'')==='pitcher'?'60 oz pitcher':(($m['temperature']??'')==='hot'?'12 oz':'16 oz');
            $desc=match(true){
                str_contains($name,'espresso')&&!str_contains($name,'latte')=>'A bold espresso with a smooth, rich finish.',
                str_contains($name,'americano')=>'Espresso and water for a clean, full coffee flavor.',
                str_contains($name,'latte')=>'Espresso blended with milk for a mellow, creamy cup.',
                str_contains($name,'cappuccino')=>'Espresso, milk and a light layer of foam.',
                str_contains($name,'mocha')=>'Coffee and chocolate finished with creamy milk.',
                str_contains($cat,'milk tea')||str_contains($name,'milk tea')=>'Creamy tea with a sweet finish, served over ice.',
                str_contains($name,'lemon')=>'A bright, refreshing lemon drink served chilled.',
                str_contains($name,'chocolate')=>'A rich chocolate drink with a smooth milk finish.',
                str_contains($cat,'frappe')||str_contains($name,'frappe')=>'An ice-blended café treat with a creamy finish.',
                str_contains($name,'tea')=>'A refreshing tea drink, lightly sweetened and easy to sip.',
                str_contains($cat,'soda')||str_contains($name,'soda')=>'A chilled, sparkling drink with a fruity finish.',
                default=>'A refreshing café favorite, prepared to order.'
            };
            if(str_contains($name,'espresso')&&!str_contains($name,'latte'))$size='2 oz';
            return ['description'=>$desc,'size_label'=>$size];
        }
        if((int)($m['is_unli']??0)){
            $extras=[];foreach(['rice','drinks','fries']as $kind)if((int)($m['includes_'.$kind]??0))$extras[]=$kind;
            return ['description'=>'Unlimited flavored wings'.($extras?' with '.implode(', ',$extras):'').'. First serving: 2 flavors per diner, 3 pieces each.','size_label'=>'Per person · 2 hours'];
        }
        $descriptions=[
            'eclissi fried chicken'=>'Crispy fried chicken served with rice and a savory dipping sauce.',
            'beef pares'=>'Tender beef in a savory, lightly sweet sauce, served with rice.',
            'pork bbq'=>'Grilled pork with a sweet and savory glaze, served with rice.',
            'pepper pork steak'=>'Tender pork in a pepper sauce, served over rice.',
            'beef salpicao'=>'Garlic-seasoned beef bites served with rice.',
            'beef tapa'=>'Savory marinated beef with rice and a breakfast-style finish.',
            'fish fillet'=>'Crisp fish fillet with rice and a light dipping sauce.',
            'garlic longganisa'=>'Garlicky Filipino sausage served with rice.',
            'daing na bangus'=>'Marinated milkfish, fried until crisp and served with rice.',
            'porkchop'=>'A seasoned pork chop with rice and a savory sauce.',
            'breakfast overload'=>'A hearty breakfast plate with rice, egg and savory favorites.',
            'nachos'=>'Crunchy tortilla chips topped with cheese and savory toppings.',
            'french fries'=>'Golden, crisp potato fries with your selected seasoning.',
            'kamote fries'=>'Sweet potato fries, lightly crisp on the outside.',
            'potato wedges'=>'Thick-cut potato wedges with a seasoned, crisp finish.',
            'ham and cheese'=>'Toasted bread filled with ham and melted cheese.',
            'club sandwich'=>'A stacked sandwich with savory fillings and crisp vegetables.',
            'french toast'=>'Golden pan-toasted bread with a lightly sweet finish.',
            'pancake'=>'Soft pancakes served with a sweet topping.',
            'classic waffles'=>'Warm waffles with a crisp edge and a fluffy center.',
            'classic pesto'=>'Pasta tossed in a fragrant basil-style pesto sauce.',
            'carbonara'=>'Pasta in a creamy sauce with savory toppings.',
            'longganisa pasta'=>'Pasta tossed with savory Filipino sausage and garlic.',
            'tuna pasta'=>'Pasta with tuna in a light, savory sauce.',
            'ramyun'=>'Warm noodles in a savory, gently spicy broth.',
            'hawaiian'=>'A pizza topped with ham, pineapple and melted cheese.',
            'pepperoni'=>'A cheese pizza topped with savory pepperoni slices.',
            '4 cheese'=>'A rich blend of cheeses baked over a crisp pizza base.',
            'eclissi duo'=>'A sharing pizza combining two café favorite toppings.',
            'extra egg'=>'An extra egg to complete your meal.',
            'extra rice'=>'An extra serving of steamed rice.'
        ];
        $desc=$descriptions[$name]??'';
        if(!$desc){foreach($descriptions as $key=>$text)if(str_contains($name,$key)){$desc=$text;break;}}
        if(!$desc)$desc=str_contains($name,'wing')?'Crisp chicken wings tossed in your choice of flavor.':(str_contains($cat,'pizza')?'Freshly baked pizza with savory toppings and melted cheese.':(str_contains($cat,'rice')?'A hearty rice meal prepared to order.':'A satisfying café favorite prepared fresh for your table.'));
        return ['description'=>$desc,'size_label'=>($m['serving']??'')==='group'?'For sharing':''];
    }
}
