<?php
declare(strict_types=1);
namespace Eclissi\Security;

use Eclissi\Core\{Config,Crypto,Database,Problem};
use Eclissi\Modules\Billing;

/** The public classroom passwords remain restricted by the original staff IDs. */
final class ClassroomAccess {
    public const SOURCE_KEY='teacher-accounts-v0711-v1';

    public static function manifest(Database $db,Config $cfg):?array {
        $row=$db->one('SELECT summary_json FROM catalog_setup_runs WHERE source_key=?',[self::SOURCE_KEY]);
        if($row===null)return null;
        try{$manifest=json_decode($row['summary_json'],true,32,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new Problem('TEACHER_ACCOUNT_STATE','The saved teacher-account roster needs review. No accounts were reset.',409);}
        $valid=is_array($manifest)&&($manifest['schema_version']??null)===1
            &&($manifest['source_key']??null)===self::SOURCE_KEY
            &&($manifest['fictional']??null)===true
            &&is_int($manifest['creation_audit_id']??null)&&$manifest['creation_audit_id']>0
            &&is_array($manifest['accounts']??null)&&array_is_list($manifest['accounts'])
            &&count($manifest['accounts'])===6;
        $ids=[];$roles=[];
        if($valid)foreach($manifest['accounts']as $account){
            if(!is_array($account)||!is_int($account['staff_id']??null)||$account['staff_id']<1
                ||!is_string($account['initial_username']??null)
                ||!is_string($account['initial_email']??null)
                ||!in_array($account['initial_role']??null,Gate::ROLES,true)){$valid=false;break;}
            $ids[]=$account['staff_id'];$roles[]=$account['initial_role'];
        }
        Problem::require($valid&&count(array_unique($ids))===6&&count(array_unique($roles))===6,
            'TEACHER_ACCOUNT_STATE','The saved teacher-account roster needs review. No accounts were reset.',409);
        // The setup marker must not be able to redirect cleanup to another user.
        // Bind its IDs to the authenticated creation event without scanning the
        // complete audit chain on every ordinary permission check.
        $event=$db->one('SELECT * FROM audit_events WHERE id=?',[$manifest['creation_audit_id']]);
        Problem::require($event!==null&&$event['action']==='classroom.teacher_accounts_prepared'
            &&$event['target']==='teacher-accounts:'.self::SOURCE_KEY,'TEACHER_ACCOUNT_STATE',
            'The saved teacher-account creation record needs review. No accounts were reset.',409);
        $digest=hash_hmac('sha256',Crypto::canonical([(int)$event['id'],
            $event['actor_id']===null?null:(int)$event['actor_id'],$event['action'],$event['target'],
            $event['payload'],$event['previous_hash'],$event['created_at']]),$cfg->key('AUDIT_KEY'));
        try{$payload=json_decode($event['payload'],true,32,JSON_THROW_ON_ERROR);}
        catch(\JsonException){$payload=null;}
        Problem::require(hash_equals($event['event_hash'],$digest)
            &&is_array($payload)&&($payload['accounts']??null)===$manifest['accounts']
            &&(int)($manifest['recorded_by']['staff_id']??0)===(int)$event['actor_id'],
            'TEACHER_ACCOUNT_STATE','The saved teacher-account roster does not match its creation record. No accounts were reset.',409);
        return $manifest;
    }

    public static function staffIds(Database $db,Config $cfg):array {
        return array_column(self::manifest($db,$cfg)['accounts']??[],'staff_id');
    }

    public static function environmentAllowed(Config $cfg,Database $db):bool {
        return $cfg->get('APP_ENV')==='development'
            &&$cfg->get('BILLING_MODE')==='demo'
            &&((new Billing($cfg,$db))->profile()['mode']??null)==='demo';
    }

    public static function permitted(Config $cfg,Database $db,array $user):bool {
        return !in_array((int)$user['id'],self::staffIds($db,$cfg),true)
            ||self::environmentAllowed($cfg,$db);
    }

    public static function check(Config $cfg,Database $db,array $user):void {
        Problem::require(self::permitted($cfg,$db,$user),'TEACHER_DEMO_DISABLED',
            'Teacher demo accounts are available only in the classroom demonstration environment.',403);
    }
}
