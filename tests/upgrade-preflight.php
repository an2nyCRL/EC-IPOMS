<?php
declare(strict_types=1);
/** Synthetic local databases only. No deployment configuration or business database is read. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Core\{Config,Database,Driver,Migrator,Problem};
use EclissiTests\{Fixture,SqlitePdoDriver,SqliteFfiDriver};
$results=[];
function upTest(string $name,callable $fn):void {global $results;try{$fn();$results[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: ".$e->getMessage()."\n";}}
function upExpect(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function upDeny(callable $fn,string $type):void {try{$fn();}catch(Problem $e){upExpect($e->type===$type,'Expected '.$type.'; got '.$e->type);return;}throw new RuntimeException('Expected rejection '.$type);}
/** A attempted CREATE/INSERT/UPDATE/DELETE fails the test even if rows would be unchanged. */
final class UpgradeReadOnlyDriver implements Driver {
    public function __construct(private Driver $inner){}
    public function execute(string $sql,array $params=[]):array {if(!preg_match('/^(SELECT\b|SET TRANSACTION\b)/i',ltrim($sql)))throw new RuntimeException('Preflight attempted a database mutation');return $this->inner->execute($sql,$params);}
    public function lastId():int{return $this->inner->lastId();}
    public function begin():void{$this->inner->begin();}
    public function commit():void{$this->inner->commit();}
    public function rollback():void{$this->inner->rollback();}
    public function dialect():string{return $this->inner->dialect();}
}
function upSnapshot(Database $db):array {
    $schema=$db->rows("SELECT name,sql FROM sqlite_master WHERE type='table' ORDER BY name");$rows=[];
    foreach($schema as $table)$rows[$table['name']]=$db->rows('SELECT * FROM `'.$table['name'].'` ORDER BY rowid');
    return ['schema'=>$schema,'rows'=>$rows];
}
function upBaseline():Fixture {
    $f=new Fixture();$db=$f->app->db;
    $db->run('DROP TABLE inventory_counts');$db->run("DELETE FROM schema_migrations WHERE id IN ('003_small_cafe','004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory')");
    $f->app->audit->record(null,'upgrade.test','synthetic',['purpose'=>'Private key continuity fixture']);
    return $f;
}
function upNoMutation(Fixture $f,Config $cfg,string $type):void {
    $before=upSnapshot($f->app->db);$readOnly=new Database(new UpgradeReadOnlyDriver($f->app->db->driver));
    upDeny(fn()=>Migrator::migrate($readOnly,$cfg),$type);
    upExpect(upSnapshot($f->app->db)===$before,'Rejected migration changed schema or data');
}
function upCli(string $command,string $config,string $dbConfig):array {
    // A locally provisioned PHP wrapper may supply extensions via command-line
    // flags. Permit the same test runtime in child CLI checks; normal installs
    // continue to use their configured PHP_BINARY.
    $php=getenv('ECIPOMS_TEST_PHP')?:PHP_BINARY;
    $p=proc_open([$php,dirname(__DIR__).'/bin/console.php',$command,'--config='.$config,'--db-config='.$dbConfig],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));
    if(!is_resource($p))throw new RuntimeException('Cannot run local CLI test');
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);
    upExpect($err==='','Unexpected CLI diagnostics');return [$exit,json_decode($out,true,64,JSON_THROW_ON_ERROR)];
}
function upEnv(string $path,array $values):void {file_put_contents($path,implode("\n",array_map(fn($k)=>$k.'='.$values[$k],array_keys($values)))."\n");chmod($path,0600);}

