<?php
declare(strict_types=1);
/** Payment-QR upgrade behavior with the exact supplied image and isolated SQLite data. */
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/SqliteFfiDriver.php';
require __DIR__.'/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Crypto,Problem};
use EclissiTests\{Fixture,TestFactors};

const QR_SUPPLIED_SHA256='d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f';
// Expected masked label from the independently decoded user-supplied QR payload.
const QR_SUPPLIED_RECIPIENT='AN****Y CA*L C.';
const QR_SYNTHETIC_PNG='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aMn0AAAAASUVORK5CYII=';
$checks=[];$failed=0;
function qrCheck(bool $value,string $message='Assertion failed'):void {if(!$value)throw new RuntimeException($message);}
function qrEq(mixed $actual,mixed $expected,string $message='Unexpected value'):void {qrCheck($actual===$expected,$message);}
function qrDeny(callable $call,string $code='FORBIDDEN'):Problem {try{$call();}catch(Problem $e){qrEq($e->type,$code,'Wrong rejection: '.$e->type);return $e;}throw new RuntimeException('Expected rejection: '.$code);}
function qrTest(string $name,callable $call):void {global $checks,$failed;try{$call();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$failed++;$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage(),'location'=>basename($e->getFile()).':'.$e->getLine()];echo "FAIL $name: ".$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n";}}
function qrDatabase(Application $app):array {
    $snapshot=[];
    foreach($app->db->rows("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")as $row){
        $app->db->identifier($row['name']);$snapshot[$row['name']]=Crypto::canonical($app->db->rows('SELECT * FROM '.$row['name'].' ORDER BY rowid'));
    }
    return $snapshot;
}
function qrBytes(?string $url):string {
    qrCheck(is_string($url)&&preg_match('/^data:image\/(?:webp|png);base64,([A-Za-z0-9+\/=]+)$/D',$url,$parts)===1,'Expected a validated raster image data URL');
    $bytes=base64_decode($parts[1],true);qrCheck($bytes!==false,'Invalid base64 image');return $bytes;
}
function qrUpload():array {return ['name'=>'synthetic-override-test-only.png','data_url'=>QR_SYNTHETIC_PNG];}
function qrReload(Fixture $f):Application {return new Application($f->app->config,$f->app->db,$f->clock,new TestFactors());}

qrTest('Bundled image is byte-exact to the supplied WebP, with the expected raster type',function(){
    $file=dirname(__DIR__).'/config/payment-qr/eclissi-receive-money.webp';
    qrCheck(is_file($file),'Supplied payment QR is missing');qrEq(hash_file('sha256',$file),QR_SUPPLIED_SHA256,'The supplied QR bytes changed');
    $info=getimagesize($file);qrEq($info['mime']??null,'image/webp','The supplied image is not WebP');qrCheck($info[0]>1&&$info[1]>1,'Supplied QR has no meaningful dimensions');
});

qrTest('Owner, lead and cashier can read the exact bundled default without any database write',function(){
    $f=new Fixture();$a=$f->app;$before=qrDatabase($a);
    foreach(['owner1','lead','cashier']as $name){
        $view=$a->paymentQr->view($f->actor($name));
        qrEq($view['configured'],true);qrEq($view['source'],'bundled');qrEq($view['version'],0);qrEq($view['updated_at'],null);
        qrEq(hash('sha256',qrBytes($view['image_data_url'])),QR_SUPPLIED_SHA256,'Displayed default differs from supplied image');
        qrEq($view['recipient_name'],QR_SUPPLIED_RECIPIENT,'Recipient mask differs from the supplied QR payload');
    }
    qrEq(qrDatabase($a),$before,'Viewing the default created staff, settings, audit records, or other database writes');
    qrEq($a->db->one('SELECT * FROM payment_qr_settings WHERE id=1'),null,'Viewing fabricated an owner-attributed settings row');
});

qrTest('An owner can save the bundled image from version zero without re-uploading it',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->paymentQr->save($owner,['recipient_name'=>QR_SUPPLIED_RECIPIENT,'version'=>0]);
    $row=$a->db->record('payment_qr_settings',1);$view=$a->paymentQr->view($f->actor('cashier'));
    qrEq($view['source'],'saved');qrEq($view['version'],1);qrEq($row['sha256'],QR_SUPPLIED_SHA256);qrEq(hash('sha256',qrBytes($view['image_data_url'])),QR_SUPPLIED_SHA256);
    qrEq((int)$row['updated_by'],$f->users['owner1'],'Settings must name the actual saving owner');qrEq($row['updated_at'],$f->clock->now());
    $event=$a->db->one("SELECT * FROM audit_events WHERE action='payment_qr.updated' AND target='payment_settings:1'");
    qrEq((int)$event['actor_id'],$f->users['owner1']);qrEq(json_decode($event['payload'],true)['image_sha256'],QR_SUPPLIED_SHA256);$a->audit->verify();
});

