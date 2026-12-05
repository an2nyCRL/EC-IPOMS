<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use EclissiTests\Fixture;
use Eclissi\Core\{Config,Problem};
use Eclissi\Security\MailWorker;
$tests=[];$failed=0;
function expect(mixed $actual,mixed $expected):void{if($actual!==$expected)throw new RuntimeException('Unexpected value: '.json_encode([$actual,$expected]));}
function rejects(callable $fn,string $code):void{try{$fn();}catch(Problem $e){expect($e->type,$code);return;}throw new RuntimeException('Expected rejection: '.$code);}
function worker(Fixture $f,?Config $config=null,?Config $app=null):MailWorker{return new MailWorker($f->app->db,$app??$f->app->config,$config??$f->worker,$f->clock);}
function row(Fixture $f,string $id):array{return $f->app->db->one('SELECT * FROM email_outbox WHERE id=?',[$id]);}
function notice(Fixture $f):string{return $f->app->mail->queue('recipient@example.test','security_notice',['event'=>'Synthetic local worker test']);}
function cleanup(Fixture $f):void{$dir=$f->worker->get('MAIL_SINK_DIR');foreach(glob($dir.'/*.eml')?:[]as $p)unlink($p);if(is_dir($dir))rmdir($dir);}
function scenario(string $name,callable $fn):void{global $tests,$failed;try{$fn();$tests[]=['name'=>$name,'status'=>'PASS'];echo 'PASS '.$name."\n";}catch(Throwable $e){$failed++;$tests[]=['name'=>$name,'status'=>'FAIL','error'=>$e->getMessage()];echo 'FAIL '.$name.': '.$e->getMessage()."\n";}}
scenario('Configuration check validates existing keys and epoch without sending or claiming queue',function(){
 $f=new Fixture();$id=notice($f);$r=worker($f)->check();expect($r['delivery_tested'],false);expect($r['smtp_connection_tested'],false);expect(row($f,$id)['status'],'queued');expect((int)row($f,$id)['attempts'],0);expect(is_dir($f->worker->get('MAIL_SINK_DIR')),false);
});
scenario('Mismatched private key leaves existing queue and attempt budget intact',function(){
 $f=new Fixture();$id=notice($f);$kp=sodium_crypto_box_keypair();$bad=new Config([...$f->worker->all(),'OUTBOX_PRIVATE_KEY'=>base64_encode(sodium_crypto_box_secretkey($kp))]);rejects(fn()=>worker($f,$bad)->run(),'MAIL_KEYS');expect(row($f,$id)['status'],'queued');expect((int)row($f,$id)['attempts'],0);
});
scenario('Wrong deployment epoch leaves queue intact',function(){
 $f=new Fixture();$id=notice($f);$bad=new Config([...$f->app->config->all(),'DEPLOYMENT_EPOCH'=>'a-different-deployment']);rejects(fn()=>worker($f,null,$bad)->run(),'MAIL_EPOCH');expect((int)row($f,$id)['attempts'],0);
});
scenario('Production rejects development file transport before claiming mail',function(){
 $f=new Fixture();$id=notice($f);$production=new Config([...$f->app->config->all(),'APP_ENV'=>'production']);rejects(fn()=>worker($f,null,$production)->run(),'MAIL_TRANSPORT');expect(row($f,$id)['status'],'queued');expect((int)row($f,$id)['attempts'],0);
});
scenario('Mail cannot be sent while caller holds a business transaction',function(){
 $f=new Fixture();$id=notice($f);rejects(fn()=>$f->app->db->transaction(fn()=>worker($f)->run()),'MAIL_TRANSACTION');expect(row($f,$id)['status'],'queued');
});
scenario('Encrypted staff invitation writes only to private local sink and clears ciphertext',function(){
 $f=new Fixture();$id=$f->app->mail->queue('staff@example.test','invitation',['invitation'=>'synthetic-invitation-token','is_owner'=>false,'expires_hours'=>48],null,null,172800);
 $r=worker($f)->run();expect($r['accepted'],1);$job=row($f,$id);expect($job['status'],'accepted');expect($job['ciphertext'],null);expect($job['lease_token'],null);$mail=file_get_contents($f->worker->get('MAIL_SINK_DIR').'/'.$id.'.eml');expect(str_contains($mail,'six-digit personal POS PIN'),true);expect(str_contains($mail,'authenticator enrollment and separate approval'),false);cleanup($f);
});
scenario('Owner invitation keeps protected hardware enrollment wording',function(){
 $f=new Fixture();$id=$f->app->mail->queue('owner@example.test','invitation',['invitation'=>'synthetic-owner-invitation','is_owner'=>true],null,null,172800);expect(worker($f)->run()['accepted'],1);$mail=file_get_contents($f->worker->get('MAIL_SINK_DIR').'/'.$id.'.eml');expect(str_contains($mail,'protected Business Owner hardware-key enrollment and independent approval'),true);cleanup($f);
});
scenario('Preserved legacy invitations do not incorrectly claim ordinary-staff approval',function(){
 $f=new Fixture();$id=$f->app->mail->queue('legacy@example.test','invitation',['invitation'=>'synthetic-legacy-token']);expect(worker($f)->run()['accepted'],1);$mail=file_get_contents($f->worker->get('MAIL_SINK_DIR').'/'.$id.'.eml');expect(str_contains($mail,'account-specific verification steps'),true);expect(str_contains($mail,'This invitation approves your Lead Operator account'),false);cleanup($f);
});
scenario('Expired outbox payload is removed without dispatch',function(){
 $f=new Fixture();$id=notice($f);$f->clock->advance(86401);$r=worker($f)->run();expect($r['expired'],1);expect($r['accepted'],0);expect(row($f,$id)['ciphertext'],null);expect(is_dir($f->worker->get('MAIL_SINK_DIR')),false);
});
scenario('Consumed email challenge is not delivered again',function(){
 $f=new Fixture();$u=$f->actor('lead');$challenge=$f->app->mail->issue('pos_pin',$u['email'],'test-context','127.0.0.1',$u);$f->app->mail->verify($challenge,$f->mailCode($challenge),'test-context','127.0.0.1');$r=worker($f)->run();expect($r['expired'],1);expect($r['accepted'],0);
});
scenario('Credential change invalidates queued email proof before delivery',function(){
 $f=new Fixture();$u=$f->actor('lead');$f->app->mail->issue('password_reset',$u['email'],'reset','127.0.0.1',$u);$f->app->db->update('staff',$u['id'],['access_version'=>(int)$u['access_version']+1]);$r=worker($f)->run();expect($r['expired'],1);expect($r['accepted'],0);
});
scenario('Payload recipient tampering is retried with sanitized error and never dispatched',function(){
 $f=new Fixture();$id=notice($f);$f->app->db->update('email_outbox',$id,['recipient'=>'different@example.test']);$r=worker($f)->run();expect($r['retry'],1);expect($r['accepted'],0);$job=row($f,$id);expect($job['status'],'queued');expect((int)$job['attempts'],1);expect(str_contains($job['last_error'],'different@example.test'),false);expect($job['next_attempt'],$f->clock->after(30));expect(is_dir($f->worker->get('MAIL_SINK_DIR')),false);
});
scenario('Due-time scheduling prevents immediate retries and five failures erase payload',function(){
 $f=new Fixture();$id=notice($f);$f->app->db->update('email_outbox',$id,['ciphertext'=>base64_encode('synthetic-invalid-sealed-payload')]);expect(worker($f)->run()['retry'],1);expect(array_sum(worker($f)->run()),0);expect((int)row($f,$id)['attempts'],1);
 foreach([30,60,120,240]as $delay){$f->clock->advance($delay);worker($f)->run();}
 $job=row($f,$id);expect((int)$job['attempts'],5);expect($job['status'],'failed');expect($job['ciphertext'],null);expect($job['lease_token'],null);expect(array_sum(worker($f)->run()),0);
});
scenario('Active lease is skipped and an expired lease can be reclaimed',function(){
 $f=new Fixture();$id=notice($f);$f->app->db->update('email_outbox',$id,['status'=>'sending','lease_until'=>$f->clock->after(180),'lease_token'=>'synthetic-old-claim','attempts'=>1]);expect(array_sum(worker($f)->run()),0);$f->clock->advance(181);expect(worker($f)->run()['accepted'],1);expect((int)row($f,$id)['attempts'],2);expect(row($f,$id)['lease_token'],null);cleanup($f);
});
scenario('Aggregate status reports backlog and distinguishes acceptance from inbox delivery',function(){
 $f=new Fixture();notice($f);$status=worker($f)->status();expect($status['due'],1);expect($status['counts']['queued'],1);expect($status['last_transport_acceptance'],null);expect($status['acceptance_is_not_inbox_delivery'],true);expect(str_contains(json_encode($status),'recipient@example.test'),false);
});
scenario('Gmail configuration uses explicit verified TLS modes and no network',function(){
 $f=new Fixture();$settings=['MAIL_TRANSPORT'=>'smtp','MAIL_HOST'=>'smtp.gmail.com','MAIL_PORT'=>'587','MAIL_ENCRYPTION'=>'starttls','MAIL_USERNAME'=>'synthetic@example.test','MAIL_PASSWORD'=>str_repeat('x',16),'MAIL_FROM'=>'synthetic@example.test'];
 $method=new ReflectionMethod(MailWorker::class,'smtpSettings');$mail=worker($f,new Config([...$f->worker->all(),...$settings]));expect($method->invoke($mail),['host'=>'smtp.gmail.com','port'=>587,'encryption'=>'starttls']);
 $mail=worker($f,new Config([...$f->worker->all(),...$settings,'MAIL_PORT'=>'465','MAIL_ENCRYPTION'=>'smtps']));expect($method->invoke($mail)['encryption'],'smtps');
 $mail=worker($f,new Config([...$f->worker->all(),...$settings,'MAIL_PORT'=>'25','MAIL_ENCRYPTION'=>'none']));rejects(fn()=>$method->invoke($mail),'MAIL_CONFIG');
});
scenario('Gmail missing credentials and sender mismatch are rejected; legacy SMTP_KEY remains compatible',function(){
 $f=new Fixture();$settings=['MAIL_HOST'=>'smtp.gmail.com','MAIL_PORT'=>'587','MAIL_ENCRYPTION'=>'starttls','MAIL_USERNAME'=>'synthetic@example.test','MAIL_FROM'=>'synthetic@example.test','SMTP_KEY'=>str_repeat('x',16)];$method=new ReflectionMethod(MailWorker::class,'smtpSettings');
 expect($method->invoke(worker($f,new Config([...$f->worker->all(),...$settings])))['host'],'smtp.gmail.com');
 rejects(fn()=>$method->invoke(worker($f,new Config([...$f->worker->all(),...$settings,'MAIL_FROM'=>'different@example.test']))),'MAIL_CONFIG');
 rejects(fn()=>$method->invoke(worker($f,new Config([...$f->worker->all(),...$settings,'SMTP_KEY'=>'']))),'MAIL_CONFIG');
});
$out=['generated_at'=>gmdate(DATE_ATOM),'passed'=>count($tests)-$failed,'failed'=>$failed,'tests'=>$tests,'scope'=>'Real mail worker, encrypted queue, SQLite driver and private local .eml sink. Gmail transport settings checked without SMTP. No Google credentials, SMTP authentication, real email delivery, Windows Task Scheduler, Linux systemd/cron installation or host reboot was tested.'];
file_put_contents(__DIR__.'/mail-results.json',json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo $out['passed'].'/'.count($tests)." passed\n";exit($failed?1:0);
