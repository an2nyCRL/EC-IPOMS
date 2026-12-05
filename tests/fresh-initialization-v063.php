<?php
declare(strict_types=1);
/** Actual fresh-install CLI commands against disposable native PDO SQLite databases.
 * ECIPOMS_TEST_PHP may name an installed PHP wrapper when extensions require one.
 * No generated credentials, databases or live mail configuration are retained.
 */
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Database,PdoDriver,Problem};
use Eclissi\Modules\{Billing,DefenseSetup};
use Eclissi\Security\DemoOwner;
use Eclissi\Tools\Installer;

if(!extension_loaded('pdo_sqlite')||!extension_loaded('intl')){fwrite(STDERR,"Native PDO SQLite and intl are required.\n");exit(2);}
$source=dirname(__DIR__);$checks=[];$roots=[];$commands=[];
$runner=getenv('ECIPOMS_TEST_PHP')?:PHP_BINARY;
function fiTest(string $name,callable $fn):void {global $checks;try{$fn();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function fiSame(mixed $a,mixed $b,string $why='Unexpected stored value'):void {if($a!==$b)throw new RuntimeException($why);}
function fiTrue(bool $value,string $why='Assertion failed'):void {if(!$value)throw new RuntimeException($why);}
function fiCount(Database $db,string $table):int {$db->identifier($table);return (int)$db->one('SELECT COUNT(*) AS n FROM '.$table)['n'];}
function fiStored(Database $db):array {$out=[];foreach($db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $r){$db->identifier($r['name']);$out[$r['name']]=Crypto::canonical($db->rows('SELECT * FROM '.$r['name'].' ORDER BY rowid'));}return $out;}
function fiCopy(string $from,string $to):void {if(is_dir($from)){if(!is_dir($to))mkdir($to,0700,true);foreach(new DirectoryIterator($from)as $entry)if(!$entry->isDot())fiCopy($entry->getPathname(),$to.'/'.$entry->getFilename());}elseif(!copy($from,$to))throw new RuntimeException('Cannot copy isolated test runtime.');}
function fiRemove(string $path):void {if(is_link($path)||is_file($path)){unlink($path);return;}if(is_dir($path)){foreach(new DirectoryIterator($path)as $entry)if(!$entry->isDot())fiRemove($entry->getPathname());rmdir($path);}}
function fiRun(string $root,string $command,int $expected=0):array {
    global $runner,$commands;
    $process=proc_open([$runner,$root.'/bin/console.php',$command,'--config='.$root.'/.env'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
    if(!is_resource($process))throw new RuntimeException('Cannot start CLI verification.');
    $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
    $data=json_decode($stdout,true,512,JSON_THROW_ON_ERROR);$commands[]=['command'=>$command,'expected_exit'=>$expected,'actual_exit'=>$code];
    if($code!==$expected)throw new RuntimeException('CLI '.$command.' returned '.($data['error']??'unexpected exit').' ('.$code.').');
    return $data;
}
function fiRoot():string {
    global $roots,$source;
    $root=sys_get_temp_dir().'/ecipoms-fresh063-'.bin2hex(random_bytes(10));mkdir($root,0700);$roots[]=$root;
    foreach(['app','database','config','bin','bootstrap.php','.env.example']as $path)fiCopy($source.'/'.$path,$root.'/'.$path);
    fiRun($root,'keys');$values=Config::load($root.'/.env')->all();
    $values['APP_ENV']='development';$values['APP_ORIGIN']='http://localhost:8088';$values['WEBAUTHN_RP_ID']='localhost';
    $values['DEMO_OWNER_SHOWCASE']='1';$values['DB_DSN']='sqlite:'.$root.'/fresh.sqlite';$values['DB_USER']='';$values['DB_PASSWORD']='';
    file_put_contents($root.'/.env',implode("\n",array_map(static fn($key)=>$key.'='.$values[$key],array_keys($values)))."\n");
    chmod($root.'/.env',0600);fiRun($root,'migrate');return $root;
}
function fiApp(string $root):Application {$cfg=Config::load($root.'/.env');return new Application($cfg,new Database(new PdoDriver($cfg)));}
function fiAccess(string $root):array {return json_decode(file_get_contents($root.'/storage/private/demo-access.json'),true,512,JSON_THROW_ON_ERROR);}
function fiOwnerAccess(string $root):array {return json_decode(file_get_contents($root.'/storage/private/demo-owner-access.json'),true,512,JSON_THROW_ON_ERROR);}
function fiLogin(Application $a,array $private,string $context):array {$login=$a->identity->login(['username'=>$private['username'],'password'=>$private['password']],$context,'native-local-fixture');return $a->identity->current($login['session_token'],$context);}
function fiPrivateHashes(string $root):array {$out=[];foreach(['.env','storage/private/worker.env','storage/private/backup-owner.env','storage/private/demo-access.json','storage/private/demo-owner-access.json']as $path)if(is_file($root.'/'.$path))$out[$path]=hash_file('sha256',$root.'/'.$path);return $out;}

try{
    $root=fiRoot();$seed=fiRun($root,'seed-demo');$ownerSeed=fiRun($root,'seed-demo-owner');$prepared=fiRun($root,'prepare-cafe');
    $a=fiApp($root);$db=$a->db;$access=fiAccess($root);$ownerPrivate=fiOwnerAccess($root);
    fiTest('Actual keys, migrate, seed-demo, seed-demo-owner and prepare-cafe CLI chain completes',function()use($db,$seed,$ownerSeed,$prepared):void {
        fiSame(fiCount($db,'schema_migrations'),9);fiSame((int)$db->one("SELECT COUNT(*) AS n FROM schema_migrations WHERE state='applied'")['n'],9);
        fiSame($seed['private_access_file'],'storage/private/demo-access.json');fiSame($ownerSeed['private_access_file'],'storage/private/demo-owner-access.json');
        fiTrue($prepared['customer_summary']['applied']);fiSame($prepared['catalog']['inventory_setup']['summary']['stock_added'],0);
    });
    fiTest('Fresh database has no orders, payments, diners, penalties, approvals, purchases or previous business days',function()use($db):void {
        foreach(['business_days','customer_orders','order_items','order_discounts','payments','financial_entries','financial_adjustments','sales_invoices','invoice_snapshots','invoice_buyers',
            'dining_sessions','dining_diners','initial_batches','refill_requests','leftover_penalties','approval_requests','approval_decisions','purchases','inventory_transactions','inventory_counts','inventory_usage_entries',
            'report_logs','invitations','registration_requests','authentication_sessions','authenticators','webauthn_challenges','email_challenges','email_outbox','customers','suppliers']as $table)
            fiSame(fiCount($db,$table),0,'Fresh installation unexpectedly contains '.$table);
        fiSame(fiCount($db,'dining_tables'),8);fiSame((int)$db->one("SELECT COUNT(*) AS n FROM dining_tables WHERE status='available' AND current_session_id IS NULL")['n'],8);
    });
    fiTest('Installer generates private individual Lead Operator credentials and exact demo-owner identity',function()use($a,$db,$root,$access,$ownerPrivate):void {
        fiSame(array_column($db->rows('SELECT username FROM staff ORDER BY id'),'username'),['employee1','employee2','demoowner']);
        fiSame(array_column($access,'username'),['employee1','employee2']);fiSame($ownerPrivate['username'],'demoowner');fiSame($ownerPrivate['hardware_authenticated'],false);
        foreach($access as $private){$u=$a->gate->user((int)$private['staff_id']);fiSame($u['role'],'lead');fiSame($u['profile_label'],'Lead Operator');fiTrue($a->crypto->passwordMatches($private['password'],$u['password_hash']));
            $pin=$db->record('pos_credentials',(int)$u['id']);fiTrue(password_verify($a->crypto->digest('pos-pin:'.$u['id'].':'.$private['pos_pin']),$pin['pin_hash']));fiSame(strlen($private['pos_pin']),6);}
        $owner=$a->gate->user(3);fiTrue(DemoOwner::account($a->config,$owner));fiSame($owner['role'],'owner');fiTrue($a->crypto->passwordMatches($ownerPrivate['password'],$owner['password_hash']));
        foreach(['.env','storage/private/demo-access.json','storage/private/demo-owner-access.json','storage/private/worker.env','storage/private/backup-owner.env']as $file)
            fiSame(fileperms($root.'/'.$file)&0777,0600,'Private credential/configuration permissions differ from 0600.');
        fiSame(fileperms($root.'/storage/private')&0777,0700);fiSame(fiCount($db,'pos_credentials'),2);
        $evidence=Crypto::canonical($db->rows('SELECT * FROM audit_events'));
        foreach([...$access,$ownerPrivate]as $private)fiTrue(!str_contains($evidence,$private['password']),'A generated password entered audit output.');
        foreach($access as $private)fiTrue(!str_contains($evidence,'"pos_pin":"'.$private['pos_pin'].'"'),'A PIN entered audit output.');
    });
    fiTest('All 91 supplied menu variants preserve their exact names, prices and package entitlements',function()use($db,$source):void {
        $menu=json_decode(file_get_contents($source.'/database/cafe_menu.json'),true,512,JSON_THROW_ON_ERROR);fiSame(count($menu['items']),91);
        foreach($menu['items']as $item){$rows=$db->rows('SELECT m.*,p.includes_rice,p.includes_drinks,p.includes_fries,p.student_rate,p.regular_menu_item_id,p.serving,p.temperature FROM menu_items m JOIN menu_item_profiles p ON p.menu_item_id=m.id WHERE m.name=?',[$item['name']]);
            fiSame(count($rows),1,'Supplied item missing or duplicated: '.$item['name']);$r=$rows[0];fiSame((int)$r['price'],(int)$item['price_pesos']*100,'Incorrect menu price: '.$item['name']);
            fiSame($r['status'],'available');fiSame((int)$r['stock_tracked'],0);fiSame($r['serving'],$item['serving']);
            if(!empty($item['is_unli'])){fiSame((int)$r['includes_rice'],1);fiSame((int)$r['includes_drinks'],1);fiSame((int)$r['includes_fries'],(int)$item['includes_fries']);fiSame((int)$r['student_rate'],(int)$item['student_rate']);
                if($item['student_rate']){$regular=$db->record('menu_items',(int)$r['regular_menu_item_id']);fiSame((int)$regular['price'],(int)$r['price']+5000);}}
        }
        fiSame(fiCount($db,'menu_items'),94);
    });
    fiTest('Exact wing, heat and fries choices and only the two statutory discount definitions are initialized',function()use($db,$source):void {
        $menu=json_decode(file_get_contents($source.'/database/cafe_menu.json'),true,512,JSON_THROW_ON_ERROR);
        foreach(['wing'=>'wing_flavors','heat'=>'extreme_heat_flavors','fries'=>'fries_flavors']as $family=>$key){$actual=array_column($db->rows('SELECT display_name FROM flavor_profiles WHERE family=? ORDER BY id',[$family]),'display_name');fiSame($actual,$menu[$key]);}
        fiSame(fiCount($db,'flavors'),19);fiSame($db->rows('SELECT kind,value,requires_validation FROM discounts ORDER BY kind'),[['kind'=>'pwd','value'=>2000,'requires_validation'=>1],['kind'=>'senior','value'=>2000,'requires_validation'=>1]]);
    });
    fiTest('Only the three previously authorized pitchers and limited temperature assumptions are added with provenance',function()use($db):void {
        $pitchers=$db->rows("SELECT m.name,m.price,p.serving,p.temperature,p.source_note FROM menu_items m JOIN menu_item_profiles p ON p.menu_item_id=m.id WHERE p.source_code LIKE 'classroom062-%' ORDER BY m.id");
        fiSame(count($pitchers),3);foreach(DefenseSetup::samples()['pitchers']as $i=>$expected){$p=$pitchers[$i];fiSame($p['name'],$expected['name']);fiSame((int)$p['price'],$expected['price']);fiSame($p['serving'],'pitcher');fiSame($p['temperature'],'cold');fiSame($p['source_note'],DefenseSetup::NOTICE);}
        foreach(DefenseSetup::samples()['temperatures']as $name=>$temperature)fiSame($db->one('SELECT p.temperature FROM menu_item_profiles p JOIN menu_items m ON m.id=p.menu_item_id WHERE m.name=?',[$name])['temperature'],$temperature);
    });
    fiTest('101 proposed purchased ingredient and packaging definitions start at zero without cooked rice or synthetic bottled stock',function()use($db,$source):void {
        $definitions=json_decode(file_get_contents($source.'/database/cafe_inventory.json'),true,512,JSON_THROW_ON_ERROR)['items'];fiSame(count($definitions),101);fiSame(fiCount($db,'inventory_items'),101);
        foreach($definitions as $definition){$r=$db->one('SELECT i.*,s.origin,s.note FROM inventory_items i JOIN inventory_item_setup s ON s.inventory_id=i.id WHERE i.name=?',[$definition['name']]);
            fiTrue($r!==null,'Missing purchased ingredient definition.');fiSame($r['unit'],$definition['unit']);fiSame((int)$r['current_stock'],0);fiSame((int)$r['reorder_level'],0);fiSame($r['origin'],'suggested');fiTrue($r['note']!=='');}
        foreach(['Cooked rice','Rice portions','Bottled drinks','Prepared iced tea','Plain fries']as $name)fiSame($db->one('SELECT id FROM inventory_items WHERE name=?',[$name]),null);
        foreach(['Uncooked rice','Frozen boba / tapioca pearls','Classic milk tea powder','Plastic cold-drink cups']as $name)fiTrue($db->one('SELECT id FROM inventory_items WHERE name=?',[$name])!==null);
        foreach(['stock_mappings','service_stock_mappings','inventory_transactions','purchases']as $table)fiSame(fiCount($db,$table),0);
    });
    fiTest('Customer-summary identity records owner-reported non-VAT status without inventing tax registration',function()use($a,$db):void {
        $p=$a->billing->profile();fiTrue(Billing::isCustomerSummary($p));fiTrue(Billing::hasCafeNonVatConfirmation($p));fiSame((int)$p['vat_registered'],0);fiSame((int)$p['vat_rate_bps'],0);
        fiSame($p['business_name'],'Eclissi Cafe and Unlimited Wings');fiSame($p['trade_name'],'Eclissi Cafe');fiSame($p['business_address'],'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600');
        foreach(['tin','branch_code','permit_reference','permit_date','machine_id','machine_serial','accreditation_reference','accreditation_date','accreditation_valid_until','supplier_name','supplier_address','supplier_tin']as $key)fiSame((string)($p[$key]??''),'','A tax/registration value was invented.');
        fiSame(fiCount($db,'invoice_sequences'),0);
    });
    fiTest('Repeating prepare-cafe and migrate preserves all initialized data and private credentials byte for byte',function()use($db,$root):void {
        $before=fiStored($db);$private=fiPrivateHashes($root);fiRun($root,'prepare-cafe');fiRun($root,'migrate');fiSame(fiStored($db),$before);fiSame(fiPrivateHashes($root),$private);
    });
    fiTest('Re-seeding an installed database is refused without changing accounts, history or credentials',function()use($db,$root):void {
        $before=fiStored($db);$private=fiPrivateHashes($root);$r=fiRun($root,'seed-demo',1);fiSame($r['error'],'NOT_EMPTY');$r=fiRun($root,'seed-demo-owner',1);fiSame($r['error'],'DEMO_EXISTS');fiSame(fiStored($db),$before);fiSame(fiPrivateHashes($root),$private);
    });
    $owner=null;$lead=null;$operator=null;
    fiTest('Fresh demo owner logs in and directly cancels order 1 without an approval or hardware request',function()use($a,$db,$ownerPrivate,&$owner):void {
        $owner=fiLogin($a,$ownerPrivate,'fresh-owner');fiSame($owner['scope'],'normal');fiSame($owner['factor_at'],null);fiSame($a->factors->ready($owner),false);
        $dashboard=$a->reports->dashboard($owner);fiSame($dashboard['business_day'],null);fiSame($dashboard['pending_orders'],0);
        $a->reports->open($owner,['opening_float'=>'0.00']);$menu=(int)$db->one("SELECT id FROM menu_items WHERE name='Beef Pares'")['id'];
        $order=$a->pos->create($owner,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);fiSame((int)$order['id'],1);
        $a->pos->edit($owner,['id'=>$order['id'],'version'=>1,'reason'=>'Customer no longer wants this unpaid order','confirm'=>true],true);
        fiSame($db->record('customer_orders',1)['status'],'cancelled');fiSame(fiCount($db,'approval_requests'),0);fiSame(fiCount($db,'webauthn_challenges'),0);fiSame(fiCount($db,'authenticators'),0);
    });
    fiTest('Both generated Lead passwords work and a real enrolled browser PIN session directly cancels order 2',function()use($a,$db,$access,&$owner,&$lead,&$operator):void {
        foreach($access as $i=>$private){$user=fiLogin($a,$private,'fresh-lead-'.$i);fiSame($user['role'],'lead');fiSame($user['scope'],'normal');if($i===0)$lead=$user;}
        $device=$a->terminals->enroll($owner,['label'=>'Native fresh-install fixture','confirm'=>true]);
        $session=$a->terminals->unlock($device['terminal_token'],['staff_id'=>$access[0]['staff_id'],'pin'=>$access[0]['pos_pin']],'fresh-terminal','native-fixture');
        $operator=$a->identity->current($session['session_token'],'fresh-terminal',false,['pos'],$device['terminal_token']);fiSame($operator['scope'],'pos');fiSame($operator['role'],'lead');
        $menu=(int)$db->one("SELECT id FROM menu_items WHERE name='Beef Pares'")['id'];$order=$a->pos->create($operator,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);fiSame((int)$order['id'],2);
        $a->pos->edit($operator,['id'=>$order['id'],'version'=>1,'reason'=>'Customer requested a different meal','confirm'=>true],true);
        fiSame($db->record('customer_orders',2)['status'],'cancelled');fiSame(fiCount($db,'approval_requests'),0);fiSame(fiCount($db,'webauthn_challenges'),0);
    });
    fiTest('Menu availability is manual, filters match their section, and zero stock does not block a non-VAT sale',function()use($a,$db,&$operator):void {
        $catalog=$a->catalog->menu($operator);fiSame($catalog['inventory_mode'],'manual');fiSame(count(array_filter($catalog['items'],static fn($r)=>$r['available_for_sale'])),94);fiSame($catalog['mappings'],[]);
        fiSame($catalog['filter_options']['temperatures']['Food'],[]);$temperatures=$catalog['filter_options']['temperatures']['Drinks'];sort($temperatures);fiSame($temperatures,['cold','hot']);
        fiTrue(!in_array('Pitchers',$catalog['filter_options']['categories']['Food'],true));fiTrue(in_array('Pitchers',$catalog['filter_options']['categories']['Drinks'],true));
        $before=$db->rows('SELECT * FROM inventory_items ORDER BY id');$menu=(int)$db->one("SELECT id FROM menu_items WHERE name='Beef Pares'")['id'];
        $order=$a->pos->create($operator,['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);fiSame((int)$order['id'],3);
        $payment=$a->pos->pay($operator,['target'=>'order','id'=>$order['id'],'version'=>1,'method'=>'cash','amount'=>'169.00','submission_key'=>Crypto::token()]);
        $receipt=$a->pos->invoice($operator,(int)$payment['payment_id']);$snapshot=json_decode($db->record('invoice_snapshots',(int)$receipt['invoice_id'])['payload'],true,512,JSON_THROW_ON_ERROR);
        fiSame($snapshot['document_kind'],'customer_summary');fiSame($snapshot['tax_status'],'non_vat');fiSame($snapshot['total_due'],16900);fiSame($snapshot['tax_totals']['vat_amount'],0);fiSame($snapshot['tax_totals']['non_vat_sales'],16900);
        fiSame($db->rows('SELECT * FROM inventory_items ORDER BY id'),$before);fiSame(fiCount($db,'inventory_transactions'),0);fiSame(fiCount($db,'purchases'),0);
    });
    fiTest('Preparing an already used installation preserves actual stock receiving, edited menu values and paid/cancelled history',function()use($a,$db,$root,&$lead):void {
        $stock=(int)$a->inventory->create($lead,['name'=>'Existing custom purchased ingredient','unit'=>'gram','reorder_level'=>'0'])['id'];
        $a->inventory->receive($lead,['inventory_id'=>$stock,'quantity'=>'12','purchase_date'=>$a->clock->date(),'supplier_name'=>'Synthetic fixture supplier','submission_key'=>Crypto::token()]);
        $item=$db->one("SELECT * FROM menu_items WHERE name='Beef Pares'");$db->update('menu_items',(int)$item['id'],['price'=>17000,'record_version'=>(int)$item['record_version']+1]);
        $before=fiStored($db);$private=fiPrivateHashes($root);fiRun($root,'prepare-cafe');fiRun($root,'migrate');fiSame(fiStored($db),$before);fiSame(fiPrivateHashes($root),$private);$a->audit->verify();
    });
    $faultRoot=fiRoot();$fault=fiApp($faultRoot);$faultDb=$fault->db;
    fiTest('Existing private credential files and links are never overwritten and cause no seed writes',function()use($faultRoot,$faultDb):void {
        $path=$faultRoot.'/storage/private/demo-access.json';file_put_contents($path,'preserved synthetic file');$before=fiStored($faultDb);
        fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'FILE_EXISTS');fiSame(file_get_contents($path),'preserved synthetic file');fiSame(fiStored($faultDb),$before);unlink($path);
        symlink($faultRoot.'/does-not-exist',$path);fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'FILE_EXISTS');fiTrue(is_link($path));fiSame(fiStored($faultDb),$before);unlink($path);
    });
    fiTest('A failed credential directory write rolls back employee, PIN, table, discount and audit records',function()use($faultRoot,$faultDb):void {
        $before=fiStored($faultDb);rename($faultRoot.'/storage/private',$faultRoot.'/storage/private.saved');file_put_contents($faultRoot.'/storage/private','synthetic blocked directory');
        try{fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'SETUP_ERROR');fiSame(fiStored($faultDb),$before);}
        finally{unlink($faultRoot.'/storage/private');rename($faultRoot.'/storage/private.saved',$faultRoot.'/storage/private');}
        fiTrue(!file_exists($faultRoot.'/storage/private/demo-access.json'));
    });
    fiTest('A database commit failure removes only the newly written access file and preserves earlier private keys',function()use($faultRoot,$faultDb):void {
        $faultDb->run('CREATE TABLE test_seed_commit (id INTEGER PRIMARY KEY, staff_id INTEGER REFERENCES staff(id) DEFERRABLE INITIALLY DEFERRED)');
        $faultDb->run("CREATE TRIGGER test_seed_commit_failure AFTER INSERT ON audit_events WHEN NEW.action='demo.seeded' BEGIN INSERT INTO test_seed_commit(id,staff_id) VALUES(1,-1); END");
        $before=fiStored($faultDb);$private=fiPrivateHashes($faultRoot);
        try{fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'SETUP_ERROR');fiSame(fiStored($faultDb),$before);fiSame(fiPrivateHashes($faultRoot),$private);fiTrue(!file_exists($faultRoot.'/storage/private/demo-access.json'));}
        finally{$faultDb->run('DROP TRIGGER test_seed_commit_failure');$faultDb->run('DROP TABLE test_seed_commit');}
    });
    fiTest('Sealed or already invited ownership setup is not converted into a demo installation',function()use($faultRoot,$faultDb,$fault):void {
        $faultDb->update('system_state',1,['bootstrap_complete'=>1]);$before=fiStored($faultDb);fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'NOT_EMPTY');fiSame(fiStored($faultDb),$before);$faultDb->update('system_state',1,['bootstrap_complete'=>0]);
        $id=$faultDb->insert('invitations',['token_hash'=>hash('sha256','isolated invitation fixture'),'email'=>'owner-fixture@example.test','email_key'=>'owner-fixture@example.test','role_id'=>1,'is_owner'=>1,'expires_at'=>$fault->clock->after(3600),'created_at'=>$fault->clock->now()]);
        $before=fiStored($faultDb);fiSame(fiRun($faultRoot,'seed-demo',1)['error'],'NOT_EMPTY');fiSame(fiStored($faultDb),$before);$faultDb->run('DELETE FROM invitations WHERE id=?',[$id]);
    });
    fiTest('Retry after the isolated filesystem and commit faults creates working generated credentials once',function()use($faultRoot,$faultDb,$fault):void {
        fiRun($faultRoot,'seed-demo');fiRun($faultRoot,'seed-demo-owner');$access=fiAccess($faultRoot);fiSame(fiCount($faultDb,'staff'),3);fiSame(fiCount($faultDb,'pos_credentials'),2);
        fiSame((int)$faultDb->one("SELECT COUNT(*) AS n FROM audit_events WHERE action='demo.seeded'")['n'],1);
        foreach($access as $private)fiTrue($fault->crypto->passwordMatches($private['password'],$faultDb->record('staff',(int)$private['staff_id'])['password_hash']));$fault->audit->verify();
    });
}catch(Throwable $e){$checks[]=['name'=>'Fresh initialization suite setup','pass'=>false,'error'=>$e->getMessage()];echo 'FAIL suite setup: '.$e->getMessage()."\n";}
finally{foreach($roots as $path)fiRemove($path);}
$failed=count(array_filter($checks,static fn($check)=>!$check['pass']));
$report=['suite'=>'v0.6.3 fresh initialization and generated-account operations','generated_at'=>gmdate(DATE_ATOM),'passed'=>count($checks)-$failed,'failed'=>$failed,'total'=>count($checks),
    'runtime'=>['php'=>PHP_VERSION,'database'=>'actual PdoDriver with native PDO SQLite','normalization'=>'native intl','factor_provider'=>'unchanged LibraryFactors; no synthetic factor provider','ffi_fallback'=>false],
    'source_sha256'=>array_combine(['Installer.php','Pos.php','cafe_menu.json','cafe_inventory.json'],array_map(static fn($p)=>hash_file('sha256',$source.'/'.$p),['app/Tools/Installer.php','app/Modules/Pos.php','database/cafe_menu.json','database/cafe_inventory.json'])),
    'scope'=>'Actual CLI keys → migrate → seed-demo → seed-demo-owner → prepare-cafe in disposable copied runtimes; private generated credentials, empty transaction history, 91 supplied variants plus 3 previously authorized pitchers, 19 flavors, 101 zero-stock purchased definitions, non-VAT customer summaries, owner/password/PIN direct cancellation, ordinary sale, idempotent preservation and seed filesystem/commit failures.',
    'cleanup'=>'All generated private credentials and disposable databases removed; no passwords or PINs included in this report.',
    'not_tested'=>['Live Docker startup or target MySQL','Windows or macOS native installation','Native browser or physical mobile/tablet access','SMTP or inbox delivery','Physical owner hardware authentication'],
    'cli_runs'=>$commands,'checks'=>$checks];
file_put_contents(__DIR__.'/fresh-initialization-v063-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['passed'=>$report['passed'],'failed'=>$failed,'total'=>$report['total']],JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
