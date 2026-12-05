<?php
declare(strict_types=1);
/** Disposable loopback fixture. Production entry points never load this file. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database};
use Eclissi\Http\Kernel;
use Eclissi\Security\SmsProvider;
use EclissiTests\{Fixture,SqlitePdoDriver,TestClock,TestFactors};

$dir=getenv('ECIPOMS_SMS_HTTP_FIXTURE')?:'';
if($dir===''||!is_dir($dir)||!is_file($dir.'/test-only.marker'))throw new RuntimeException('An explicit disposable SMS fixture is required.');
if(PHP_SAPI==='cli'&&($argv[1]??'')==='prepare'){
    $f=new Fixture($dir.'/test.sqlite');$a=$f->app;$a->db->update('system_state',1,['bootstrap_complete'=>1]);
    $id=$f->users['cashier'];$phone='+639181234567';
    $a->db->insert('staff_verified_phones',['id'=>$id,'phone_key'=>$a->crypto->digest('sms-phone:'.$phone),'phone_ciphertext'=>$a->crypto->encrypt($phone,'sms-phone:'.$id),'verified_at'=>$f->clock->now(),'updated_at'=>$f->clock->now()]);
    $config=[...$a->config->all(),'APP_ORIGIN'=>$argv[2],'SMS_PROVIDER'=>'semaphore','SMS_SEMAPHORE_API_KEY'=>'synthetic-private-key','SMS_SENDER_NAME'=>'Eclissi'];
    file_put_contents($dir.'/fixture.json',json_encode(['app'=>$config,'worker'=>$f->worker->all(),'time'=>$f->clock->timestamp(),'users'=>$f->users],JSON_THROW_ON_ERROR));chmod($dir.'/fixture.json',0600);
    echo json_encode(['users'=>$f->users]);exit;
}
$fixture=json_decode(file_get_contents($dir.'/fixture.json'),true,512,JSON_THROW_ON_ERROR);
$cfg=new Config($fixture['app']);$db=new Database(new SqlitePdoDriver($dir.'/test.sqlite'));$clock=new TestClock();$clock->time=$fixture['time'];
$provider=new class($dir) implements SmsProvider {
    public function __construct(private string $directory){}
    public function send(#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code):void {
        $file=$this->directory.'/delivered.json';$messages=is_file($file)?json_decode(file_get_contents($file),true):[];$messages[$phone]=$code;
        file_put_contents($file,json_encode($messages,JSON_THROW_ON_ERROR));chmod($file,0600);
    }
};
$app=new Application($cfg,$db,$clock,new TestFactors(),$provider);
if(PHP_SAPI==='cli'&&($argv[1]??'')==='dispatch'){echo json_encode($app->sms->dispatch());exit;}
if(PHP_SAPI==='cli'&&($argv[1]??'')==='code'){
    $challenge=$db->one('SELECT * FROM sms_challenges WHERE id=?',[$argv[2]]);if(!$challenge)throw new RuntimeException('Unknown synthetic challenge.');
    $phone=$app->crypto->decrypt($challenge['phone_ciphertext'],'sms-challenge:'.$challenge['id']);
    $messages=json_decode(file_get_contents($dir.'/delivered.json'),true,32,JSON_THROW_ON_ERROR);echo $messages[$phone];exit;
}
if(PHP_SAPI!=='cli-server')throw new RuntimeException('This fixture is for a loopback server only.');
session_save_path($dir.'/sessions');session_name('ecipoms_local');ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']);session_start();
(new Kernel($app))->handle();
