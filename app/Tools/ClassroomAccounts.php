<?php
declare(strict_types=1);
namespace Eclissi\Tools;

use Eclissi\Application;
use Eclissi\Core\{Crypto,Input,Problem};
use Eclissi\Security\{ClassroomAccess,DemoOwner,Gate};

/** Explicit local setup of public classroom identities; never a sign-in shortcut. */
final class ClassroomAccounts {
    public const SOURCE_KEY=ClassroomAccess::SOURCE_KEY;

    public static function prepare(Application $app,array $options):array {
        self::authorizeCommand($app,$options);
        return $app->db->transaction(function()use($app){
            self::lock($app);
            $manifest=ClassroomAccess::manifest($app->db,$app->config);
            $owner=self::existingOwner($app,$manifest);
            if($manifest!==null)return self::result($app,$manifest,false);
            [$source,$sourceHash]=self::source();
            self::collisionCheck($app,$source['accounts']);
            $now=$app->clock->now();
            $manifest=[
                'schema_version'=>1,'source_key'=>self::SOURCE_KEY,'fictional'=>true,
                'public_credentials'=>true,'created_at'=>$now,'executed_via'=>'local-console',
                'notice'=>'Synthetic preapproved classroom identities. These do not prove email ownership and must not be used for real business operations.',
                'attribution_note'=>'The local host operator explicitly prepared the teacher accounts under an existing owner identity. No password session or email verification was performed by this setup.',
                'recorded_by'=>['staff_id'=>(int)$owner['id'],'username'=>$owner['username']],
                'accounts'=>[]
            ];
            foreach($source['accounts']as $definition){
                $role=$definition['role'];
                $roleRow=$app->db->one('SELECT id,code FROM roles WHERE code=?',[$role==='owner'?'administrator':$role]);
                Problem::require($roleRow!==null,'ROLE_SETUP','Apply the current database update before preparing teacher accounts.',503);
                $id=$app->db->insert('staff',[
                    'full_name'=>$definition['full_name'],'username'=>$definition['username'],
                    'email'=>$definition['email'],'email_key'=>$definition['email'],
                    'password_hash'=>$app->crypto->password($definition['password']),
                    'role_id'=>(int)$roleRow['id'],'is_owner'=>$role==='owner'?1:0,
                    'status'=>'active','email_verified_at'=>$now,'security_ready_at'=>$now,
                    'created_at'=>$now,'updated_at'=>$now
                ]);
                $manifest['accounts'][]=['staff_id'=>$id,'initial_username'=>$definition['username'],
                    'initial_email'=>$definition['email'],'initial_role'=>$role];
            }
            $app->audit->record((int)$owner['id'],'classroom.teacher_accounts_prepared','teacher-accounts:'.self::SOURCE_KEY,[
                'fictional'=>true,'public_credentials'=>true,'executed_via'=>'local-console',
                'attribution_note'=>$manifest['attribution_note'],'accounts'=>$manifest['accounts'],
                'existing_accounts_preserved'=>true,'email_verification_performed'=>false
            ]);
            $manifest['creation_audit_id']=(int)$app->db->one('SELECT audit_sequence FROM system_state WHERE id=1')['audit_sequence'];
            $app->db->insert('catalog_setup_runs',[
                'source_key'=>self::SOURCE_KEY,'source_hash'=>$sourceHash,
                'summary_json'=>Crypto::canonical($manifest),'applied_at'=>$now
            ]);
            return self::result($app,$manifest,true,$source['accounts']);
        });
    }

