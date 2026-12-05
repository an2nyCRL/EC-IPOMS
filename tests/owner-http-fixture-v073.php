<?php
declare(strict_types=1);
/** Test-only local HTTP fixture. Never loaded from the application entry point. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database};
use Eclissi\Http\Kernel;
use EclissiTests\{Fixture,SqlitePdoDriver,TestClock,TestFactors};

$dir=getenv('ECIPOMS_OWNER_HTTP_FIXTURE')?:'';
if($dir===''||!is_dir($dir)||!is_file($dir.'/test-only.marker'))throw new RuntimeException('An explicit disposable owner HTTP fixture is required.');
if(PHP_SAPI==='cli'&&($argv[1]??'')==='prepare'){
    $f=new Fixture($dir.'/test.sqlite');
    $f->app->db->update('system_state',1,['bootstrap_complete'=>1]);
    $config=$f->app->config->all();$config['APP_ORIGIN']=$argv[2];$config['BOOTSTRAP_OWNER_EMAIL']='owner1@example.test';
    file_put_contents($dir.'/fixture.json',json_encode(['app'=>$config,'worker'=>$f->worker->all(),'time'=>$f->clock->timestamp(),'users'=>$f->users],JSON_THROW_ON_ERROR));
    chmod($dir.'/fixture.json',0600);
    echo json_encode(['users'=>$f->users],JSON_THROW_ON_ERROR);exit;
}
$fixture=json_decode(file_get_contents($dir.'/fixture.json'),true,512,JSON_THROW_ON_ERROR);
$cfg=new Config($fixture['app']);$db=new Database(new SqlitePdoDriver($dir.'/test.sqlite'));$clock=new TestClock();$clock->time=$fixture['time'];
$app=new Application($cfg,$db,$clock,new TestFactors());
if(PHP_SAPI==='cli'&&($argv[1]??'')==='token'){
    $job=$db->one("SELECT ciphertext FROM email_outbox WHERE recipient=? AND purpose='account_link' ORDER BY created_at DESC LIMIT 1",[$argv[2]]);
    if(!$job)throw new RuntimeException('Synthetic invitation not found.');
    $worker=new Config($fixture['worker']);
    $raw=sodium_crypto_box_seal_open(base64_decode($job['ciphertext']),sodium_crypto_box_keypair_from_secretkey_and_publickey($worker->key('OUTBOX_PRIVATE_KEY'),$cfg->key('OUTBOX_PUBLIC_KEY')));
    $payload=json_decode($raw,true,512,JSON_THROW_ON_ERROR);parse_str(parse_url($payload['details']['url'],PHP_URL_QUERY),$query);
    echo $query['account_link'];exit;
}
if(PHP_SAPI!=='cli-server')throw new RuntimeException('This fixture is for a loopback PHP test server only.');
// Isolate the test cookie/session files from normal application runtime storage.
session_save_path($dir.'/sessions');session_name('ecipoms_local');
ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']);session_start();
(new Kernel($app))->handle();
