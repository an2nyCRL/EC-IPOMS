<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Eclissi\Core\Config;
use Eclissi\Security\LibraryFactors;
if(!is_file(dirname(__DIR__).'/vendor/autoload.php')){fwrite(STDERR,"Install Composer dependencies first. This vendor check has NOT passed.\n");exit(1);}
$fail=0;$tests=[];$check=function(string $name,callable $f)use(&$tests,&$fail){try{$f();$tests[]=['test'=>$name,'status'=>'PASS'];}catch(Throwable $e){$fail++;$tests[]=['test'=>$name,'status'=>'FAIL','class'=>get_class($e),'message'=>$e->getMessage()];}};
$lib=new LibraryFactors(new Config(['APP_ORIGIN'=>'https://pos.example.test','WEBAUTHN_RP_ID'=>'pos.example.test']));
$check('OTPHP creation, URI, current code and replay gate',function()use($lib){$s=$lib->totpSecret();$uri=$lib->totpUri($s,'staff@example.test');if(!str_starts_with($uri,'otpauth://totp/'))throw new RuntimeException('Unexpected provisioning URI.');$t=time();$otp=OTPHP\TOTP::createFromSecret($s);$step=$lib->totpStep($s,$otp->at($t),$t,-1);if($step!==intdiv($t,30)||$lib->totpStep($s,$otp->at($t),$t,$step)!==null)throw new RuntimeException('TOTP verification mismatch.');});
$check('WebAuthn creation options and serialization',function()use($lib){$o=$lib->creationOptions(['id'=>17,'email'=>'staff@example.test','full_name'=>'Vendor compatibility test'],[]);if(empty($o['challenge'])||$o['authenticatorSelection']['userVerification']!=='required'||$o['rp']['id']!=='pos.example.test')throw new RuntimeException('Unexpected creation options.');});
$check('QR SVG rendering',function(){$q=new Endroid\QrCode\QrCode(data:'https://pos.example.test/#receipt/TEST',size:300,margin:12);$r=(new Endroid\QrCode\Writer\SvgWriter())->write($q);if(!str_starts_with($r->getDataUri(),'data:image/svg+xml'))throw new RuntimeException('SVG writer mismatch.');});
$check('PHPMailer construction (does not send)',function(){$m=new PHPMailer\PHPMailer\PHPMailer(true);$m->isSMTP();$m->SMTPSecure=PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;$m->SMTPAuth=true;});
$check('Worker Gmail message construction with real PHPMailer (no connection or send)',function(){
 require_once __DIR__.'/SqliteFfiDriver.php';require_once __DIR__.'/Fixtures.php';
 $f=new \EclissiTests\Fixture();$cfg=new Config([...$f->worker->all(),'MAIL_TRANSPORT'=>'smtp','MAIL_HOST'=>'smtp.gmail.com','MAIL_PORT'=>'587','MAIL_ENCRYPTION'=>'starttls','MAIL_USERNAME'=>'synthetic@example.test','MAIL_PASSWORD'=>str_repeat('x',16),'MAIL_FROM'=>'synthetic@example.test']);
 $w=new \Eclissi\Security\MailWorker($f->app->db,$f->app->config,$cfg,$f->clock);$result=$w->check();
 if($result['smtp_connection_tested']!==false||$result['delivery_tested']!==false)throw new RuntimeException('Check claimed a live test.');
 $factory=new ReflectionMethod($w,'smtpMessage');$m=$factory->invoke($w,'recipient@example.test','Synthetic message','No mail is sent.','synthetic-stable-queue-id');
 if($m->Host!=='smtp.gmail.com'||$m->Port!==587||$m->SMTPSecure!==PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS||!$m->SMTPAuth||$m->SMTPDebug!==0||$m->Timeout!==10||$m->getSMTPInstance()->Timelimit!==20)throw new RuntimeException('Worker SMTP configuration mismatch.');
 if($m->SMTPOptions['ssl']['verify_peer']!==true||$m->SMTPOptions['ssl']['verify_peer_name']!==true||$m->SMTPOptions['ssl']['allow_self_signed']!==false)throw new RuntimeException('TLS verification weakened.');
 if(!$m->preSend()||!str_contains($m->getSentMIMEMessage(),$m->MessageID))throw new RuntimeException('Message rendering failed.');
 $m2=$factory->invoke($w,'recipient@example.test','Synthetic message','No mail is sent.','synthetic-stable-queue-id');if($m2->MessageID!==$m->MessageID)throw new RuntimeException('Message ID changed on retry.');
});
$check('AWS SDK client construction (does not contact storage)',function(){new Aws\S3\S3Client(['version'=>'latest','region'=>'ap-southeast-1','credentials'=>false]);});
$out=['generated_at'=>gmdate(DATE_ATOM),'passed'=>count($tests)-$fail,'failed'=>$fail,'tests'=>$tests,'note'=>'This checks installed API compatibility, NOT real hardware assertions, live SMTP, S3 retention or MySQL races.'];file_put_contents(__DIR__.'/vendor-results.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";exit($fail?1:0);
