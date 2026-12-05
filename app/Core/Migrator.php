<?php
declare(strict_types=1);
namespace Eclissi\Core;
/** Forward-only installation/upgrade migrations; original migration IDs remain immutable. */
final class Migrator {
    public static function sql(string $dialect):array {
        $tables=require dirname(__DIR__,2).'/database/schema.php';
        return self::tableSql($tables,$dialect);
    }
    public static function tableSql(array $tables,string $dialect):array {
        $out=[];
        foreach($tables as $name=>$defs) {
            $defs=array_map(fn($v)=>str_replace(['@ID@','@TEXT@'],[$dialect==='mysql'?'BIGINT AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT',$dialect==='mysql'?'LONGTEXT':'TEXT'],$v),$defs);
            if($dialect==='mysql') {
                $fks=[];
                foreach($defs as &$def)if(preg_match('/^([a-z_]+) .*? REFERENCES ([a-z_]+)\(([a-z_]+)\)/',$def,$m)) {
                    $fks[]="FOREIGN KEY (`{$m[1]}`) REFERENCES `{$m[2]}` (`{$m[3]}`) ON DELETE RESTRICT";
                    $def=preg_replace('/ REFERENCES [a-z_]+\([a-z_]+\)/','',$def);
                }
                unset($def);
                $defs=array_merge($defs,$fks);
            }
            $out[]="CREATE TABLE IF NOT EXISTS `$name` (\n  ".implode(",\n  ",$defs)."\n)".($dialect==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'').';';
        }
        return $out;
    }
    public static function indexes():array {
        return ['ix_mail_ready'=>['email_outbox','status,next_attempt,created_at'],'ix_auth_user'=>['authentication_sessions','staff_id,revoked_at'],'ix_invite_email'=>['invitations','email_key,status'],'ix_challenge_context'=>['email_challenges','context_hash,purpose'],'ix_approval_status'=>['approval_requests','status,requested_by'],'ix_stock_time'=>['inventory_transactions','inventory_id,created_at'],'ix_order_time'=>['customer_orders','created_at,status'],'ix_session_status'=>['dining_sessions','status,deadline'],'ix_refill_status'=>['refill_requests','status,created_at'],'ix_payment_day'=>['payments','business_day_id,created_at'],'ix_ledger_day'=>['financial_entries','day_id,id'],'ix_audit_time'=>['audit_events','created_at,id']];
    }
    /** No DDL or data changes. Preserve private config; never generate replacement keys here. */
    public static function preflight(Database $db,Config $cfg):array {
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY']as $key){
            try{$cfg->key($key);}catch(\Throwable){throw new Problem('UPGRADE_CONFIG','The application configuration has a missing or invalid '.$key.'. Use the preserved private configuration for this database; do not regenerate its keys.',409);}
        }
        Problem::require($cfg->get('DEPLOYMENT_EPOCH')!=='','UPGRADE_CONFIG','The application deployment epoch is missing. Restore the matched private configuration before proceeding.',409);
        return $db->snapshot(function()use($db,$cfg){
            $root=dirname(__DIR__,2);
            $definitions=['001_initial'=>require $root.'/database/schema.php','002_pos_access'=>require $root.'/database/002_pos_access.php','003_small_cafe'=>require $root.'/database/003_small_cafe.php'];
            foreach(self::forwardMigrations() as $id=>$file)$definitions[$id]=require $file;
            $checksums=['001_initial'=>self::initialChecksum(),'002_pos_access'=>hash_file('sha256',$root.'/database/002_pos_access.php'),'003_small_cafe'=>hash_file('sha256',$root.'/database/003_small_cafe.php')];
            foreach(self::forwardMigrations() as $id=>$file)$checksums[$id]=hash_file('sha256',$file);
            $tables=array_column($db->rows($db->driver->dialect()==='mysql'?"SELECT TABLE_NAME AS name FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'":"SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"),'name');
            $installed=[];
            if(in_array('schema_migrations',$tables,true))foreach($db->rows('SELECT * FROM schema_migrations ORDER BY id')as $row){
                Problem::require(isset($checksums[$row['id']]),'MIGRATION_VERSION','This database contains a migration outside this release. Use its matching source; do not downgrade it.',409);
                Problem::require(hash_equals($checksums[$row['id']],$row['checksum']),'MIGRATION_CHANGED','An installed migration differs from this source. Preserve the database and resolve the release mismatch before upgrading.',409);
                Problem::require(in_array($row['state'],['started','applied'],true),'MIGRATION_STATE','Migration history has an unsupported state. Review the preserved installation before retrying.',409);
                if($row['state']==='applied')Problem::require(array_diff(array_keys($definitions[$row['id']]),$tables)===[],'UPGRADE_SCHEMA','A table recorded by an applied migration is missing. Restore or investigate the matched database before upgrading.',409);
                $installed[$row['id']]=$row;
            }
            $initial=$installed['001_initial']??null;
            if(!$initial)Problem::require($installed===[]&&array_diff($tables,['schema_migrations'])===[],'UPGRADE_SCHEMA','The target is not an empty database or a tracked EC-IPOMS installation. Verify the database and migration history; no automatic adoption is performed.',409);
            if(count(array_diff(array_keys($installed),['001_initial']))>0)Problem::require(($initial['state']??'')==='applied','MIGRATION_STATE','Forward migrations require an applied initial installation.',409);
            $previous=null;
            foreach(array_keys($checksums) as $migration){
                if(isset($installed[$migration])&&$previous!==null)Problem::require(($installed[$previous]['state']??'')==='applied','MIGRATION_STATE','Migration history is out of order. Restore or investigate the preserved installation before retrying.',409);
                $previous=$migration;
            }
            $state=in_array('system_state',$tables,true)?$db->one('SELECT * FROM system_state WHERE id=1'):null;
            $existing=($initial['state']??'')==='applied';
            if($existing)Problem::require($state!==null,'UPGRADE_EPOCH','The installed database has no deployment state. Restore or investigate the matched database before upgrading.',409);
            $auditEvents=null;$encrypted=0;
            if($state){
                Problem::require(hash_equals($state['epoch'],$cfg->get('DEPLOYMENT_EPOCH')),'UPGRADE_EPOCH','The application deployment epoch does not match this database. Use the original matched private configuration; do not replace the database epoch or generate new keys.',409);
                Problem::require(in_array('audit_events',$tables,true),'UPGRADE_SCHEMA','Existing deployment state has no audit table. Preserve and investigate the installation.',409);
                try{$auditEvents=(new Audit($db,$cfg,new Clock()))->verify()['events'];}
                catch(Problem $e){throw new Problem('UPGRADE_INTEGRITY','The existing audit chain cannot be verified with this AUDIT_KEY. Confirm the matched source, database and private configuration, and investigate integrity before retrying.',409);}
            }
            // Legacy releases do not store key fingerprints. Authenticated decryption of a
            // preserved record detects a wrong encryption key without exposing its contents.
            $crypto=new Crypto($cfg);
            foreach([['authenticators','staff_id','secret_ciphertext','totp:'],['order_discounts','order_id','proof_ciphertext','discount:'],['invoice_buyers','order_id','buyer_ciphertext','invoice-buyer:']]as [$table,$id,$column,$context]){
                if(!in_array($table,$tables,true))continue;
                $sample=$db->one("SELECT `$id`,`$column` FROM `$table` WHERE `$column` IS NOT NULL ORDER BY `$id` LIMIT 1");
                if(!$sample)continue;
                try{$crypto->decrypt($sample[$column],$context.$sample[$id]);}
                catch(\Throwable){throw new Problem('UPGRADE_INTEGRITY','A preserved encrypted record cannot be opened with this ENCRYPTION_KEY. Restore the matched private configuration or investigate data integrity before retrying.',409);}
                $encrypted++;
            }
            $pending=[];$migrations=[];
            foreach($checksums as $id=>$checksum){$status=$installed[$id]['state']??'pending';$migrations[$id]=$status;if($status!=='applied')$pending[]=$id;}
            return ['read_only'=>true,'installation'=>$existing?'existing':($initial?'initializing':'empty'),'migrations'=>$migrations,'pending_migrations'=>$pending,'private_key_format'=>'valid','deployment_epoch'=>$state?'matched':'no_installed_state','audit_events_verified'=>$auditEvents,'audit_key_evidence'=>$auditEvents>0?'verified_against_existing_events':'no_existing_event_evidence','encrypted_samples_verified'=>$encrypted,'encryption_key_evidence'=>$encrypted>0?'verified_against_existing_ciphertext':'no_existing_ciphertext_evidence','one_time_access_reset_pending'=>$existing&&in_array('003_small_cafe',$pending,true),'remaining_checks'=>['Preserve TOKEN_PEPPER and the original outbox/backup keys from verified private custody. Legacy rows cannot establish every key match from application configuration alone.','An empty audit chain or absence of encrypted samples cannot prove the corresponding key matches an earlier installation.','Use mail-check with the preserved private worker file for its keypair/epoch check; SMTP delivery, backup restoration and target-host permissions require separate deployment checks.']];
        });
    }
    public static function forwardMigrations():array {
        $root=dirname(__DIR__,2).'/database/';
        $files=[];
        foreach(['004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory','010_staff_access','011_inventory_operations','012_table_service','013_owner_access','014_sms_verification'] as $id) {
            $file=$root.$id.'.php';
            Problem::require(is_file($file),'MIGRATION_SOURCE','A required forward migration is missing from this release.',500);
            $files[$id]=$file;
        }
        return $files;
    }
    /** New releases add tables without touching original migration bytes or historical rows. */
    private static function forward(Database $db):void {
        foreach(self::forwardMigrations() as $id=>$file){
            $checksum=hash_file('sha256',$file);
            $row=$db->one('SELECT * FROM schema_migrations WHERE id=?',[$id]);
            if($row){
                Problem::require(hash_equals($row['checksum'],$checksum),'MIGRATION_CHANGED','An installed forward migration differs from this source.',409);
                if($row['state']==='applied')continue;
            }else $db->insert('schema_migrations',['id'=>$id,'checksum'=>$checksum,'state'=>'started']);
            foreach(self::tableSql(require $file,$db->driver->dialect()) as $sql)$db->run($sql);
            $db->run('UPDATE schema_migrations SET state=?,applied_at=? WHERE id=?',['applied',gmdate('Y-m-d H:i:s'),$id]);
        }
    }

    private static function modernSetup(Database $db):void {
        foreach([[5,'inventory','Inventory Staff'],[6,'inventory_viewer','Inventory Viewer']] as [$id,$code,$name]){
            $old=$db->one('SELECT * FROM roles WHERE id=?',[$id]);
            Problem::require(!$old||$old['code']===$code,'ROLE_MIGRATION','An existing custom role conflicts with this release. Preserve the database and review the role mapping.',409);
            if(!$old)$db->insert('roles',['id'=>$id,'code'=>$code,'name'=>$name]);
        }
        \Eclissi\Modules\TableService::adoptExisting($db);
    }

    private static function initialChecksum():string {
        return hash('sha256',file_get_contents(dirname(__DIR__,2).'/database/schema.php').Crypto::canonical(self::indexes()));
    }
    public static function migrate(Database $db,Config $cfg):void {
        // Every failed preflight exits before even CREATE TABLE IF NOT EXISTS.
        self::preflight($db,$cfg);
        $db->run('CREATE TABLE IF NOT EXISTS schema_migrations (id VARCHAR(100) PRIMARY KEY, checksum VARCHAR(64) NOT NULL, state VARCHAR(16) NOT NULL, applied_at DATETIME NULL)');
        $checksum=self::initialChecksum();
        $old=$db->one('SELECT * FROM schema_migrations WHERE id=?',['001_initial']);
        if($old){
            Problem::require(hash_equals($old['checksum'],$checksum),'MIGRATION_CHANGED','The installed initial migration differs. Do not overwrite a live schema; prepare a reviewed forward migration.',409);
            if($old['state']==='applied'){self::posAccess($db);self::smallCafe($db);self::forward($db);self::modernSetup($db);return;}
        }
        else $db->insert('schema_migrations',['id'=>'001_initial','checksum'=>$checksum,'state'=>'started']);
        foreach(self::sql($db->driver->dialect()) as $sql)$db->run($sql);
        foreach(self::indexes() as $name=>[$table,$columns]) {
            if($db->driver->dialect()==='mysql'){
                $exists=$db->one('SELECT INDEX_NAME FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',[$table,$name]);
                if(!$exists)$db->run("CREATE INDEX `$name` ON `$table` ($columns)");
            }
            else $db->run("CREATE INDEX IF NOT EXISTS `$name` ON `$table` ($columns)");
        }
        if(!$db->one('SELECT id FROM roles WHERE id=1'))foreach([[1,'administrator','System Administrator'],[2,'cashier','Cashier'],[3,'lead','Lead Operator'],[4,'kitchen','Kitchen Staff']] as $r)$db->insert('roles',['id'=>$r[0],'code'=>$r[1],'name'=>$r[2]]);
        if(!$db->one('SELECT id FROM system_state WHERE id=1'))$db->insert('system_state',['id'=>1,'audit_hash'=>str_repeat('0',64),'epoch'=>$cfg->get('DEPLOYMENT_EPOCH')]);
        $db->run('UPDATE schema_migrations SET state=?,applied_at=? WHERE id=?',['applied',gmdate('Y-m-d H:i:s'),'001_initial']);
        self::posAccess($db);
        self::smallCafe($db);
        self::forward($db);
        self::modernSetup($db);
    }
    /** CREATE TABLE is restartable; MySQL DDL is not falsely treated as transactional. */
    private static function posAccess(Database $db):void {
        $file=dirname(__DIR__,2).'/database/002_pos_access.php';
        $checksum=hash_file('sha256',$file);
        $row=$db->one('SELECT * FROM schema_migrations WHERE id=?',['002_pos_access']);
        if($row){
            Problem::require(hash_equals($row['checksum'],$checksum),'MIGRATION_CHANGED','Migration 002 differs from the installed revision.',409);
            if($row['state']==='applied')return;
        }else $db->insert('schema_migrations',['id'=>'002_pos_access','checksum'=>$checksum,'state'=>'started']);
        foreach(self::tableSql(require $file,$db->driver->dialect()) as $sql)$db->run($sql);
        $db->run('UPDATE schema_migrations SET state=?,applied_at=? WHERE id=?',['applied',gmdate('Y-m-d H:i:s'),'002_pos_access']);
    }
    /** Restartable additive DDL; permission-boundary invalidation commits with its marker. */
    private static function smallCafe(Database $db):void {
        $file=dirname(__DIR__,2).'/database/003_small_cafe.php';
        $checksum=hash_file('sha256',$file);
        $row=$db->one('SELECT * FROM schema_migrations WHERE id=?',['003_small_cafe']);
        if($row){
            Problem::require(hash_equals($row['checksum'],$checksum),'MIGRATION_CHANGED','Migration 003 differs from the installed revision.',409);
            if($row['state']==='applied')return;
        }else $db->insert('schema_migrations',['id'=>'003_small_cafe','checksum'=>$checksum,'state'=>'started']);
        foreach(self::tableSql(require $file,$db->driver->dialect()) as $sql)$db->run($sql);
        $db->transaction(function()use($db){
            $r=$db->lock("SELECT * FROM schema_migrations WHERE id='003_small_cafe'");
            if($r['state']==='applied')return;
            // Keep every identity, financial record, credential and audit row. Reauthenticate
            // at the profile-policy boundary and resubmit old pending approval requests.
            $db->run('UPDATE authentication_sessions SET revoked_at=? WHERE revoked_at IS NULL',[gmdate('Y-m-d H:i:s')]);
            $db->run("UPDATE approval_requests SET status='cancelled' WHERE status='pending'");
            $db->run('UPDATE schema_migrations SET state=?,applied_at=? WHERE id=?',['applied',gmdate('Y-m-d H:i:s'),'003_small_cafe']);
        });
    }

}

