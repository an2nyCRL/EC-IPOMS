<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\Config;
/** An explicitly enabled TEACHING simulation, not owner authentication.
 * Never use this identity or this mode for real business data, custody or deployment. */
final class DemoOwner {
    public static function enabled(Config $cfg):bool {
        $origin=$cfg->get('APP_ORIGIN');
        $host=(string)parse_url($origin,PHP_URL_HOST);
        $base=$cfg->get('APP_ENV')==='development'
            && $cfg->get('DEMO_OWNER_SHOWCASE')==='1'
            && $cfg->get('BILLING_MODE')==='demo';
        $loopback=parse_url($origin,PHP_URL_SCHEME)==='http'
            && in_array($host,['localhost','127.0.0.1'],true)
            && in_array($cfg->get('WEBAUTHN_RP_ID'),['localhost','127.0.0.1'],true);
        $lan=$cfg->get('DEMO_OWNER_LAN_SHOWCASE')==='1'
            && $cfg->get('LAN_ENABLED')==='1'
            && $cfg->get('REQUIRE_HTTPS')==='1'
            && parse_url($origin,PHP_URL_SCHEME)==='https'
            && $host!=='' && $cfg->get('WEBAUTHN_RP_ID')===$host;
        return $base&&($loopback||$lan);
    }
    public static function synthetic(array $user):bool {
        return (int)($user['is_owner']??0)===1
            && (int)($user['role_id']??0)===1
            && ($user['username']??'')==='demoowner'
            && ($user['email_key']??'')==='demoowner@example.test';
    }
    public static function account(Config $cfg,array $user):bool {
        return self::enabled($cfg)
            && self::synthetic($user)
            && ($user['status']??'')==='active';
    }
}
