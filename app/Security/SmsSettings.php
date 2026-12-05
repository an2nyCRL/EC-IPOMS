<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\Config;

/** Retired compatibility helper: never reads a former provider file or environment path. */
final class SmsSettings {
    public static function load(#[\SensitiveParameter] Config $app,?string $path=null):Config {
        $values=$app->all();
        foreach(array_keys($values)as $key)if(str_starts_with($key,'SMS_'))unset($values[$key]);
        return new Config($values);
    }
}
