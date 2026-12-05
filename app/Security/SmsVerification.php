<?php
declare(strict_types=1);
namespace Eclissi\Security;

use Eclissi\Core\Problem;

/** Retired compatibility surface. Kept so an upgrade overwrites the old SMS implementation. */
final class SmsVerification {
    public function __construct(#[\SensitiveParameter] mixed ...$unused) {}
    public function options():array {
        return ['enabled'=>false,'registration_required'=>false,'unavailable'=>false,'retired'=>true];
    }
    public function status():array {
        return [...$this->options(),'message'=>'SMS verification has been removed. Account verification and recovery use email links.'];
    }
    /** Never reads or changes the historical queue, opens a provider connection, or sends a text. */
    public function dispatch(int $limit=10):array {
        return [...$this->status(),'attempted'=>0,'sent'=>0,'failed'=>0,'expired'=>0,'cancelled'=>0];
    }
    public function profile(array $actor):array {
        return ['enabled'=>false,'retired'=>true,'verified'=>false,'masked_phone'=>null,'verified_at'=>null];
    }
    public function request(#[\SensitiveParameter] array $data,string $context,string $ip):array {self::retired();}
    public function verify(#[\SensitiveParameter] array $data,string $context,string $ip):array {self::retired();}
    public function reset(#[\SensitiveParameter] array $data,string $context,string $ip):array {self::retired();}
    public function requestPhone(array $actor,#[\SensitiveParameter] array $data,string $context,string $ip):array {self::retired();}
    public function verifyPhone(array $actor,#[\SensitiveParameter] array $data,string $context,string $ip):array {self::retired();}
    public static function normalizePhone(#[\SensitiveParameter] mixed $value):string {self::retired();}
    /** Obsolete signup hooks intentionally have no side effects; the email flow owns enrollment. */
    public function attachRegistration(int $signupId,#[\SensitiveParameter] string $proof,string $email,string $context):void {}
    public function completeRegistration(int $signupId,int $staffId,string $context=''):void {}
    public function attachOwner(int $staffId,#[\SensitiveParameter] string $proof,string $email,string $context):void {}
    private static function retired():never {
        throw new Problem('FEATURE_RETIRED','SMS verification has been removed. Use the email verification or password recovery link.',410);
    }
}
