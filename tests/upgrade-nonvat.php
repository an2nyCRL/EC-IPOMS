<?php
declare(strict_types=1);
/** Focused real-CLI upgrade integration with disposable PDO SQLite databases. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Application;
use Eclissi\Core\{Config,Crypto,Decimal};
use Eclissi\Tools\CafeCatalogUpgrade;
use EclissiTests\{Fixture,TestFactors};

$nuRoot=dirname(__DIR__);
$nuPhp=getenv('ECIPOMS_PHP')?:PHP_BINARY;
$nuOutput=getenv('ECIPOMS_NONVAT_UPGRADE_QA_DIR')?:sys_get_temp_dir().'/ecipoms-nonvat-upgrade-qa';
if(!is_dir($nuOutput))mkdir($nuOutput,0700,true);
$nuResults=[];$nuOutputs=[];
function nuAssert(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function nuSame(mixed $a,mixed $b,string $why):void {nuAssert($a===$b,$why);}
function nuCase(string $name,callable $run):void {
    global $nuResults;
    try{$run();$nuResults[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}
    catch(Throwable $e){$nuResults[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: {$e->getMessage()}\n";}
}
function nuRemove(string $path):void {
    if(is_dir($path)&&!is_link($path)){foreach(scandir($path)as $name)if($name!=='.'&&$name!=='..')nuRemove($path.'/'.$name);rmdir($path);}
    elseif(file_exists($path)||is_link($path))unlink($path);
}
/** Exact persisted v0.6.0 summary shape, not a new tax-registration assertion. */
function nuOldSummary(array $base):array {
    foreach(['tin','branch_code','permit_reference','permit_date','machine_id','machine_serial','accreditation_reference','accreditation_date','accreditation_valid_until','supplier_name','supplier_address','supplier_tin']as $key)$base[$key]='';
    return [...$base,'version'=>'billing-2','mode'=>'demo','document_kind'=>'customer_summary',
        'business_name'=>'Eclissi Cafe and Unlimited Wings','trade_name'=>'Eclissi Cafe',
        'business_address'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600',
        'tax_status'=>'unconfirmed','tax_calculation'=>'unconfirmed_no_vat_assumption',
        'tax_assumption_note'=>'Tax registration is unconfirmed. Presentation calculations use no VAT and apply 20% to the eligible Senior Citizen or PWD portion. Confirm the actual tax treatment before business use.',
        'customer_summary_version'=>'simple-0.6.0','currency'=>'PHP','vat_registered'=>0,'vat_rate_bps'=>0,
        'registration_reviewed'=>false,'defense_sample'=>false,'withholding_supported'=>false,'electronic_reporting_implemented'=>false,
        'configuration_issues'=>[],'business_details_source'=>'Business name, trade name and address supplied by the project team; tax registration not confirmed.',
        'footer_note'=>'Retain this existing café footer ₱.' ];
}
function nuRows(Fixture $f):array {
    $out=[];
    foreach($f->app->db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $table){
        $name=$table['name'];$out[$name]=$f->app->db->rows('SELECT * FROM `'.$name.'` ORDER BY rowid');
    }
    return $out;
}
function nuPreserved(array $before,array $after,array $allowed=[]):void {
    foreach($before as $table=>$rows)if(!in_array($table,$allowed,true))nuSame($after[$table]??null,$rows,'Historical table changed: '.$table);
}
function nuCli(string $config,string $command):array {
    global $nuRoot,$nuPhp;
    $pipes=[];$process=proc_open([$nuPhp,$nuRoot.'/bin/console.php',$command,'--config='.$config],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$nuRoot);
    nuAssert(is_resource($process),'Could not execute actual console.');
    $out=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
    nuAssert($code===0,'Actual '.$command.' failed: '.trim($out.' '.$error));
    nuSame(trim($error),'','Unexpected console stderr.');
    return json_decode($out,true,64,JSON_THROW_ON_ERROR);
}
function nuSale(Fixture $f,string $label,int $price):void {
    $a=$f->app;$menu=$a->db->insert('menu_items',['name'=>$label,'category'=>'Retained custom menu','price'=>$price,'is_unli'=>0,'stock_tracked'=>0]);
    $order=$a->pos->create($f->actor('lead'),['items'=>[['menu_item_id'=>$menu,'quantity'=>1]],'submission_key'=>Crypto::token()]);
    $row=$a->db->record('customer_orders',$order['id']);
    $pay=$a->pos->pay($f->actor('lead'),['target'=>'order','id'=>$order['id'],'version'=>$row['record_version'],'method'=>'cash','amount'=>Decimal::format((int)$row['total_amount']),'submission_key'=>Crypto::token()]);
    $a->pos->invoice($f->actor('lead'),$pay['payment_id']);
}
function nuFixture(string $stage,string $kind):array {
    $directory=sys_get_temp_dir().'/ecipoms-nonvat-cli-'.bin2hex(random_bytes(8));mkdir($directory,0700);
    $dbFile=$directory.'/retained.sqlite';$f=new Fixture($dbFile);$a=$f->app;
    $cfg=new Config([...$a->config->all(),'DB_DSN'=>'sqlite:'.$dbFile,'APP_ENV'=>'development',
        'BUSINESS_NAME'=>'Eclissi Cafe and Unlimited Wings','BUSINESS_TRADE_NAME'=>'Eclissi Cafe',
        'BUSINESS_ADDRESS'=>'Roofdeck, Abanao Square Mall, Abanao Street, Baguio City, 2600','INVOICE_PREFIX'=>'KEEP']);
    $f->app=$a=new Application($cfg,$a->db,$f->clock,new TestFactors());
    if(in_array($kind,['known_defense','changed_defense'],true)){
        $a->billingSettings->loadDefense($f->actor('owner1'),['version'=>0]);
        $legacy=$a->billing->profile();$legacy['footer_note']='Retain this existing café footer ₱.';
        if($kind==='changed_defense')$legacy['machine_id']='CUSTOM-PRESERVED-MACHINE';
        $a->db->update('billing_settings',1,['payload'=>Crypto::canonical($legacy)]);
    }else $a->billingSettings->save($f->actor('owner1'),['version'=>0,'mode'=>'demo','business_name'=>'Historical synthetic VAT fixture',
        'business_address'=>'Original retained address','vat_registered'=>true,'invoice_prefix'=>'KEEP','series_start'=>400,'series_end'=>99999,'invoice_padding'=>6]);
    $a->reports->open($f->actor('lead'),['opening_float'=>'0']);nuSale($f,'Historical VAT sale',112000);
    if($kind==='unknown'||$kind==='custom'){
        $old=nuOldSummary($a->billing->profile());
        if($kind==='custom')$old['business_address']='Existing custom branch address';
        $a->db->update('billing_settings',1,['payload'=>Crypto::canonical($old),'record_version'=>2]);
        nuSale($f,'Historical unconfirmed summary',44900);
    }elseif($kind==='registered'){
        $old=$a->billing->profile();$old['mode']='verified';$old['registration_reviewed']=true;
        // A synthetic persisted registered profile tests preservation, not activation.
        $a->db->update('billing_settings',1,['payload'=>Crypto::canonical($old)]);
    }elseif($kind==='none')$a->db->run('DELETE FROM billing_settings');
    if($stage==='008')CafeCatalogUpgrade::run($a);
    // The disposable prior-schema fixture must not retain a later applied migration marker.
    foreach(['inventory_usage_entries','inventory_item_setup','menu_availability_notes']as $table)$a->db->run('DROP TABLE `'.$table.'`');
    $a->db->run("DELETE FROM schema_migrations WHERE id='009_manual_inventory'");
    $a->db->run('DELETE FROM catalog_setup_runs WHERE source_key=?',[Eclissi\Tools\ManualInventorySetup::SOURCE_KEY]);
    if($stage!=='008'){
        // These freshly generated 008 tables are empty; remove only from this disposable fixture.
        foreach(['purchase_receipt_images','purchase_receiving_details','supplier_name_keys','catalog_setup_runs']as $table){
            nuSame((int)$a->db->one('SELECT COUNT(*) AS n FROM `'.$table.'`')['n'],0,'Unexpected disposable 008 content.');
            $a->db->run('DROP TABLE `'.$table.'`');
        }
        $a->db->run("DELETE FROM schema_migrations WHERE id='008_simple_operations'");
    }
    $config=$directory.'/preserved-app.env';
    file_put_contents($config,implode("\n",array_map(fn($key)=>$key.'='.$cfg->all()[$key],array_keys($cfg->all())))."\n");chmod($config,0600);
    return [$f,$directory,$config];
}

