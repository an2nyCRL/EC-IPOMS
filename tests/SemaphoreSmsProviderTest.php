<?php
declare(strict_types=1);
/** Standalone offline transport tests. Run in a separate PHP process; no external connection is made. */
namespace Eclissi\Security {
    function fopen(string $url,string $mode,bool $includePath,mixed $context):mixed {
        $GLOBALS['sms_mock_calls']++;
        if($url!=='https://api.semaphore.co/api/v4/otp'||$mode!=='rb'||$includePath)throw new \RuntimeException('Unexpected transport destination.');
        $GLOBALS['sms_mock_context']=\stream_context_get_options($context);
        if($GLOBALS['sms_mock_throw'])throw new \RuntimeException('provider-secret-raw-body');
        if($GLOBALS['sms_mock_open_fail'])return false;
        $stream=\fopen('php://temp','w+b');\fwrite($stream,$GLOBALS['sms_mock_body']);\rewind($stream);return $stream;
    }
    function stream_get_meta_data(mixed $stream):array {
        return [...\stream_get_meta_data($stream),'wrapper_data'=>$GLOBALS['sms_mock_headers'],'timed_out'=>$GLOBALS['sms_mock_timeout']];
    }
    function stream_set_timeout(mixed $stream,int $seconds,int $microseconds):bool {
        if($seconds<0||$seconds>10||$microseconds<1||$microseconds>999999)throw new \RuntimeException('Unbounded read timeout.');
        return true;
    }
}
namespace {
    require dirname(__DIR__).'/bootstrap.php';
    use Eclissi\Core\{Config,Problem};
    use Eclissi\Security\SemaphoreSmsProvider;
    $rows=[];
    $settings=['SMS_PROVIDER'=>'semaphore','SMS_SEMAPHORE_API_KEY'=>'synthetic_api_key','SMS_SENDER_NAME'=>'Eclissi'];
    function fixture():void {
        $GLOBALS['sms_mock_calls']=0;$GLOBALS['sms_mock_context']=[];$GLOBALS['sms_mock_throw']=false;$GLOBALS['sms_mock_open_fail']=false;$GLOBALS['sms_mock_timeout']=false;
        $GLOBALS['sms_mock_headers']=['HTTP/1.1 200 OK','Content-Type: application/json'];
        $GLOBALS['sms_mock_body']=json_encode([['message_id'=>123,'recipient'=>'639000000000','status'=>'Queued','code'=>123456,'message'=>'provider-secret-raw-body']]);
    }
    function check(bool $ok,string $why):void {if(!$ok)throw new \RuntimeException($why);}
    function scenario(string $name,callable $fn):void {
        global $rows;
        fixture();
        try{$fn();$rows[]=['name'=>$name,'pass'=>true];}
        catch(\Throwable $e){$rows[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];}
    }
    function denied(callable $fn,string $type='SMS_DELIVERY'):void {
        try{$fn();}catch(Problem $e){
            check($e->type===$type&&$e->status===503,'Unexpected failure classification.');
            foreach(['synthetic_api_key','provider-secret-raw-body','123456','639000000000']as $secret)check(!str_contains($e->getMessage(),$secret),'Secret leaked in error.');
            check($e->details===[]&&$e->getPrevious()===null,'Provider internals exposed in error details.');return;
        }
        throw new \RuntimeException('Expected a safe denial.');
    }
    $provider=new SemaphoreSmsProvider(new Config($settings));
    scenario('Configured check does not contact provider',function()use($settings){check(SemaphoreSmsProvider::configured(new Config($settings)),'Expected valid settings.');check($GLOBALS['sms_mock_calls']===0,'Configuration contacted provider.');});
    foreach([
        'disabled provider'=>['SMS_PROVIDER'=>'disabled'],
        'missing API key'=>['SMS_SEMAPHORE_API_KEY'=>''],
        'key line break'=>['SMS_SEMAPHORE_API_KEY'=>"key\r\nInjected: true"],
        'oversized key'=>['SMS_SEMAPHORE_API_KEY'=>str_repeat('a',257)],
        'empty sender'=>['SMS_SENDER_NAME'=>''],
        'sender punctuation'=>['SMS_SENDER_NAME'=>'Eclissi!'],
        'oversized sender'=>['SMS_SENDER_NAME'=>'TooLongBrand'],
    ]as $label=>$change)scenario('Reject '.$label,function()use($settings,$change){$cfg=new Config([...$settings,...$change]);check(!SemaphoreSmsProvider::configured($cfg),'Invalid config reported ready.');denied(fn()=>new SemaphoreSmsProvider($cfg),'SMS_CONFIG');check($GLOBALS['sms_mock_calls']===0,'Invalid config contacted provider.');});
    scenario('Fixed TLS POST with bounded options and app-owned code',function()use($provider){
        $provider->send('+639000000000','123456');$context=$GLOBALS['sms_mock_context'];$http=$context['http'];$tls=$context['ssl'];
        check($GLOBALS['sms_mock_calls']===1,'Send was retried.');check($http['method']==='POST'&&$http['follow_location']===0&&$http['max_redirects']===0&&$http['timeout']===10,'Unsafe HTTP transport options.');
        check($tls['verify_peer']&&$tls['verify_peer_name']&&!$tls['allow_self_signed']&&$tls['peer_name']==='api.semaphore.co','Unsafe TLS options.');
        parse_str($http['content'],$data);check($data['apikey']==='synthetic_api_key'&&$data['number']==='639000000000'&&$data['sendername']==='Eclissi'&&$data['code']==='123456','Wrong request payload.');
        check(str_contains($data['message'],'{otp}')&&strlen(str_replace('{otp}','123456',$data['message']))<=160,'OTP template is missing or segmented.');
    });
    foreach(['Pending','Sent','queued']as $state)scenario('Accept provider '.$state.' response',function()use($provider,$state){$GLOBALS['sms_mock_body']=json_encode([['message_id'=>'123','recipient'=>'+639000000000','status'=>$state]]);$provider->send('+639000000000','123456');});
    foreach([
        'wrong phone'=>['+14155551234','123456'],
        'un-normalized phone'=>['09000000000','123456'],
        'non-numeric code'=>['+639000000000','abc123'],
        'short code'=>['+639000000000','12345'],
    ]as $label=>$args)scenario('Reject '.$label.' before request',function()use($provider,$args){denied(fn()=>$provider->send(...$args));check($GLOBALS['sms_mock_calls']===0,'Invalid input contacted provider.');});
    foreach([302,400,401,429,500]as $status)scenario('Reject HTTP '.$status.' without replay',function()use($provider,$status){$GLOBALS['sms_mock_headers']=['HTTP/1.1 '.$status.' Rejected'];denied(fn()=>$provider->send('+639000000000','123456'));check($GLOBALS['sms_mock_calls']===1,'Failed send was retried.');});
    foreach([
        'provider failed status'=>[['message_id'=>123,'recipient'=>'639000000000','status'=>'Failed']],
        'provider refunded status'=>[['message_id'=>123,'recipient'=>'639000000000','status'=>'Refunded']],
        'missing message ID'=>[['recipient'=>'639000000000','status'=>'Queued']],
        'zero message ID'=>[['message_id'=>0,'recipient'=>'639000000000','status'=>'Queued']],
        'wrong recipient'=>[['message_id'=>123,'recipient'=>'639111111111','status'=>'Queued']],
        'missing recipient'=>[['message_id'=>123,'status'=>'Queued']],
        'object instead of message list'=>['message_id'=>123,'recipient'=>'639000000000','status'=>'Queued'],
        'multiple recipients'=>[['message_id'=>123,'recipient'=>'639000000000','status'=>'Queued'],['message_id'=>124,'recipient'=>'639000000000','status'=>'Queued']],
    ]as $label=>$body)scenario('Reject '.$label,function()use($provider,$body){$GLOBALS['sms_mock_body']=json_encode($body);denied(fn()=>$provider->send('+639000000000','123456'));});
    scenario('Reject malformed JSON',function()use($provider){$GLOBALS['sms_mock_body']='provider-secret-raw-body';denied(fn()=>$provider->send('+639000000000','123456'));});
    scenario('Reject oversized response',function()use($provider){$GLOBALS['sms_mock_body']=str_repeat('X',17000);denied(fn()=>$provider->send('+639000000000','123456'));});
    scenario('Reject a timed-out read',function()use($provider){$GLOBALS['sms_mock_timeout']=true;denied(fn()=>$provider->send('+639000000000','123456'));});
    scenario('Redact transport exceptions',function()use($provider){$GLOBALS['sms_mock_throw']=true;denied(fn()=>$provider->send('+639000000000','123456'));});
    scenario('Reject connection failure without replay',function()use($provider){$GLOBALS['sms_mock_open_fail']=true;denied(fn()=>$provider->send('+639000000000','123456'));check($GLOBALS['sms_mock_calls']===1,'Connection was retried.');});
    $failed=count(array_filter($rows,static fn($row)=>!$row['pass']));
    $sources=[];foreach(['app/Security/SmsProvider.php','app/Security/SemaphoreSmsProvider.php','tests/SemaphoreSmsProviderTest.php']as $source)$sources[$source]=hash_file('sha256',dirname(__DIR__).'/'.$source);
    $report=['suite'=>'Semaphore transport offline namespace mocks','runtime'=>'PHP '.PHP_VERSION.' ('.PHP_SAPI.')','executed_at_utc'=>gmdate('c'),'passed'=>count($rows)-$failed,'failed'=>$failed,'scope'=>'Real provider class with in-process memory streams. No provider connection, real TLS handshake, SMS delivery, account or database.','source_sha256'=>$sources,'cases'=>$rows];
    $json=json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    if(file_put_contents(__DIR__.'/semaphore-sms-provider-v075-results.json',$json)===false)throw new \RuntimeException('Could not save the transport test report.');
    echo $json;
    exit($failed?1:0);
}
