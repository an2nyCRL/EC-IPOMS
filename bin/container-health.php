#!/usr/bin/env php
<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$context=stream_context_create(['http'=>['timeout'=>3,'ignore_errors'=>true,'follow_location'=>0]]);
$body=@file_get_contents('http://127.0.0.1:8080/health.php',false,$context);
exit($body==='{"ready":true}'?0:1);
