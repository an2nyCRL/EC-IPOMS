<?php
declare(strict_types=1);
date_default_timezone_set('UTC');
if(is_file(__DIR__.'/vendor/autoload.php'))require __DIR__.'/vendor/autoload.php';
spl_autoload_register(static function(string $class):void{if(str_starts_with($class,'Eclissi\\')){$f=__DIR__.'/app/'.str_replace('\\','/',substr($class,8)).'.php';if(is_file($f))require $f;}});