upTest('Read-only preflight verifies preserved epoch, audit and ciphertext without changing any table',function(){
    $f=upBaseline();$before=upSnapshot($f->app->db);
    $r=Migrator::preflight(new Database(new UpgradeReadOnlyDriver($f->app->db->driver)),$f->app->config);
    upExpect($r['read_only']&&$r['installation']==='existing'&&$r['pending_migrations']===['003_small_cafe','004_cafe_catalog','005_billing_invoice','006_named_diners','007_service_control','008_simple_operations','009_manual_inventory']&&$r['one_time_access_reset_pending']);
    upExpect($r['deployment_epoch']==='matched'&&$r['audit_events_verified']===1&&$r['encrypted_samples_verified']===1);
    upExpect($r['audit_key_evidence']==='verified_against_existing_events'&&$r['encryption_key_evidence']==='verified_against_existing_ciphertext');
    upExpect(upSnapshot($f->app->db)===$before);
    $output=json_encode($r,JSON_THROW_ON_ERROR);foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY','DEPLOYMENT_EPOCH']as $key)upExpect(!str_contains($output,$f->app->config->get($key)),'Private value leaked in preflight output');
});
upTest('Wrong epoch or missing/invalid private keys are rejected before any DDL or row mutation',function(){
    $f=upBaseline();$v=$f->app->config->all();
    upNoMutation($f,new Config([...$v,'DEPLOYMENT_EPOCH'=>'different-deployment']),'UPGRADE_EPOCH');
    upNoMutation($f,new Config([...$v,'DEPLOYMENT_EPOCH'=>'']),'UPGRADE_CONFIG');
    foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY']as $key)upNoMutation($f,new Config([...$v,$key=>'invalid-private-key']),'UPGRADE_CONFIG');
});
upTest('Wrong audit key and an altered audit head fail before the upgrade can change data',function(){
    $f=upBaseline();upNoMutation($f,new Config([...$f->app->config->all(),'AUDIT_KEY'=>base64_encode(random_bytes(32))]),'UPGRADE_INTEGRITY');
    $f->app->db->update('system_state',1,['audit_hash'=>str_repeat('f',64)]);upNoMutation($f,$f->app->config,'UPGRADE_INTEGRITY');
});
upTest('A well-formed replacement encryption key cannot silently upgrade protected legacy records',function(){
    $f=upBaseline();upNoMutation($f,new Config([...$f->app->config->all(),'ENCRYPTION_KEY'=>base64_encode(random_bytes(32))]),'UPGRADE_INTEGRITY');
});
upTest('Changed migration checksums and a future release marker are rejected without mutations',function(){
    $f=upBaseline();$f->app->db->run("UPDATE schema_migrations SET checksum=? WHERE id='002_pos_access'",[str_repeat('0',64)]);upNoMutation($f,$f->app->config,'MIGRATION_CHANGED');
    $f=upBaseline();$f->app->db->insert('schema_migrations',['id'=>'004_unknown_future','checksum'=>str_repeat('0',64),'state'=>'applied']);upNoMutation($f,$f->app->config,'MIGRATION_VERSION');
});
upTest('An applied-but-missing table and untracked nonempty database cannot be adopted automatically',function(){
    $f=new Fixture();$f->app->db->run('DROP TABLE inventory_counts');upNoMutation($f,$f->app->config,'UPGRADE_SCHEMA');
    $db=new Database(extension_loaded('pdo_sqlite')?new SqlitePdoDriver():new SqliteFfiDriver());$db->run('CREATE TABLE unrelated_records (id INTEGER PRIMARY KEY, note TEXT)');$db->insert('unrelated_records',['id'=>1,'note'=>'Preserve this unrelated database']);$before=upSnapshot($db);
    upDeny(fn()=>Migrator::migrate(new Database(new UpgradeReadOnlyDriver($db->driver)),$f->app->config),'UPGRADE_SCHEMA');upExpect(upSnapshot($db)===$before);
});
upTest('Interrupted 003 DDL resumes once; a later rerun leaves new sessions and records untouched',function(){
    $f=upBaseline();$a=$f->app;$db=$a->db;
    $db->insert('schema_migrations',['id'=>'003_small_cafe','checksum'=>hash_file('sha256',dirname(__DIR__).'/database/003_small_cafe.php'),'state'=>'started']);
    foreach(Migrator::tableSql(require dirname(__DIR__).'/database/003_small_cafe.php','sqlite')as $sql)$db->run($sql);
    $old=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'before','ip');
    $p=$a->governance->propose($f->actor('lead'),['action'=>'order.cancel','target_id'=>999,'target_version'=>1,'payload'=>['confirm'=>true],'reason'=>'Synthetic interrupted upgrade']);
    Migrator::migrate($db,$a->config);upDeny(fn()=>$a->identity->current($old['session_token'],'before'),'LOGIN_REQUIRED');upExpect($db->record('approval_requests',$p['id'])['status']==='cancelled');
    upExpect($db->one("SELECT state FROM schema_migrations WHERE id='003_small_cafe'")['state']==='applied');
    $new=$a->identity->login(['username'=>'lead','password'=>'A reliable test passphrase 456!'],'after','ip');$before=upSnapshot($db);Migrator::migrate($db,$a->config);upExpect(upSnapshot($db)===$before);upExpect($a->identity->current($new['session_token'],'after')['role']==='lead');
});
upTest('Preflight explicitly reports absent historic key evidence instead of asserting every key matches',function(){
    $f=new Fixture();$db=$f->app->db;$db->run('DELETE FROM authenticators');
    $r=Migrator::preflight(new Database(new UpgradeReadOnlyDriver($db->driver)),$f->app->config);
    upExpect($r['audit_events_verified']===0&&$r['encrypted_samples_verified']===0);
    upExpect($r['audit_key_evidence']==='no_existing_event_evidence'&&$r['encryption_key_evidence']==='no_existing_ciphertext_evidence'&&count($r['remaining_checks'])===3);
});
upTest('CLI uses original app secrets with separate DB connection and refuses empty upgrade targets',function(){
    $dir=sys_get_temp_dir().'/ecipoms-upgrade-check-'.bin2hex(random_bytes(8));mkdir($dir,0700);
    try{
        $f=new Fixture($dir.'/synthetic.sqlite');$f->app->audit->record(null,'upgrade.cli','synthetic');
        upEnv($dir.'/app.env',$f->app->config->all());upEnv($dir.'/migration.env',['DB_DSN'=>'sqlite:'.$dir.'/synthetic.sqlite']);
        $before=upSnapshot($f->app->db);[$exit,$r]=upCli('upgrade-check',$dir.'/app.env',$dir.'/migration.env');upExpect($exit===0&&$r['read_only']&&$r['installation']==='existing'&&$r['pending_migrations']===[]);upExpect(upSnapshot($f->app->db)===$before);
        upEnv($dir.'/wrong.env',[...$f->app->config->all(),'DEPLOYMENT_EPOCH'=>'wrong-db-config-epoch']);[$exit,$r]=upCli('migrate',$dir.'/wrong.env',$dir.'/migration.env');upExpect($exit===1&&$r['error']==='UPGRADE_EPOCH');upExpect(upSnapshot($f->app->db)===$before);
        $empty=new Database(extension_loaded('pdo_sqlite')?new SqlitePdoDriver($dir.'/empty.sqlite'):new SqliteFfiDriver($dir.'/empty.sqlite'));upEnv($dir.'/empty-db.env',['DB_DSN'=>'sqlite:'.$dir.'/empty.sqlite']);[$exit,$r]=upCli('upgrade-check',$dir.'/app.env',$dir.'/empty-db.env');upExpect($exit===1&&$r['error']==='UPGRADE_TARGET');upExpect($empty->rows("SELECT name FROM sqlite_master WHERE type='table'")===[]);
        [$exit,$r]=upCli('migrate',$dir.'/missing.env',$dir.'/migration.env');upExpect($exit===1&&$r['error']==='UPGRADE_CONFIG');upExpect(upSnapshot($f->app->db)===$before);
    }finally{unset($f,$empty);foreach(glob($dir.'/*')?:[]as $file)unlink($file);rmdir($dir);}
});
upTest('Out-of-order applied migration history is rejected before any mutation',function(){
    $f=new Fixture();$f->app->db->run("DELETE FROM schema_migrations WHERE id='004_cafe_catalog'");
    upNoMutation($f,$f->app->config,'MIGRATION_STATE');
});
$failed=count(array_filter($results,fn($r)=>!$r['pass']));
file_put_contents(__DIR__.'/upgrade-preflight-results.json',json_encode(['generated_at'=>gmdate(DATE_ATOM),'scope'=>'Actual read-only preflight and migration code plus CLI subprocesses, using isolated synthetic SQLite databases. Mutation-denying driver proves guards run before DDL. No real backup restoration, private deployment keys or target-host update was tested.','passed'=>count($results)-$failed,'failed'=>$failed,'tests'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo (count($results)-$failed).'/'.count($results)." passed\n";exit($failed?1:0);