foreach([
    ['008','unknown','Existing 008 exact v0.6.0 summary converts once; paid VAT and unconfirmed records stay unchanged',true],
    ['007','none','Prior 007 with no saved profile adds 008/009 and initializes the supplied non-VAT summary',true],
    ['007','known_defense','Prior 007 exact shipped fictional defense VAT profile converts without rewriting its paid record',true],
    ['007','changed_defense','Prior 007 changed defense profile is preserved with a review-needed result',false],
    ['007','vat','Prior 007 custom VAT profile is preserved with a review-needed result',false],
    ['008','custom','Existing 008 custom summary identity is preserved with a review-needed result',false],
    ['008','registered','Existing 008 registered profile is preserved with a review-needed result',false],
]as [$stage,$kind,$label,$applied])nuCase($label,function()use($stage,$kind,$applied){
    global $nuOutputs;
    [$f,$directory,$config]=nuFixture($stage,$kind);
    try{
        $configBefore=file_get_contents($config);$before=nuRows($f);$fileHash=hash_file('sha256',$directory.'/retained.sqlite');
        $check=nuCli($config,'upgrade-check');nuSame($check['installation'],'existing','Existing target was not recognized.');
        nuSame($check['pending_migrations'],$stage==='007'?['008_simple_operations','009_manual_inventory']:['009_manual_inventory'],'Wrong forward migration plan.');
        nuSame(hash_file('sha256',$directory.'/retained.sqlite'),$fileHash,'Read-only preflight changed database bytes.');
        nuCli($config,'migrate');$migrated=nuRows($f);nuPreserved($before,$migrated,['schema_migrations']);
        // Only new tables and migration bookkeeping may be added; every pre-existing row was checked above.
        $result=nuCli($config,'prepare-cafe');$summary=$result['customer_summary'];$nuOutputs[$stage.'-'.$kind]=$result;
        nuSame($summary['applied'],$applied,'Unexpected summary upgrade result.');
        if($applied){
            nuSame($summary['profile']['tax_status'],'non_vat','Non-VAT confirmation was not saved.');
            nuSame($summary['profile']['customer_summary_version'],'simple-0.6.1','Wrong summary version.');
            nuSame($summary['profile']['vat_registered'],0,'VAT flag changed unexpectedly.');
            nuSame($summary['profile']['vat_rate_bps'],0,'VAT rate changed unexpectedly.');
            nuSame($summary['profile']['registration_reviewed'],false,'BIR registration was falsely asserted.');
            if(in_array($kind,['unknown','known_defense'],true)){
                nuSame($summary['profile']['footer_note'],'Retain this existing café footer ₱.','Existing footer changed.');
                $old=json_decode($before['billing_settings'][0]['payload'],true);
                foreach(['series_id','invoice_prefix','series_start','series_end','invoice_padding']as $key)nuSame($summary['profile'][$key],$old[$key],'Saved series setting changed: '.$key);
            }
        }else{
            nuSame($summary['skipped'],true,'Preserve result missing.');nuSame($summary['review_needed'],true,'Review-needed result missing.');
            nuSame(nuRows($f)['billing_settings'],$before['billing_settings'],'Conflicting profile changed.');
        }
        $after=nuRows($f);
        // First supplied-menu preparation on 007 can add definitions but must retain financial/identity data.
        $allowed=['schema_migrations','billing_settings','system_state','audit_events','catalog_setup_runs'];
        if($stage==='007'){
            $definitions=['menu_items','menu_item_profiles','flavors','flavor_profiles','menu_categories','service_portions','inventory_categories','inventory_items','stock_mappings'];
            foreach($definitions as $table)foreach($before[$table] as $row)nuAssert(in_array($row,$after[$table],true),'Existing definition changed: '.$table);
            $allowed=array_merge($allowed,$definitions);
        }
        nuPreserved($before,$after,$allowed);
        nuSame(file_get_contents($config),$configBefore,'Preserved private profile or key bytes changed.');
        nuCli($config,'audit-check');$auditChecked=nuRows($f);nuSame($auditChecked,$after,'Audit check mutated data.');
        $again=nuCli($config,'prepare-cafe');$nuOutputs[$stage.'-'.$kind.'-repeat']=$again;
        if($applied)nuSame($again['customer_summary']['replayed'],true,'Repeat was not recognized.');
        else nuSame($again['customer_summary']['review_needed'],true,'Repeated conflict no longer requests review.');
        nuSame(nuRows($f),$after,'Repeated prepare-cafe wrote records or changed history.');
        nuSame(file_get_contents($config),$configBefore,'Repeated prepare-cafe changed configuration.');
    }finally{nuRemove($directory);}
});

