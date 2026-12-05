<?php
declare(strict_types=1);
/** Actual connection-help method and gate with a read-only synthetic staff driver. No HTTP, database, factors or devices. */
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Driver,Problem};
use Eclissi\Http\Kernel;

final class RemoteHelpDriver implements Driver {
    public array $people=[];
    public function execute(string $sql,array $params=[]):array {
        if($sql==='SELECT * FROM `staff` WHERE id=?') $row=$this->people[$params[0]]??null;
        elseif($sql==='SELECT * FROM `roles` WHERE id=?') $row=['id'=>$params[0],'code'=>$params[0]===1?'administrator':'cashier'];
        else throw new RuntimeException('Unexpected database operation in read-only help test.');
        return ['rows'=>$row?[$row]:[],'count'=>$row?1:0];
    }
    public function lastId():int { throw new RuntimeException('No inserts permitted.'); }
    public function begin():void { throw new RuntimeException('No transaction permitted.'); }
    public function commit():void { throw new RuntimeException('No transaction permitted.'); }
    public function rollback():void { throw new RuntimeException('No transaction permitted.'); }
    public function dialect():string { return 'test'; }
}
$driver=new RemoteHelpDriver();
$base=['id'=>1,'role_id'=>1,'is_owner'=>1,'username'=>'demoowner','email_key'=>'demoowner@example.test','status'=>'active','email_verified_at'=>'2026-01-01 00:00:00','security_ready_at'=>'2026-01-01 00:00:00','quarantine_until'=>null,'access_version'=>1];
$driver->people=[1=>$base,2=>[...$base,'id'=>2,'is_owner'=>0,'role_id'=>3,'username'=>'lead','email_key'=>'lead@example.test'],3=>[...$base,'id'=>3,'username'=>'realowner','email_key'=>'real@example.test']];
$cfg=['APP_ENV'=>'development','BILLING_MODE'=>'demo','DEMO_OWNER_SHOWCASE'=>'1','DEMO_OWNER_LAN_SHOWCASE'=>'1','LAN_ENABLED'=>'1','REQUIRE_HTTPS'=>'1','APP_ORIGIN'=>'https://fixture.test-tailnet.ts.net','WEBAUTHN_RP_ID'=>'fixture.test-tailnet.ts.net','REMOTE_ENABLED'=>'1'];
$results=[];
function check(string $name,callable $f):void {global $results;try{$f();$results[]=['name'=>$name,'pass'=>true];}catch(Throwable $e){$results[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];}}
function requireTrue(bool $x):void {if(!$x)throw new RuntimeException('Assertion failed.');}
function helpFor(array $cfg,int $person=1):array {global $driver;$kernel=new Kernel(new Application(new Config($cfg),new Database($driver)));$method=new ReflectionMethod($kernel,'deploymentAccess');return $method->invoke($kernel,['id'=>$person,'scope'=>'normal','access_version'=>1]);}
check('remote connection help preserves exact canonical address and reports configuration only',function()use($cfg){$r=helpFor($cfg);requireTrue($r['url']===$cfg['APP_ORIGIN']&&$r['host']===$cfg['WEBAUTHN_RP_ID']&&$r['remote_configured']&&$r['https']&&$r['device_access_tested']===false);});
check('remote instructions cover internet, individual accounts and shared data without local CA installation',function()use($cfg){$s=implode(' ',helpFor($cfg)['steps']);requireTrue(str_contains($s,'internet connection')&&str_contains($s,'individual EC-IPOMS account')&&str_contains($s,'one installation and database')&&!str_contains($s,'root certificate')&&!str_contains($s,'same café network'));});
check('local LAN instructions remain available',function()use($cfg){$r=helpFor([...$cfg,'REMOTE_ENABLED'=>'0']);$s=implode(' ',$r['steps']);requireTrue(!$r['remote_configured']&&str_contains($s,'same café network')&&str_contains($s,'root certificate'));});
check('lifecycle explanation continues to require the host and closed operational work',function()use($cfg){$s=helpFor($cfg)['startup'];requireTrue(str_contains($s,'powered-off host')&&str_contains($s,'closed day')&&str_contains($s,'/control'));});
check('Lead Operator cannot retrieve owner-only connection settings',function()use($cfg){try{helpFor($cfg,2);}catch(Problem $e){requireTrue($e->type==='FORBIDDEN');return;}throw new RuntimeException('Expected owner denial.');});
check('remote help does not bypass real owner hardware freshness',function()use($cfg){try{helpFor($cfg,3);}catch(Problem $e){requireTrue($e->type==='REAUTH_REQUIRED');return;}throw new RuntimeException('Expected real-owner freshness denial.');});
$failed=count(array_filter($results,fn($x)=>!$x['pass']));
echo json_encode(['suite'=>'Remote connection help PHP','runtime'=>PHP_VERSION,'scope'=>'Actual private connection-help method and existing owner gate with read-only synthetic records. No live database, HTTP, QR renderer, hardware or browser.', 'passed'=>count($results)-$failed,'failed'=>$failed,'cases'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";
exit($failed?1:0);
