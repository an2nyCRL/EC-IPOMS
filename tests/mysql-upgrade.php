<?php
declare(strict_types=1);
/** Explicit disposable-MySQL harness; never reads or modifies the production .env. */
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,PdoDriver,Migrator,Crypto,Decimal,Problem};
use Eclissi\Security\MailWorker;
use EclissiTests\{TestClock,TestFactors};
function dbApp(array $data):Application{$clock=new TestClock();$clock->time=(int)$data['time'];$cfg=new Config($data['config']);return new Application($cfg,new Database(new PdoDriver($cfg)),$clock,new TestFactors());}
if(($argv[1]??'')==='--concurrent-child'){
 $data=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
 if(!preg_match('/^mysql:unix_socket=[^;]+;dbname=ec_ipoms_test_[a-f0-9]+;charset=utf8mb4$/D',$data['config']['DB_DSN']??''))throw new RuntimeException('Isolated schema required.');
 $a=dbApp($data);while(microtime(true)<$data['start_at'])usleep(1000);
 try{$r=match($data['operation']){'pay'=>$a->pos->pay($data['actor'],$data['payload']),'invoice'=>$a->pos->invoice($data['actor'],(int)$data['payload']['payment_id']),'receive'=>$a->inventory->receive($data['actor'],$data['payload']),default=>throw new RuntimeException('Unknown child operation')};echo json_encode(['ok'=>true,'result'=>$r],JSON_THROW_ON_ERROR);exit(0);}
 catch(Throwable $e){echo json_encode(['ok'=>false,'class'=>get_class($e),'code'=>$e instanceof Problem?$e->type:(string)$e->getCode(),'message'=>$e->getMessage()],JSON_THROW_ON_ERROR);exit(1);}
}
$opts=[];foreach(array_slice($argv,1)as $arg){[$k,$v]=array_pad(explode('=',ltrim($arg,'-'),2),2,'1');$opts[$k]=$v;}
if(($opts['isolated-test']??'')!=='1'||empty($opts['socket'])||empty($opts['baseline'])){fwrite(STDERR,"Use --isolated-test --socket=/path/to/disposable-mysql.sock --baseline=/path/to/original/EC-IPOMS. Only unique ec_ipoms_test_* schemas are created/dropped. No production .env is read.\n");exit(1);}
$baseline=realpath($opts['baseline']);if(!$baseline||!is_file($baseline.'/VERSION')||trim(file_get_contents($baseline.'/VERSION'))!=='0.3.0')throw new RuntimeException('Original v0.3.0 baseline source is required.');
$socket=realpath($opts['socket']);if(!$socket||str_contains($socket,';'))throw new RuntimeException('A local isolated MySQL socket is required.');
$tests=[];$failed=0;$evidence=[];$schema='ec_ipoms_test_'.bin2hex(random_bytes(6));$schemaCreated=false;$admin=null;$db=null;$data=[];$summary=[];$testUsers=[];
function check(bool $value,string $message='Assertion failed'):void{if(!$value)throw new RuntimeException($message);}
function equal(mixed $a,mixed $b,string $message='Values differ'):void{check($a===$b,$message);}
function denied(callable $fn,string $code):void{try{$fn();}catch(Problem $e){equal($e->type,$code,'Unexpected rejection code '.$e->type);return;}throw new RuntimeException('Expected rejection '.$code);}
function test(string $name,callable $fn):void{global $tests,$failed;try{$detail=$fn();$tests[]=['name'=>$name,'status'=>'PASS','detail'=>$detail];echo "PASS $name\n";}catch(Throwable $e){$failed++;$tests[]=['name'=>$name,'status'=>'FAIL','class'=>get_class($e),'error'=>$e->getMessage()];echo "FAIL $name: ".$e->getMessage()."\n";}}
function snapshot(Database $db,array $tables):array{$out=[];foreach($tables as $table)$out[$table]=$db->rows('SELECT * FROM `'.$table.'` ORDER BY id');return $out;}
function digest(mixed $value):string{return hash('sha256',Crypto::canonical($value));}
function deniedSql(callable $fn,array $codes=[1142,1143]):int{try{$fn();}catch(PDOException $e){$code=(int)($e->errorInfo[1]??0);check(in_array($code,$codes,true),'Unexpected MySQL rejection '.$code);return $code;}throw new RuntimeException('Expected database privilege rejection');}
/** Execute the actual shipped sample grants against only disposable principals/schema. */
function sampleGrants(PDO $admin,string $schema,string $user,string $principal):int{
 check(preg_match('/^ec_ipoms_test_[a-f0-9]+$/D',$schema)===1&&preg_match('/^ec_ipoms_test_(app|mail)_[a-f0-9]+$/D',$user)===1,'Disposable schema and principal required');
 check(in_array($principal,['ec_ipoms_app','ec_ipoms_mail'],true),'Unknown sample principal');$count=0;$target="TO '".$principal."'@'localhost';";
 foreach(file(dirname(__DIR__).'/deployment/privileges.example.sql')as $line){$line=trim($line);if(!str_starts_with($line,'GRANT ')||!str_ends_with($line,$target))continue;$sql=str_replace(['ec_ipoms.',$target],['`'.$schema.'`.','TO '.$admin->quote($user)."@'localhost';"],$line);$admin->exec($sql);$count++;}
 check($count>0,'No sample grants were found');return $count;
}
function child(string $script,array $input):array{
 $p=proc_open([PHP_BINARY,$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));if(!is_resource($p))throw new RuntimeException('Cannot launch baseline PHP process.');
 fwrite($pipes[0],json_encode($input,JSON_THROW_ON_ERROR));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);if($exit!==0)throw new RuntimeException('Baseline seeding failed: '.$err.$out);return json_decode($out,true,64,JSON_THROW_ON_ERROR);
}
function parallel(array $data,array $actor,string $operation,array $payload):array{
 $input=[...$data,'actor'=>$actor,'operation'=>$operation,'payload'=>$payload,'start_at'=>microtime(true)+0.5];$jobs=[];
 for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,__FILE__,'--concurrent-child'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));if(!is_resource($p))throw new RuntimeException('Cannot launch concurrent PHP request.');fwrite($pipes[0],json_encode($input,JSON_THROW_ON_ERROR));fclose($pipes[0]);$jobs[]=[$p,$pipes];}
 $results=[];foreach($jobs as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);$r=json_decode($out,true,64,JSON_THROW_ON_ERROR);check($exit===0&&($r['ok']??false),'Concurrent request failed: '.$err.json_encode($r));$results[]=$r['result'];}return $results;
}
try{
 $admin=new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $version=$admin->query('SELECT VERSION()')->fetchColumn();check(str_starts_with((string)$version,'8.'),'This harness requires disposable MySQL 8.x.');
 $admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');$schemaCreated=true;
 $kp=sodium_crypto_box_keypair();$cfg=['APP_ENV'=>'test','APP_ORIGIN'=>'http://localhost:8080','WEBAUTHN_RP_ID'=>'localhost','DB_DSN'=>'mysql:unix_socket='.$socket.';dbname='.$schema.';charset=utf8mb4','DB_USER'=>'root','DB_PASSWORD'=>'','DEPLOYMENT_EPOCH'=>Crypto::token(),'BUSINESS_NAME'=>'EC-IPOMS synthetic upgrade test','BUSINESS_ADDRESS'=>'Synthetic data only','BILLING_MODE'=>'demo','BILLING_PROFILE_VERSION'=>'upgrade-test','INVOICE_PREFIX'=>'UPGRADE-TEST','PENALTY_PER_PIECE'=>'25.00','VAT_REGISTERED'=>'0','OUTBOX_PUBLIC_KEY'=>base64_encode(sodium_crypto_box_publickey($kp))];foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY']as $key)$cfg[$key]=base64_encode(random_bytes(32));
 $data=['config'=>$cfg,'time'=>time()];$seed=child(__DIR__.'/mysql-baseline-seed.php',[...$data,'baseline'=>$baseline,'worker_private'=>base64_encode(sodium_crypto_box_secretkey($kp))]);
 $a=dbApp($data);$db=$a->db;$clock=$a->clock;$legacyTables=array_merge(array_keys(require $baseline.'/database/schema.php'),array_keys(require $baseline.'/database/002_pos_access.php'));$before=snapshot($db,$legacyTables);$oldMigrations=$db->rows('SELECT * FROM schema_migrations ORDER BY id');
 test('Original v0.3.0 installer created populated MySQL 001/002 baseline',function()use($db,$oldMigrations,$before,$baseline,&$evidence){
  equal(array_column($oldMigrations,'id'),['001_initial','002_pos_access']);check(count($before['staff'])===6&&count($before['payments'])===2&&count($before['invoice_snapshots'])===2&&count($before['pos_credentials'])===3);check(count($before['audit_events'])>0&&count($before['email_outbox'])>0&&count($before['dining_sessions'])===1);
  equal(hash_file('sha256',$baseline.'/database/schema.php'),hash_file('sha256',dirname(__DIR__).'/database/schema.php'),'Original schema file changed');equal(hash_file('sha256',$baseline.'/database/002_pos_access.php'),hash_file('sha256',dirname(__DIR__).'/database/002_pos_access.php'),'Original 002 changed');
  $evidence['baseline_counts']=array_map('count',$before);$evidence['baseline_migrations']=$oldMigrations;return ['staff'=>6,'paid_orders'=>2,'invoices'=>2,'personal_pins'=>3,'original_schema_files_unchanged'=>true];
 });
 test('Mismatched deployment epoch rejects upgrade before any schema or row mutation',function()use($db,$cfg,$a,$before,$legacyTables,$oldMigrations,&$evidence){
  denied(fn()=>Migrator::migrate($db,new Config([...$cfg,'DEPLOYMENT_EPOCH'=>Crypto::token()])),'UPGRADE_EPOCH');equal(snapshot($db,$legacyTables),$before);equal($db->rows('SELECT * FROM schema_migrations ORDER BY id'),$oldMigrations);equal((int)$db->one("SELECT COUNT(*) AS n FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_counts'")['n'],0);
  $preview=Migrator::preflight($db,$a->config);equal($preview['read_only'],true);equal($preview['pending_migrations'],['003_small_cafe']);equal($preview['audit_events_verified'],count($before['audit_events']));equal($preview['encrypted_samples_verified'],2);equal(snapshot($db,$legacyTables),$before);$evidence['upgrade_preflight']=['wrong_epoch'=>'rejected_before_mutation','matched_epoch'=>'passed','existing_audit_events_verified'=>$preview['audit_events_verified'],'encrypted_samples_verified'=>$preview['encrypted_samples_verified'],'pending_migrations'=>$preview['pending_migrations']];return $evidence['upgrade_preflight'];
 });
 $migrationStart=time();Migrator::migrate($db,$a->config);$migrationEnd=time();$after=snapshot($db,$legacyTables);
 test('Forward migration preserves all existing rows, credentials, ciphertext, invoices and audit bytes',function()use($db,$before,$after,$oldMigrations,$migrationStart,$migrationEnd,&$evidence){
  foreach($before as $table=>$rows){$expected=$rows;
   if($table==='authentication_sessions')foreach($expected as $i=>&$row){if($row['revoked_at']===null){check($after[$table][$i]['revoked_at']!==null,'Old session was not revoked');$at=strtotime($after[$table][$i]['revoked_at'].' UTC');check($at>=$migrationStart&&$at<=$migrationEnd,'Wrong migration revocation timestamp');$row['revoked_at']=$after[$table][$i]['revoked_at'];}}unset($row);
   if($table==='approval_requests')foreach($expected as &$row)if($row['status']==='pending')$row['status']='cancelled';unset($row);
   equal($after[$table],$expected,'Migration changed unexpected data in '.$table);
   $evidence['preserved_tables'][$table]=['rows'=>count($rows),'before_sha256'=>digest($rows),'after_sha256'=>digest($after[$table]),'intended_change'=>in_array($table,['authentication_sessions','approval_requests'],true)?'Only session revocation / pending-proposal cancellation':null];
  }
  equal($db->rows("SELECT * FROM schema_migrations WHERE id<>'003_small_cafe' ORDER BY id"),$oldMigrations,'Original migration checksums or metadata changed');equal((int)$db->one('SELECT COUNT(*) AS n FROM inventory_counts')['n'],0);return ['legacy_tables_checked'=>count($before),'intentional_changes'=>['revoked prior authentication sessions','cancelled prior pending approval requests'],'rows_deleted'=>0];
 });
 test('Old sessions are rejected and existing employee password/PIN still work after upgrade',function()use($a,$seed,&$op,&$normal){
  denied(fn()=>$a->identity->current($seed['old_pos_token'],'legacy-pos-session',false,['pos'],$seed['terminal_token']),'LOGIN_REQUIRED');
  $normal=$a->identity->login(['username'=>'lead','password'=>'Synthetic upgrade passphrase 456!'],'upgraded-normal','127.0.0.1');equal($normal['scope'],'normal');
  $s=$a->terminals->unlock($seed['terminal_token'],['staff_id'=>$seed['users']['lead'],'pin'=>'482915'],'upgraded-pos','127.0.0.1');$op=$a->identity->current($s['session_token'],'upgraded-pos',false,['pos'],$seed['terminal_token']);equal($op['role'],'lead');equal($op['scope'],'pos');
  $owner=$a->identity->login(['username'=>'owner1','password'=>'Synthetic upgrade passphrase 456!'],'upgraded-owner','127.0.0.1');equal($owner['scope'],'preauth');equal($owner['factor_kind'],'webauthn');return ['staff_password'=>'preserved','personal_pin'=>'preserved','owner_hardware_step'=>'still_required'];
 });
 check(isset($op,$normal),'Operational setup failed; dependent tests stopped.');
 test('Migration rerun is a no-op and keeps newly created sessions active',function()use($a,$db,$legacyTables,$normal){
  $tables=[...$legacyTables,'inventory_counts','schema_migrations'];$before=snapshot($db,$tables);Migrator::migrate($db,$a->config);equal(snapshot($db,$tables),$before,'Second migration modified records');equal($a->identity->current($normal['session_token'],'upgraded-normal')['role'],'lead');return ['rerun_changed_rows'=>0];
 });
 test('Sample application grants permit runtime access while denying DDL and immutable-record deletes',function()use($admin,$schema,&$data,&$a,&$db,&$testUsers,&$evidence){
  $user='ec_ipoms_test_app_'.bin2hex(random_bytes(6));$password=bin2hex(random_bytes(24));$admin->exec('CREATE USER '.$admin->quote($user)."@'localhost' IDENTIFIED BY ".$admin->quote($password));$testUsers[]=$user;$count=sampleGrants($admin,$schema,$user,'ec_ipoms_app');
  $candidate=$data;$candidate['config']['DB_USER']=$user;$candidate['config']['DB_PASSWORD']=$password;$runtime=dbApp($candidate);check($runtime->db->one('SELECT id FROM system_state WHERE id=1')!==null);
  $errors=[deniedSql(fn()=>$runtime->db->run('CREATE TABLE forbidden_privilege_probe (id INT PRIMARY KEY)')),deniedSql(fn()=>$runtime->db->run('DELETE FROM audit_events WHERE id=-1')),deniedSql(fn()=>$runtime->db->run('DELETE FROM invoice_snapshots WHERE id=-1'))];
  $data=$candidate;$a=$runtime;$db=$runtime->db;$evidence['sample_application_privileges']=['grant_statements'=>$count,'subsequent_operational_tests'=>'separate sample runtime principal','forbidden_operations_mysql_errors'=>$errors];return $evidence['sample_application_privileges'];
 });
 check(($data['config']['DB_USER']??'root')!=='root','Runtime grant setup failed; dependent workflow tests stopped.');
 test('Legacy non-owner administrator gains no owner authority; MySQL IDs remain unchanged',function()use($a,$seed){
  foreach(['cashier'=>2,'lead'=>3,'kitchen'=>4,'admin'=>1]as $name=>$role){$u=$a->gate->user($seed['users'][$name]);equal((int)$u['role_id'],$role);equal($u['role'],'lead');}
  $u=$a->gate->user($seed['users']['admin']);denied(fn()=>$a->gate->owner([...$u,'role'=>'owner','is_owner'=>1,'factor_at'=>$a->clock->now()]),'FORBIDDEN');return ['stored_role_ids_preserved'=>true,'client_owner_forgery'=>'rejected'];
 });
 test('Native MySQL foreign keys and CHECK constraints reject invalid records',function()use($db,$seed){
  $errors=[];foreach([fn()=>$db->insert('sales_invoices',['payment_id'=>9999999,'invoice_number'=>'INVALID-TEST','total_amount_due'=>1,'issued_at'=>gmdate('Y-m-d H:i:s')]),fn()=>$db->run('UPDATE inventory_items SET current_stock=-1 WHERE id=?',[$seed['inventory_id']]),fn()=>$db->insert('inventory_counts',['inventory_id'=>$seed['inventory_id'],'inventory_version'=>1,'expected_stock'=>1,'counted_stock'=>-1,'variance'=>-2,'submission_key'=>Crypto::token(),'recorded_by'=>$seed['users']['lead'],'counted_at'=>gmdate('Y-m-d H:i:s')])]as $fn){try{$fn();throw new RuntimeException('Invalid database record accepted');}catch(PDOException $e){$errors[]=(int)($e->errorInfo[1]??0);}}
  equal($errors,[1452,3819,3819]);return ['mysql_error_codes'=>$errors];
 });
 $order=$a->pos->create($op,['items'=>[['menu_item_id'=>$seed['menu_id'],'quantity'=>2]],'submission_key'=>Crypto::token()]);
 $paymentData=['id'=>$order['id'],'version'=>1,'target'=>'order','amount'=>'20.00','method'=>'cash','submission_key'=>Crypto::token()];
 test('Insufficient payment rolls back all financial and stock effects under InnoDB',function()use($a,$db,$op,$paymentData){
  $tables=['payments','customer_orders','inventory_items','inventory_transactions','financial_entries','audit_events'];$before=snapshot($db,$tables);denied(fn()=>$a->pos->pay($op,[...$paymentData,'amount'=>'0.01']),'INSUFFICIENT_PAYMENT');equal(snapshot($db,$tables),$before);return ['partial_financial_writes'=>0];
 });
 test('Two concurrent payment submissions create one payment, ledger entry and stock deduction',function()use($a,$db,$data,$op,$paymentData,$seed,&$newPayment,&$evidence){
  $beforeStock=(int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'];$r=parallel($data,$op,'pay',$paymentData);equal((int)$r[0]['payment_id'],(int)$r[1]['payment_id']);equal(count(array_filter($r,fn($x)=>$x['replayed'])),1);$newPayment=(int)$r[0]['payment_id'];
  equal((int)$db->one('SELECT COUNT(*) AS n FROM payments WHERE order_id=?',[$paymentData['id']])['n'],1);equal((int)$db->one('SELECT COUNT(*) AS n FROM financial_entries WHERE payment_id=?',[$newPayment])['n'],1);equal((int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'],$beforeStock-20000);
  $evidence['payment_race']=['concurrent_processes'=>2,'payment_rows'=>1,'ledger_rows'=>1,'stock_delta_q4'=>-20000,'replayed_responses'=>1];return $evidence['payment_race'];
 });
 check(isset($newPayment),'Concurrent payment failed; dependent invoice tests stopped.');
 test('Two concurrent invoice requests produce one immutable invoice snapshot',function()use($db,$data,$op,$newPayment,&$evidence){
  $r=parallel($data,$op,'invoice',['payment_id'=>$newPayment]);equal((int)$r[0]['invoice_id'],(int)$r[1]['invoice_id']);equal(count(array_filter($r,fn($x)=>$x['replayed'])),1);$id=(int)$r[0]['invoice_id'];equal((int)$db->one('SELECT COUNT(*) AS n FROM sales_invoices WHERE payment_id=?',[$newPayment])['n'],1);equal((int)$db->one('SELECT COUNT(*) AS n FROM invoice_snapshots WHERE id=?',[$id])['n'],1);$evidence['invoice_race']=['concurrent_processes'=>2,'invoice_rows'=>1,'snapshots'=>1];return $evidence['invoice_race'];
 });
 test('Two concurrent stock receipt submissions post one purchase and one movement',function()use($db,$data,$op,$seed,&$evidence){
  $before=(int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'];$payload=['inventory_id'=>$seed['inventory_id'],'quantity'=>'5.0000','reference'=>'UPGRADE-PARALLEL-RECEIPT','submission_key'=>Crypto::token()];$r=parallel($data,$op,'receive',$payload);equal((int)$r[0]['id'],(int)$r[1]['id']);equal(count(array_filter($r,fn($x)=>$x['replayed']??false)),1);equal((int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'],$before+50000);equal((int)$db->one('SELECT COUNT(*) AS n FROM purchases WHERE submission_key=?',[$payload['submission_key']])['n'],1);equal((int)$db->one('SELECT COUNT(*) AS n FROM inventory_transactions WHERE source_key=?',['purchase:'.$r[0]['id']])['n'],1);$evidence['receiving_race']=['concurrent_processes'=>2,'purchases'=>1,'movements'=>1,'stock_delta_q4'=>50000];return $evidence['receiving_race'];
 });
 test('Lead PIN records physical counts without rewriting stock and rejects stale versions',function()use($a,$db,$op,$seed){
  $item=$db->record('inventory_items',$seed['inventory_id']);$payload=['inventory_id'=>$item['id'],'version'=>$item['record_version'],'counted_quantity'=>Decimal::format((int)$item['current_stock']-10000,4),'notes'=>'Synthetic counted one less','submission_key'=>Crypto::token()];$r=$a->inventory->count($op,$payload);equal($r['variance_q4'],-10000);equal($db->record('inventory_items',$item['id']),$item);equal($a->inventory->count($op,$payload)['replayed'],true);denied(fn()=>$a->inventory->count($op,[...$payload,'notes'=>'Changed count']),'IDEMPOTENCY_CONFLICT');
  $a->inventory->receive($op,['inventory_id'=>$item['id'],'quantity'=>'1.0000','reference'=>'UPGRADE-STALE-COUNT-RECEIPT','submission_key'=>Crypto::token()]);denied(fn()=>$a->inventory->count($op,[...$payload,'submission_key'=>Crypto::token()]),'STALE_RECORD');return ['immutable_count_rows'=>1,'automatic_stock_adjustment'=>false,'stale_version'=>'rejected'];
 });
 test('Same Lead PIN completes preserved Unli initial kitchen work, refill, session and release',function()use($a,$db,$op,$seed){
  $stock=(int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'];foreach(['in_progress','ready','served']as $status){$b=$db->record('initial_batches',$seed['batch_id']);$a->sessions->updateInitial($op,['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status,'handoff_confirmed'=>true]);}
  $s=$db->record('dining_sessions',$seed['session_id']);equal(strtotime($s['deadline'])-strtotime($s['start_time']),7200);$r=$a->sessions->logRefill($op,['session_id'=>$s['id'],'flavors'=>[['flavor_id'=>$seed['flavor_id'],'pieces'=>4]],'submission_key'=>Crypto::token()]);
  foreach(['in_progress','completed']as $status){$q=$db->record('refill_requests',$r['id']);$a->sessions->updateRefill($op,['id'=>$q['id'],'version'=>$q['record_version'],'status'=>$status]);}
  equal((int)$db->record('inventory_items',$seed['inventory_id'])['current_stock'],$stock-100000);$s=$db->record('dining_sessions',$seed['session_id']);$a->sessions->end($op,['id'=>$s['id'],'version'=>$s['record_version'],'confirmed'=>true]);$s=$db->record('dining_sessions',$s['id']);$a->sessions->release($op,['id'=>$s['id'],'version'=>$s['record_version'],'group_departed'=>true]);equal($db->record('dining_tables',$seed['table_id'])['status'],'available');return ['initial_pieces'=>6,'refill_pieces'=>4,'timer_seconds'=>7200,'table'=>'released'];
 });
 test('Lead PIN reports and closes a balanced day; stored closing snapshot remains stable',function()use($a,$db,$op,$seed,&$evidence){
  $r=$a->reports->report($op,['type'=>'sales','from'=>$a->clock->date(),'to'=>$a->clock->date()]);check(count($r['rows'])>0);$preview=$a->reports->previewClose($op,$seed['day_id']);$day=$db->record('business_days',$seed['day_id']);
  $a->reports->close($op,['day_id'=>$day['id'],'version'=>$day['record_version'],'counted_cash'=>Decimal::format($preview['expected_cash']),'variance_reason'=>'','snapshot_hash'=>$preview['snapshot_hash'],'confirm'=>true]);$closed=$db->record('business_days',$day['id']);equal($closed['status'],'closed');equal((int)$closed['variance'],0);$saved=$a->reports->previewClose($op,$day['id']);equal($saved,$a->reports->previewClose($op,$day['id']));equal(hash('sha256',$closed['snapshot_json']),$closed['snapshot_digest']);equal((int)$db->one('SELECT COUNT(*) AS n FROM payments WHERE reporting_locked=0')['n'],0);$evidence['closing']=['expected_cash_centavos'=>$preview['expected_cash'],'variance_centavos'=>0,'approval_needed_for_balanced_close'=>false];return $evidence['closing'];
 });
 test('Sample worker grants validate queue access and deny passwords/financial writes',function()use($admin,$schema,$data,$a,$kp,&$mailDir,&$worker,&$testUsers,&$evidence){
  $user='ec_ipoms_test_mail_'.bin2hex(random_bytes(6));$password=bin2hex(random_bytes(24));$admin->exec('CREATE USER '.$admin->quote($user)."@'localhost' IDENTIFIED BY ".$admin->quote($password));$testUsers[]=$user;$count=sampleGrants($admin,$schema,$user,'ec_ipoms_mail');
  $dbConfig=new Config([...$data['config'],'DB_USER'=>$user,'DB_PASSWORD'=>$password]);$workerDb=new Database(new PdoDriver($dbConfig));$mailDir=sys_get_temp_dir().'/ecipoms-mysql-mail-'.bin2hex(random_bytes(6));$wcfg=new Config(['OUTBOX_PRIVATE_KEY'=>base64_encode(sodium_crypto_box_secretkey($kp)),'MAIL_TRANSPORT'=>'file','MAIL_SINK_DIR'=>$mailDir]);$worker=new MailWorker($workerDb,$a->config,$wcfg,$a->clock);equal($worker->check()['configuration'],'valid');check($worker->status()['due']>0);
  $errors=[deniedSql(fn()=>$workerDb->rows('SELECT password_hash FROM staff WHERE id=1')),deniedSql(fn()=>$workerDb->run('UPDATE payments SET reporting_locked=reporting_locked WHERE id=-1')),deniedSql(fn()=>$workerDb->run('DELETE FROM email_outbox WHERE id=?',['no-such-test-id']))];
  $evidence['sample_worker_privileges']=['grant_statements'=>$count,'key_and_epoch_check'=>'passed','queue_status'=>'passed','password_read_financial_write_delete_mysql_errors'=>$errors];return $evidence['sample_worker_privileges'];
 });
 test('Restricted MySQL worker processes preserved encrypted messages through private file sink only',function()use(&$worker,&$mailDir){
  check(isset($worker),'Restricted worker setup failed');$r=$worker->run(200);check($r['accepted']>0);equal($r['failed'],0);equal($r['retry'],0);check(count(glob($mailDir.'/*.eml')?:[])===$r['accepted']);return [...$r,'transport'=>'private_file_sink','smtp_tested'=>false];
 });
 test('Audit chain and stock reconciliation remain valid after upgraded MySQL workflows',function()use($a,$op,$db,$seed,$before,&$evidence){
  $audit=$a->audit->verify();check($audit['events']>count($before['audit_events']));equal($a->inventory->reconcile($op),[]);$legacy=$db->record('invoice_snapshots',$seed['invoice_id']);equal($legacy,$before['invoice_snapshots'][0]);$evidence['final_audit_events']=$audit['events'];return ['audit_events'=>$audit['events'],'inventory_discrepancies'=>0,'legacy_invoice_bytes'=>'unchanged'];
 });
 $summary=['server_version'=>$version,'php_version'=>PHP_VERSION,'schema'=>$schema,'synthetic_only'=>true,'baseline_version'=>'0.3.0','target_version'=>'0.4.0','pdo_emulated_prepares'=>false,'factor_provider'=>'TestFactors; physical hardware assertions not exercised','evidence'=>$evidence];
}catch(Throwable $e){$failed++;$tests[]=['name'=>'Harness setup or dependency','status'=>'FAIL','class'=>get_class($e),'error'=>$e->getMessage()];echo 'FAIL harness: '.$e->getMessage()."\n";}
finally{
 if(isset($mailDir)&&is_dir($mailDir)){foreach(glob($mailDir.'/*.eml')?:[]as $file)unlink($file);rmdir($mailDir);}
 if($admin){foreach($testUsers as $user){check(preg_match('/^ec_ipoms_test_(app|mail)_[a-f0-9]+$/D',$user)===1,'Refusing to drop a non-test principal');$admin->exec('DROP USER IF EXISTS '.$admin->quote($user)."@'localhost'");}$summary['test_principals_removed']=count($testUsers);}
 if($admin&&$schemaCreated&&preg_match('/^ec_ipoms_test_[a-f0-9]+$/D',$schema)){$admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`');$summary['test_schema_removed']=true;}
 $out=['generated_at'=>gmdate(DATE_ATOM),'passed'=>count($tests)-$failed,'failed'=>$failed,'tests'=>$tests,...$summary,'limitations'=>['Only an isolated MySQL 8.x local socket server with synthetic records was used.','The sample application and worker database grants were applied to temporary principals on this server; actual deployment principals, OS file permissions and MySQL 8.4 were not verified.','No production database, restore drill, actual cashier device, Gmail credentials/delivery, real owner hardware key or Windows scheduler was tested.','The concurrent cases use two independent PHP/PDO processes and are not a sustained multi-terminal load test.']];
 file_put_contents(__DIR__.'/mysql-results.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo $out['passed'].'/'.count($tests)." passed\n";
}
exit($failed?1:0);