qrTest('A saved owner upload takes precedence over the new bundled image after application reconstruction',function(){
    $f=new Fixture();$a=$f->app;
    $a->paymentQr->save($f->actor('owner1'),['recipient_name'=>'Synthetic existing payee','image'=>qrUpload(),'version'=>0]);
    $before=qrDatabase($a);$view=qrReload($f)->paymentQr->view($f->actor('cashier'));
    qrEq($view['source'],'saved');qrEq($view['recipient_name'],'Synthetic existing payee');qrEq($view['image_data_url'],QR_SYNTHETIC_PNG);qrEq($view['version'],1);
    qrCheck(hash('sha256',qrBytes($view['image_data_url']))!==QR_SUPPLIED_SHA256,'Synthetic override did not replace the default');qrEq(qrDatabase($a),$before,'Reading an existing upload rewrote its settings');
});

qrTest('Stale concurrent saves and stale removals leave the current image and audit untouched',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->paymentQr->save($owner,['recipient_name'=>QR_SUPPLIED_RECIPIENT,'version'=>0]);$before=qrDatabase($a);
    qrDeny(fn()=>$a->paymentQr->save($f->actor('owner2'),['recipient_name'=>'Stale edit','image'=>qrUpload(),'version'=>0]),'STALE_RECORD');
    qrDeny(fn()=>$a->paymentQr->save($owner,['remove'=>true,'version'=>0]),'STALE_RECORD');qrEq(qrDatabase($a),$before,'Stale operation altered a saved setting');
});

qrTest('Non-owner flags and role fields cannot authorize QR replacement or removal',function(){
    $f=new Fixture();$a=$f->app;$before=qrDatabase($a);
    foreach(['lead','cashier','kitchen','admin']as $name){
        $forged=[...$f->actor($name),'is_owner'=>1,'role'=>'owner','role_id'=>1,'profile_label'=>'Business Owner'];
        qrDeny(fn()=>$a->paymentQr->save($forged,['recipient_name'=>'Unauthorized payee','image'=>qrUpload(),'version'=>0]));
        qrDeny(fn()=>$a->paymentQr->save($forged,['remove'=>true,'version'=>0]));
    }
    qrEq(qrDatabase($a),$before,'Unauthorized QR operation caused a database write');
});

qrTest('Kitchen and inventory roles cannot read the payment QR through forged client labels',function(){
    $f=new Fixture();$a=$f->app;
    qrDeny(fn()=>$a->paymentQr->view([...$f->actor('kitchen'),'role'=>'cashier','is_owner'=>1]));
    foreach([5,6]as $role){$a->db->update('staff',$f->users['cashier'],['role_id'=>$role]);$before=qrDatabase($a);qrDeny(fn()=>$a->paymentQr->view([...$f->actor('cashier'),'role'=>'cashier','is_owner'=>1]));qrEq(qrDatabase($a),$before);}
});

qrTest('An expired password confirmation blocks writes until actual password reauthentication',function(){
    $f=new Fixture();$a=$f->app;$context='payment-qr-owner-browser';
    $login=$a->identity->login(['username'=>'owner1','password'=>'A reliable test passphrase 456!'],$context,'qr-reauth-ip');
    $actor=$a->identity->current($login['session_token'],$context);$f->clock->advance(300);$before=qrDatabase($a);
    $error=qrDeny(fn()=>$a->paymentQr->save($actor,['recipient_name'=>QR_SUPPLIED_RECIPIENT,'version'=>0]),'REAUTH_REQUIRED');qrEq($error->status,428);qrEq(qrDatabase($a),$before);
    qrEq($a->paymentQr->view($actor)['configured'],true,'Reading must remain available without a fresh password confirmation');
    $renewed=$a->identity->reauthenticate($actor,['password'=>'A reliable test passphrase 456!'],$context,'reauth','qr-reauth-ip');
    $a->paymentQr->save($a->identity->current($renewed['session_token'],$context),['recipient_name'=>QR_SUPPLIED_RECIPIENT,'version'=>0]);
    qrEq($a->paymentQr->view($f->actor('cashier'))['version'],1);$a->audit->verify();
});

qrTest('Revoked owner access cannot alter QR settings with an earlier authenticated actor',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->db->update('staff',$f->users['owner1'],['access_version'=>(int)$owner['access_version']+1]);$before=qrDatabase($a);
    qrDeny(fn()=>$a->paymentQr->save($owner,['remove'=>true,'version'=>0]),'ACCESS_REVOKED');qrEq(qrDatabase($a),$before);
});

