<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Application;
use Eclissi\Core\Problem;
use Eclissi\Modules\CatalogImport;
use Eclissi\Security\DemoOwner;

/** Source-defined menu setup, executed once by the installation/upgrade console. */
final class CafeCatalogUpgrade {
    public static function run(Application $app):array {
        Problem::require(PHP_SAPI==='cli','FORBIDDEN','Use the local installation console.',403);
        Problem::require($app->db->one("SELECT id FROM schema_migrations WHERE id='009_manual_inventory' AND state='applied'")!==null,
            'UPGRADE_REQUIRED','Apply the additive manual-inventory migration before preparing the cafe.',409);
        $app->audit->verify();
        $result=(new CatalogImport($app->db,$app->clock,$app->gate,$app->audit))->ensureSupplied();
        $result['inventory_setup']=ManualInventorySetup::run($app);
        $result['classroom_defaults']=self::classroomDefaults($app);
        return $result;
    }
    /** Reuse the already authorized classroom assumptions; never add assumed stock. */
    private static function classroomDefaults(Application $app):array {
        if(!DemoOwner::enabled($app->config)||$app->billing->profile()['mode']!=='demo'
            ||!$app->db->one("SELECT id FROM audit_events WHERE action='demo.seeded' AND target='development'"))return ['status'=>'not_applicable','stock_added'=>0];
        $owner=$app->db->one("SELECT * FROM staff WHERE username='demoowner' AND email_key='demoowner@example.test' AND is_owner=1 AND role_id=1 AND status='active'");
        if(!$owner||!DemoOwner::account($app->config,$owner))return ['status'=>'not_applicable','stock_added'=>0];
        // The exact local teaching identity is an existing simulation, not a
        // hardware authentication claim or a route around real-owner protection.
        $actor=$app->gate->user((int)$owner['id']);
        try{
            $plan=$app->defense->preview($actor,['include_sample_stock'=>false]);
            if(!$plan['already_applied']&&$plan['conflicts'])return ['status'=>'review_needed','stock_added'=>0,'notes'=>$plan['conflicts'],'message'=>'The supplied menu is ready. Existing pitcher names were preserved; review remaining display classifications in Menu.'];
            $result=$app->defense->apply($actor,['plan_hash'=>$plan['plan_hash'],'confirm_demo_values'=>true,'include_sample_stock'=>false]);
            return ['status'=>$result['replayed']?'already_applied':'applied','stock_added'=>0,'assumed_pitchers'=>3,'summary'=>$result['summary'],
                'message'=>'Optional pitcher and temperature classifications retained. No stock or recipes were added; record actual stock use separately.'];
        }catch(Problem $e){
            // Optional assumptions must not undo the confirmed supplied menu or
            // replace conflicting custom recipes, inventory names or categories.
            return ['status'=>'review_needed','stock_added'=>0,'reason'=>$e->type,'message'=>'The supplied menu is ready. Review remaining portion setup in Menu.','detail'=>$e->getMessage()];
        }
    }
}