foreach(['sh','ps1']as $extension)nuCase('Fresh '.$extension.' setup keeps prepare-cafe between owner creation and LAN configuration',function()use($extension){
    global $nuRoot;
    $source=file_get_contents($nuRoot.'/setup-fresh.'.$extension);
    $owner=strpos($source,"'seed-demo-owner'");if($owner===false)$owner=strpos($source,' seed-demo-owner ');
    $prepare=strpos($source,"'prepare-cafe'");if($prepare===false)$prepare=strpos($source,' prepare-cafe ');
    $lan=strpos($source,"'configure-lan'");if($lan===false)$lan=strpos($source,' configure-lan ');
    nuAssert($owner!==false&&$prepare!==false&&$lan!==false&&$owner<$prepare&&$prepare<$lan,'Fresh preparation command order changed.');
    nuAssert(str_contains($source,'menu was prepared automatically'),'Fresh setup footer still directs manual menu import.');
    nuAssert(!str_contains($source,'import the supplied cafe menu')&&!str_contains($source,'Import the supplied cafe menu'),'Obsolete menu import instruction remains.');
});

$nuFailed=count(array_filter($nuResults,fn($r)=>!$r['pass']));
$nuReport=['suite'=>'v0.6.1 focused real-CLI upgrade integration','php'=>PHP_VERSION,'database'=>'PDO SQLite disposable synthetic fixtures',
    'passed'=>count($nuResults)-$nuFailed,'failed'=>$nuFailed,'total'=>count($nuResults),'checks'=>$nuResults,
    'scope'=>'Actual upgrade-check, migrate, prepare-cafe and audit-check child processes against 007-shaped and current 008 SQLite fixtures. Paid VAT invoices and unconfirmed summaries, numbering, credentials, private profile/key bytes and replay behavior are checked. Owner authentication during fixture creation uses TestFactors. Fresh setup ordering is source inspection. No Docker/MySQL engine, Windows filesystem, SMTP delivery or registered tax status is tested.'];
file_put_contents($nuOutput.'/upgrade-nonvat-cli-results.json',json_encode($nuReport,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
file_put_contents($nuOutput.'/prepare-cafe-contract-results.json',json_encode($nuOutputs,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");
echo "\n".$nuReport['passed'].'/'.$nuReport['total']." passed.\n";exit($nuFailed?1:0);
