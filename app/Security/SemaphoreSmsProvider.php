<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Config,Problem};

/** Retired adapter. This file overwrites the former transport during an overlay upgrade. */
final class SemaphoreSmsProvider implements SmsProvider {
    public function __construct(#[\SensitiveParameter] Config $config) {}
    public static function configured(#[\SensitiveParameter] Config $config):bool {return false;}
    public function send(#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code):void {
        throw new Problem('FEATURE_RETIRED','SMS delivery has been removed. No text message was sent.',410);
    }
}
