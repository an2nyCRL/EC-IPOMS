<?php
declare(strict_types=1);
/** Isolated configuration tests. Only synthetic temporary files are read; no provider is contacted. */
require dirname(__DIR__).'/bootstrap.php';

use Eclissi\Core\{Config,Problem};
use Eclissi\Security\{SemaphoreSmsProvider,SmsSettings};

$checks=[];
$privateValues=['synthetic_sms_api_key','synthetic_application_key','synthetic_database_password'];
$temporary=sys_get_temp_dir().'/ecipoms-sms-settings-'.bin2hex(random_bytes(12));
if(!mkdir($temporary,0700))throw new RuntimeException('Could not create the isolated settings directory.');
$oldEnv=getenv('ECIPOMS_SMS_CONFIG');
$base=new Config(['APP_KEY'=>$privateValues[1],'DB_PASSWORD'=>$privateValues[2],'APP_URL'=>'https://cafe.example.test','SMS_PROVIDER'=>'disabled']);
$baseValues=$base->all();

function settingsAssert(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
function settingsFile(string $name,string $contents):string {
    global $temporary;
    $path=$temporary.'/'.$name;
    settingsAssert(file_put_contents($path,$contents)!==false,'Could not write a synthetic settings fixture.');
    chmod($path,0600);return $path;
}
function settingsDenied(callable $action):void {
    global $privateValues;
    try{$action();}catch(Problem $e){
        settingsAssert($e->type==='SMS_CONFIG'&&$e->status===503,'Expected a safe SMS configuration error.');
        $visible=$e->getMessage().json_encode($e->details);
        foreach($privateValues as $value)settingsAssert(!str_contains($visible,$value),'A private configuration value appeared in the error.');
        settingsAssert($e->getPrevious()===null,'A private parser exception was retained.');return;
    }
    throw new RuntimeException('Expected configuration to be rejected.');
}
function settingsTest(string $name,callable $action):void {
    global $checks,$privateValues;
    ob_start();
    try{$action();$output=ob_get_clean();settingsAssert($output==='','Configuration printed unexpected output.');$checks[]=['name'=>$name,'pass'=>true];}
    catch(Throwable $e){if(ob_get_level())ob_end_clean();$checks[]=['name'=>$name,'pass'=>false,'error'=>str_replace($privateValues,'[redacted]',$e->getMessage())];}
}

try{
    putenv('ECIPOMS_SMS_CONFIG='.$temporary.'/missing-optional.env');
    settingsTest('Missing optional profile preserves the original configuration',function()use($base,$baseValues){
        $loaded=SmsSettings::load($base);
        settingsAssert($loaded===$base&&$loaded->all()===$baseValues,'Missing optional settings changed the application profile.');
    });
    settingsTest('Missing explicitly selected profile fails closed',function()use($base,$temporary){
        settingsDenied(fn()=>SmsSettings::load($base,$temporary.'/missing-explicit.env'));
    });
    $valid=settingsFile('valid.env',"SMS_PROVIDER=semaphore\nSMS_SEMAPHORE_API_KEY=synthetic_sms_api_key\nSMS_SENDER_NAME=Eclissi\n");
    settingsTest('Only SMS settings merge while application identity and files remain unchanged',function()use($base,$baseValues,$valid){
        $before=hash_file('sha256',$valid);$loaded=SmsSettings::load($base,$valid);
        settingsAssert(SemaphoreSmsProvider::configured($loaded),'Valid synthetic SMS settings were not usable.');
        foreach(['APP_KEY','DB_PASSWORD','APP_URL']as $key)settingsAssert($loaded->get($key)===$base->get($key),'SMS settings changed an application identity field.');
        settingsAssert($base->all()===$baseValues,'Loading mutated the original configuration.');
        settingsAssert(hash_file('sha256',$valid)===$before,'Loading modified the private file.');
    });
    settingsTest('The selected environment profile loads without exposing its values',function()use($base,$valid){
        putenv('ECIPOMS_SMS_CONFIG='.$valid);
        settingsAssert(SemaphoreSmsProvider::configured(SmsSettings::load($base)),'The selected SMS profile did not load.');
    });
    settingsTest('An existing profile without SMS_PROVIDER cannot silently disable registration verification',function()use($base){
        $path=settingsFile('no-provider.env',"SMS_SEMAPHORE_API_KEY=synthetic_sms_api_key\nSMS_SENDER_NAME=Eclissi\n");
        $loaded=SmsSettings::load($base,$path);
        settingsAssert($loaded->get('SMS_PROVIDER')==='invalid','Missing provider was treated as disabled.');
        settingsAssert(!SemaphoreSmsProvider::configured($loaded),'Incomplete settings were reported as ready.');
        settingsDenied(fn()=>new SemaphoreSmsProvider($loaded));
    });
    settingsTest('An empty existing profile fails closed instead of reverting to disabled',function()use($base){
        $loaded=SmsSettings::load($base,settingsFile('empty.env',''));
        settingsAssert($loaded->get('SMS_PROVIDER')==='invalid','Empty settings were treated as disabled.');
        settingsDenied(fn()=>new SemaphoreSmsProvider($loaded));
    });
    settingsTest('Explicit disabled settings are accepted without enabling a provider',function()use($base){
        $loaded=SmsSettings::load($base,settingsFile('disabled.env',"SMS_PROVIDER=disabled\nSMS_SEMAPHORE_API_KEY=\nSMS_SENDER_NAME=\n"));
        settingsAssert($loaded->get('SMS_PROVIDER')==='disabled'&&!SemaphoreSmsProvider::configured($loaded),'Disabled settings unexpectedly enabled delivery.');
    });
    settingsTest('Application keys cannot be injected through the SMS profile',function()use($base,$baseValues){
        $path=settingsFile('unrelated.env',"SMS_PROVIDER=semaphore\nSMS_SEMAPHORE_API_KEY=synthetic_sms_api_key\nSMS_SENDER_NAME=Eclissi\nAPP_KEY=synthetic_application_key\n");
        settingsDenied(fn()=>SmsSettings::load($base,$path));
        settingsAssert($base->all()===$baseValues,'Rejected settings changed the application configuration.');
    });
    settingsTest('SMTP credentials cannot be injected through the SMS profile',function()use($base){
        $path=settingsFile('mail.env',"SMS_PROVIDER=disabled\nMAIL_PASSWORD=synthetic_database_password\n");
        settingsDenied(fn()=>SmsSettings::load($base,$path));
    });
    settingsTest('A symbolic link to a valid private file is rejected',function()use($base,$temporary,$valid){
        $path=$temporary.'/linked.env';settingsAssert(symlink($valid,$path),'Could not create the synthetic symbolic link.');
        settingsDenied(fn()=>SmsSettings::load($base,$path));
    });
    settingsTest('A dangling symbolic link is rejected rather than treated as missing optional settings',function()use($base,$temporary){
        $path=$temporary.'/dangling.env';settingsAssert(symlink($temporary.'/absent-target.env',$path),'Could not create the synthetic dangling link.');
        putenv('ECIPOMS_SMS_CONFIG='.$path);settingsDenied(fn()=>SmsSettings::load($base));
    });
    settingsTest('A directory cannot be used as a private settings file',function()use($base,$temporary){
        settingsDenied(fn()=>SmsSettings::load($base,$temporary));
    });
}finally{
    if($oldEnv===false)putenv('ECIPOMS_SMS_CONFIG');else putenv('ECIPOMS_SMS_CONFIG='.$oldEnv);
    foreach(glob($temporary.'/*')?:[]as $path)if(is_file($path)||is_link($path))unlink($path);
    rmdir($temporary);
}

$failed=count(array_filter($checks,static fn(array $check):bool=>!$check['pass']));
$sources=[];
foreach(['app/Security/SmsSettings.php','app/Security/SemaphoreSmsProvider.php','tests/SmsSettingsTest.php']as $source)$sources[$source]=hash_file('sha256',dirname(__DIR__).'/'.$source);
$report=['suite'=>'Private SMS settings isolation','runtime'=>'PHP '.PHP_VERSION.' ('.PHP_SAPI.')','executed_at_utc'=>gmdate('c'),'passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Synthetic temporary configuration files only; no existing private profile, database, provider connection, SMS or email.','source_sha256'=>$sources,'cases'=>$checks];
$json=json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
foreach($privateValues as $value)settingsAssert(!str_contains($json,$value),'The test report contains a private fixture value.');
if(file_put_contents(__DIR__.'/sms-settings-v075-results.json',$json)===false)throw new RuntimeException('Could not save the settings test report.');
echo $json;
exit($failed?1:0);