    public static function disable(Application $app,array $options):array {
        self::authorizeCommand($app,$options);
        return $app->db->transaction(function()use($app){
            self::lock($app);
            $manifest=ClassroomAccess::manifest($app->db,$app->config);
            if($manifest===null)return ['applied'=>false,'replayed'=>true,'status'=>'not_prepared',
                'source_key'=>self::SOURCE_KEY,'deactivated_ids'=>[],'count'=>0,
                'message'=>'No teacher accounts have been prepared. Existing accounts were preserved.'];
            // Another usable owner must remain, even if the teacher owner was the
            // person who most recently changed the rest of the classroom roster.
            $owner=self::existingOwner($app,$manifest);
            $changed=[];
            foreach($manifest['accounts']as $account){
                $id=$account['staff_id'];
                $u=$app->db->lock('SELECT * FROM staff WHERE id=?',[$id]);
                Problem::require($u!==null,'TEACHER_ACCOUNT_STATE','A saved teacher identity is missing. No accounts were replaced or reset.',409);
                if($u['status']==='inactive')continue;
                $app->db->update('staff',$id,['status'=>'inactive',
                    'access_version'=>(int)$u['access_version']+1,
                    'record_version'=>(int)$u['record_version']+1,'updated_at'=>$app->clock->now()]);
                $app->identity->revoke($id);$changed[]=$id;
            }
            if($changed)$app->audit->record((int)$owner['id'],'classroom.teacher_accounts_disabled','teacher-accounts:'.self::SOURCE_KEY,[
                'executed_via'=>'local-console','staff_ids'=>$changed,
                'reason'=>'The local host operator disabled the public teacher evaluation accounts.',
                'identities_and_history_preserved'=>true
            ]);
            return ['applied'=>(bool)$changed,'replayed'=>!$changed,'status'=>'disabled',
                'source_key'=>self::SOURCE_KEY,'deactivated_ids'=>$changed,'count'=>count($changed),
                'message'=>'Teacher accounts are inactive. Existing non-teacher accounts and all history remain intact. Preparing or updating again does not reactivate them.'];
        });
    }

    private static function authorizeCommand(Application $app,array $options):void {
        Problem::require(PHP_SAPI==='cli','TEACHER_DEMO_ONLY','Teacher account setup runs only through the local installation console.',403);
        Input::exactKeys($options,['confirm-demo']);
        Problem::require(($options['confirm-demo']??'')==='1','TEACHER_CONFIRMATION',
            'Add --confirm-demo=1 to prepare or disable the publicly documented classroom evaluation accounts.',409);
        self::environment($app);
    }

    private static function environment(Application $app):void {
        Problem::require(ClassroomAccess::environmentAllowed($app->config,$app->db),
            'TEACHER_DEMO_ONLY','Teacher accounts require APP_ENV=development, BILLING_MODE=demo and an effective demo billing profile. Production and non-demo installations are excluded.',403);
    }

    private static function lock(Application $app):void {
        Problem::require($app->db->lock('SELECT id FROM system_state WHERE id=1')!==null,
            'TEACHER_ACCOUNT_STATE','Complete the installation before preparing teacher accounts.',409);
        self::environment($app);
    }

    private static function existingOwner(Application $app,?array $manifest):array {
        $excluded=array_column($manifest['accounts']??[],'staff_id');
        foreach($app->db->rows("SELECT * FROM staff WHERE is_owner=1 AND status='active' AND email_verified_at IS NOT NULL AND security_ready_at IS NOT NULL AND (quarantine_until IS NULL OR quarantine_until<=?) ORDER BY id",[$app->clock->now()])as $owner){
            if(in_array((int)$owner['id'],$excluded,true))continue;
            if(DemoOwner::synthetic($owner)&&!DemoOwner::account($app->config,$owner))continue;
            return $app->gate->check(['id'=>(int)$owner['id'],'access_version'=>(int)$owner['access_version'],'scope'=>'normal'],['owner'],false,true);
        }
        throw new Problem('TEACHER_OWNER_REQUIRED','Keep a usable existing Business Owner outside the teacher demo accounts. Complete normal owner setup, or restore that owner through the application, before running this command.',409);
    }

