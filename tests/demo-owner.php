<?php
declare(strict_types=1);
// The CLI test fixture uses ASCII-only generated passwords. On minimal test hosts
// without php-intl, this stand-in is never loaded by the live application.
if (!class_exists('Normalizer')) { class Normalizer { public const FORM_C=4; public static function normalize(string $value, int $form):string { return $value; } } }
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
if(!extension_loaded('pdo_sqlite'))require_once __DIR__.'/SqliteFfiDriver.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,Migrator,Crypto,Problem};
use Eclissi\Tools\Installer;
use Eclissi\Security\DemoOwner;
use EclissiTests\{SqlitePdoDriver,SqliteFfiDriver,TestClock,TestFactors};

$tests=0;$failed=0;$testCases=[];
function test(string $name,callable $fn):void{
    global $tests,$failed,$testCases;$tests++;
    try{$fn();$testCases[]=['name'=>$name,'pass'=>true];echo "PASS: $name\n";}catch(Throwable $e){$failed++;$testCases[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo 'FAIL: '.$name.' : '.$e->getMessage()."\n";}
}
function must(bool $value,string $reason='Assertion failed'):void {if(!$value)throw new RuntimeException($reason);}
function blocked(callable $cb):void {try{$cb();}catch(Problem){return;}throw new RuntimeException('Unsafe operation succeeded.');}
$kp=sodium_crypto_box_keypair();
$cfg=['APP_ENV'=>'development','APP_ORIGIN'=>'http://localhost:8088','WEBAUTHN_RP_ID'=>'localhost','DEMO_OWNER_SHOWCASE'=>'1','BILLING_MODE'=>'demo','DEPLOYMENT_EPOCH'=>Crypto::token(),'BUSINESS_NAME'=>'Eclissi Cafe - Demonstration','BUSINESS_ADDRESS'=>'Demonstration environment','BILLING_PROFILE_VERSION'=>'demo-1','INVOICE_PREFIX'=>'DEMO','VAT_REGISTERED'=>'0'];
foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY'] as $k)$cfg[$k]=base64_encode(random_bytes(32));
$cfg['OUTBOX_PUBLIC_KEY']=base64_encode(sodium_crypto_box_publickey($kp));
$c=new Config($cfg);
$dir=sys_get_temp_dir().'/ecipoms-demo-owner-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$db=new Database(extension_loaded('pdo_sqlite')?new SqlitePdoDriver():new SqliteFfiDriver());
Migrator::migrate($db,$c);
$app=new Application($c,$db,new TestClock(),new TestFactors());
$seed=null;$owner=null;$credentials=null;
test('Demo owner showcase requires explicit local development flag and origin',function()use($cfg){
    must(DemoOwner::enabled(new Config($cfg)));
    foreach([['DEMO_OWNER_SHOWCASE'=>'0'],['APP_ENV'=>'production'],['APP_ENV'=>'test'],['APP_ORIGIN'=>'https://localhost:8088'],['APP_ORIGIN'=>'http://192.168.1.4:8088'],['BILLING_MODE'=>'verified'],['WEBAUTHN_RP_ID'=>'cafe.example.com']] as $change){
        must(!DemoOwner::enabled(new Config([...$cfg,...$change])),'Weak showcase guard: '.json_encode($change));
    }
});
test('Owner seeding is refused without an original local staff demo seed',function()use($app,$dir){
    blocked(fn()=>Installer::demoOwner($app,$dir));
});
test('Original v0.4.0 demo creates only two individual operational employees',function()use($app,$dir,&$seed){
    $seed=Installer::demo($app,$dir);
    must((int)$app->db->one('SELECT COUNT(*) AS n FROM staff')['n']===2);
    must((int)$app->db->one('SELECT COUNT(*) AS n FROM staff WHERE is_owner=1')['n']===0);
    must(is_file($dir.'/storage/private/demo-access.json'));
});
test('Local owner is created with a random private password without resetting the old records',function()use($app,$dir,&$owner,&$credentials){
    $oldInventory=$app->db->rows('SELECT * FROM inventory_items ORDER BY id');
    $oldStaff=$app->db->rows('SELECT * FROM staff ORDER BY id');
    $owner=Installer::demoOwner($app,$dir);
    $credentials=json_decode(file_get_contents($dir.'/storage/private/demo-owner-access.json'),true,512,JSON_THROW_ON_ERROR);
    must($credentials['username']==='demoowner'&&strlen($credentials['password'])>=25);
    must($credentials['hardware_authenticated']===false);
    must((int)$app->db->one('SELECT COUNT(*) AS n FROM staff')['n']===3);
    must($app->db->rows('SELECT * FROM inventory_items ORDER BY id')===$oldInventory);
    must(array_slice($app->db->rows('SELECT * FROM staff ORDER BY id'),0,2)===$oldStaff);
    must($app->audit->verify()['events']>=2);
    blocked(fn()=>Installer::demoOwner($app,$dir));
});
test('Synthetic owner login reaches actual Business Owner scope without claiming hardware proof',function()use($app,$credentials){
    $login=$app->identity->login(['username'=>'demoowner','password'=>$credentials['password']],'demo-test-browser','127.0.0.1');
    must($login['scope']==='normal'&&($login['demo_owner_simulation']??false)===true);
    must(!isset($login['factor_at']));
    $session=$app->identity->current($login['session_token'],'demo-test-browser');
    must($session['role']==='owner'&&$session['factor_at']===null);
    $app->gate->owner($session,true);
});
test('Owner can create custom inventory and queue an employee invite; real passwords and PINs stay private',function()use($app,$credentials){
    $l=$app->identity->login(['username'=>'demoowner','password'=>$credentials['password']],'demo-operations','127.0.0.1');
    $u=$app->identity->current($l['session_token'],'demo-operations');
    $cat=$app->inventory->category($u,['name'=>'Demo dry goods']);
    $item=$app->inventory->create($u,['category_id'=>$cat['id'],'name'=>'Demo special beans','unit'=>'gram','reorder_level'=>'1.0000']);
    must((int)$app->db->record('inventory_items',$item['id'])['category_id']===(int)$cat['id']);
    $invite=$app->identity->invite($u,['email'=>'thirdstaff@example.test','role_id'=>3]);
    must(isset($invite['invitation_id']));
    must($app->db->one('SELECT id FROM invitations WHERE id=?',[$invite['invitation_id']])!==null);
});
test('Simulated owner can enroll a POS browser and staff can then use their own PIN',function()use($app,$credentials,$dir){
    $login=$app->identity->login(['username'=>'demoowner','password'=>$credentials['password']],'terminal-enrollment','127.0.0.1');
    $owner=$app->identity->current($login['session_token'],'terminal-enrollment');
    $grant=$app->terminals->enroll($owner,['label'=>'Teaching POS counter','confirm'=>true]);
    must(isset($grant['terminal_token'])&&$grant['logout']===true);
    blocked(fn()=>$app->identity->current($login['session_token'],'terminal-enrollment'));
    $access=json_decode(file_get_contents($dir.'/storage/private/demo-access.json'),true,512,JSON_THROW_ON_ERROR);
    $unlock=$app->terminals->unlock($grant['terminal_token'],
        ['staff_id'=>$access[0]['staff_id'],'pin'=>$access[0]['pos_pin']],
        'employee-pin-terminal','127.0.0.1');
    must(($unlock['scope']??null)==='pos'&&$unlock['user']['role']==='lead');
});
test('Operators manage inventory but cannot masquerade as owners, invite employees or change billing',function()use($app,$dir){
    $staff=json_decode(file_get_contents($dir.'/storage/private/demo-access.json'),true)[0];
    $l=$app->identity->login(['username'=>'employee1','password'=>$staff['password']],'lead-context','127.0.0.1');
    $u=$app->identity->current($l['session_token'],'lead-context');
    must($u['role']==='lead');
    blocked(fn()=> $app->identity->invite($u,['email'=>'hack@example.test','role_id'=>3]));
    blocked(fn()=> $app->gate->owner([...$u,'is_owner'=>1,'role'=>'owner'],true));
    blocked(fn()=> $app->billingSettings->save($u,['version'=>0,'mode'=>'demo']));
    $item=$app->inventory->create($u,['category_id'=>1,'name'=>'Operator managed demo ingredient','unit'=>'gram','reorder_level'=>'0']);
    must($app->db->record('inventory_items',$item['id'])['name']==='Operator managed demo ingredient');
});
test('Production or disabled showcase denies the synthetic owner, including old sessions',function()use($cfg,$db,$credentials,$app){
    $token=$app->identity->login(['username'=>'demoowner','password'=>$credentials['password']],'revocation-test','127.0.0.1')['session_token'];
    foreach([['DEMO_OWNER_SHOWCASE'=>'0'],['APP_ENV'=>'production'],['APP_ORIGIN'=>'http://192.168.1.99:8088']] as $change){
        $c=new Config([...$cfg,...$change]);$a=new Application($c,$db,new TestClock(),new TestFactors());
        blocked(fn()=>$a->identity->login(['username'=>'demoowner','password'=>$credentials['password']],
            'normal-owner-context'.md5(json_encode($change)),'127.0.0.1'));
        blocked(fn()=>$a->identity->current($token,'revocation-test'));
    }
});
$report=['generated_at'=>gmdate(DATE_ATOM),'checks'=>$tests,'passed'=>$tests-$failed,'failed'=>$failed,'tests'=>$testCases,
    'scope'=>'Actual synthetic demo-owner and personal terminal/PIN workflows in an isolated SQLite database. Random passwords are private temporary test credentials, removed after this run. No real owner hardware, SMTP, Docker daemon or physical tablet was used.'];
file_put_contents(__DIR__.'/demo-owner-results.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo json_encode(['checks'=>$tests,'passed'=>$tests-$failed,'failed'=>$failed],JSON_PRETTY_PRINT)."\n";
// Clean secrets generated solely for this isolated test.
foreach(glob($dir.'/storage/private/*')?:[] as $file)@unlink($file);
@rmdir($dir.'/storage/private');@rmdir($dir.'/storage');@rmdir($dir);
exit($failed?1:0);