qrTest('Removing the bundled default creates a persistent versioned tombstone',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->paymentQr->save($owner,['remove'=>true,'version'=>0]);$row=$a->db->record('payment_qr_settings',1);
    foreach(['recipient_name','image_mime','image_base64','sha256']as $key)qrEq($row[$key],'','Removal retained QR image data');
    qrEq((int)$row['record_version'],1);qrEq((int)$row['updated_by'],$f->users['owner1']);$before=qrDatabase($a);
    $view=qrReload($f)->paymentQr->view($f->actor('cashier'));qrEq($view['configured'],false);qrEq($view['image_data_url'],null);qrEq($view['source'],null);qrEq($view['version'],1);qrEq(qrDatabase($a),$before);
    qrDeny(fn()=>$a->paymentQr->save($owner,['recipient_name'=>'No explicit replacement','version'=>1]),'QR_REQUIRED');qrEq(qrDatabase($a),$before,'A name-only edit resurrected a removed QR');$a->audit->verify();
});

qrTest('Removing a saved override does not fall back to the bundled QR',function(){
    $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
    $a->paymentQr->save($owner,['recipient_name'=>'Synthetic existing payee','image'=>qrUpload(),'version'=>0]);
    $a->paymentQr->save($owner,['remove'=>true,'version'=>1]);$view=qrReload($f)->paymentQr->view($f->actor('lead'));
    qrEq($view['configured'],false);qrEq($view['image_data_url'],null);qrEq($view['version'],2);$a->audit->verify();
});

qrTest('Legacy v0.7.0 removal audit with no settings row suppresses the default without migration writes',function(){
    $f=new Fixture();$a=$f->app;
    // v0.7.0 deleted the settings row and recorded this owner decision.
    $a->audit->record($f->users['owner1'],'payment_qr.removed','payment_settings:1');$before=qrDatabase($a);
    $view=qrReload($f)->paymentQr->view($f->actor('cashier'));
    qrEq($view['configured'],false);qrEq($view['source'],null);qrEq($view['image_data_url'],null);qrEq($view['version'],0);qrEq(qrDatabase($a),$before,'Legacy removal should be respected without inventing a settings actor or row');
    qrDeny(fn()=>$a->paymentQr->save($f->actor('owner1'),['recipient_name'=>'No explicit replacement','version'=>0]),'QR_REQUIRED');qrEq(qrDatabase($a),$before);$a->audit->verify();
});

qrTest('An explicit owner upload restores service after either current or legacy removal',function(){
    foreach([false,true]as $legacy){
        $f=new Fixture();$a=$f->app;$owner=$f->actor('owner1');
        if($legacy)$a->audit->record($f->users['owner2'],'payment_qr.removed','payment_settings:1');
        else $a->paymentQr->save($owner,['remove'=>true,'version'=>0]);
        $version=$a->paymentQr->view($owner)['version'];
        $a->paymentQr->save($owner,['recipient_name'=>'Explicit replacement payee','image'=>qrUpload(),'version'=>$version]);
        $view=qrReload($f)->paymentQr->view($f->actor('cashier'));qrEq($view['configured'],true);qrEq($view['source'],'saved');qrEq($view['image_data_url'],QR_SYNTHETIC_PNG);qrEq($view['recipient_name'],'Explicit replacement payee');qrEq($view['version'],$version+1);
        $row=$a->db->record('payment_qr_settings',1);qrEq((int)$row['updated_by'],$f->users['owner1']);qrEq($row['sha256'],hash('sha256',qrBytes(QR_SYNTHETIC_PNG)));
        $events=$a->db->rows("SELECT action,actor_id FROM audit_events WHERE target='payment_settings:1' ORDER BY id");qrEq(array_column($events,'action'),['payment_qr.removed','payment_qr.updated']);qrEq((int)$events[1]['actor_id'],$f->users['owner1']);$a->audit->verify();
    }
});

$result=['suite'=>'v0.7.1 supplied payment QR, owner overrides and upgrade removal continuity','passed'=>count($checks)-$failed,'failed'=>$failed,'supplied_image_sha256'=>QR_SUPPLIED_SHA256,'scope'=>'Native PHP/PDO SQLite service behavior using the exact supplied WebP and a synthetic one-pixel override. Recipient mask is compared with the independently decoded expected label. No live GCash scan/payment, browser, SMTP, or MySQL concurrency is asserted.','checks'=>$checks];
$output=getenv('ECIPOMS_PAYMENT_QR_QA_REPORT')?:__DIR__.'/payment-qr-v071-results.json';file_put_contents($output,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";exit($failed?1:0);