    private static function source():array {
        $path=dirname(__DIR__,2).'/database/teacher_accounts.json';
        Problem::require(is_file($path)&&is_readable($path),'TEACHER_ACCOUNT_SOURCE','The teacher-account definition is missing. Use the complete release.',500);
        $bytes=file_get_contents($path);
        Problem::require($bytes!==false,'TEACHER_ACCOUNT_SOURCE','The teacher-account definition could not be read.',500);
        try{$source=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new Problem('TEACHER_ACCOUNT_SOURCE','The teacher-account definition is invalid.',500);}
        $valid=is_array($source)&&($source['schema_version']??null)===1
            &&($source['source_key']??null)===self::SOURCE_KEY&&($source['fictional']??null)===true
            &&is_array($source['accounts']??null)&&array_is_list($source['accounts'])&&count($source['accounts'])===6;
        $usernames=[];$roles=[];
        if($valid)foreach($source['accounts']as $account){
            if(!is_array($account)||!in_array($account['role']??null,Gate::ROLES,true)
                ||!is_string($account['username']??null)||preg_match('/^teacher[a-z]+$/D',$account['username'])!==1
                ||($account['email']??null)!==$account['username'].'@example.test'
                ||!is_string($account['full_name']??null)||!str_starts_with($account['full_name'],'Teacher Demo')
                ||!is_string($account['password']??null)||!Crypto::validNewPassword($account['password'])){$valid=false;break;}
            $usernames[]=$account['username'];$roles[]=$account['role'];
        }
        Problem::require($valid&&count(array_unique($usernames))===6&&count(array_unique($roles))===6,
            'TEACHER_ACCOUNT_SOURCE','The teacher-account definition must contain exactly the six supported classroom roles and valid demo credentials.',500);
        return [$source,hash('sha256',$bytes)];
    }

    private static function collisionCheck(Application $app,array $accounts):void {
        foreach($accounts as $account){
            $name=$account['username'];$email=$account['email'];
            $taken=$app->db->one('SELECT id FROM staff WHERE LOWER(username)=? OR LOWER(email_key)=?',[$name,$email])
                ||$app->db->one('SELECT id FROM staff_signups WHERE LOWER(username)=? OR LOWER(email_key)=?',[$name,$email])
                ||$app->db->one('SELECT id FROM invitations WHERE LOWER(email_key)=?',[$email])
                ||$app->db->one('SELECT id FROM owner_invitations WHERE LOWER(email_key)=?',[$email]);
            Problem::require(!$taken,'TEACHER_ACCOUNT_COLLISION',
                'A reserved teacher username or email is already in use. No existing account was borrowed, reset or replaced.',409);
        }
    }

    private static function result(Application $app,array $manifest,bool $created,array $definitions=[]):array {
        if(!$definitions)[$source]=self::source();
        $definitions=$definitions?:$source['accounts'];
        $byName=array_column($definitions,null,'username');$accounts=[];$allInactive=true;
        foreach($manifest['accounts']as $saved){
            $u=$app->db->one('SELECT * FROM staff WHERE id=?',[$saved['staff_id']]);
            Problem::require($u!==null,'TEACHER_ACCOUNT_STATE','A saved teacher identity is missing. No accounts were replaced or reset.',409);
            $initial=$byName[$saved['initial_username']]??null;
            Problem::require($initial!==null&&$initial['role']===$saved['initial_role']
                &&$initial['email']===$saved['initial_email'],'TEACHER_ACCOUNT_STATE',
                'The saved teacher-account roster does not match this release. Existing accounts were preserved.',409);
            $public=Gate::publicUser($app->gate->user((int)$u['id']));
            $original=$app->crypto->passwordMatches($initial['password'],$u['password_hash']);
            $row=['staff_id'=>(int)$u['id'],'username'=>$u['username'],'full_name'=>$u['full_name'],
                'role'=>$public['role'],'profile_label'=>$public['profile_label'],'status'=>$u['status'],
                'password_status'=>$original?'original':'changed'];
            if($created)$row['password']=$initial['password'];
            $accounts[]=$row;$allInactive=$allInactive&&$u['status']==='inactive';
        }
        return ['applied'=>$created,'replayed'=>!$created,
            'status'=>$created?'created':($allInactive?'disabled':'existing'),
            'source_key'=>self::SOURCE_KEY,'accounts'=>$accounts,
            'message'=>$created
                ?'Six teacher demo accounts are ready. Their public classroom login details are shown here and in the teacher guide. Existing accounts and stock were preserved.'
                :'Teacher accounts were already prepared. Current usernames, roles, statuses and original-password status are shown. Passwords, deactivated accounts and classroom edits were not reset.'];
    }
}
