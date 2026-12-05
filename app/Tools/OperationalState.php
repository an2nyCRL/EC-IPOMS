<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Core\Database;

/** Read-only business completion checks shared by closing and host maintenance. */
final class OperationalState {
    public static function blockers(Database $db):array {
        $rules=[
            ['OPEN_DAY','Close the business day first.',"SELECT COUNT(*) AS n FROM business_days WHERE status='open' OR active_slot IS NOT NULL"],
            ['PENDING_ORDERS','Finish or cancel pending orders first.',"SELECT COUNT(*) AS n FROM customer_orders WHERE status='pending'"],
            ['DINING_GROUPS','Release every dining group first.',"SELECT COUNT(*) AS n FROM dining_sessions WHERE released_at IS NULL"],
            ['INITIAL_KITCHEN','Finish or cancel initial kitchen batches first.',"SELECT COUNT(*) AS n FROM initial_batches WHERE status NOT IN ('served','cancelled')"],
            ['REFILL_KITCHEN','Finish or cancel queued refills first.',"SELECT COUNT(*) AS n FROM refill_requests WHERE status NOT IN ('completed','cancelled')"]
        ];
        // The maintenance preflight also runs against the preserved older schema,
        // before this release's additive tables are installed.
        if(($db->one("SELECT state FROM schema_migrations WHERE id='012_table_service'")['state']??'')==='applied'){
            $rules[]=['TABLE_VISITS','Release all occupied tables first.',"SELECT COUNT(*) AS n FROM table_visits WHERE status='open'"];
            $rules[]=['REGULAR_KITCHEN','Finish or cancel paid food and drink tickets first.',"SELECT COUNT(*) AS n FROM kitchen_order_tickets WHERE status NOT IN ('served','cancelled')"];
        }
        $out=[];
        foreach($rules as [$code,$message,$sql]){
            $n=(int)$db->one($sql)['n'];
            if($n)$out[]=['code'=>$code,'count'=>$n,'message'=>$message];
        }
        return $out;
    }
}
