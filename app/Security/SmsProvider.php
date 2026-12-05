<?php
declare(strict_types=1);
namespace Eclissi\Security;

/** Compatibility type only. No active application service accepts or dispatches an SMS provider. */
interface SmsProvider {
    public function send(#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code):void;
}
