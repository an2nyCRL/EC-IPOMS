<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Crypto {
    public const PASSWORD_MIN_LENGTH=6;
    public const PASSWORD_MAX_LENGTH=15;

    public function __construct(private Config $config){
    }
    public static function token(int $n=32):string{
        return rtrim(strtr(base64_encode(random_bytes($n)),'+/','-_'),'=');
    }
    public static function canonical(mixed $v):string{
        if(is_array($v)){
            if(!array_is_list($v))ksort($v);
            foreach($v as &$x)if(is_array($x))$x=json_decode(self::canonical($x),true);
        }
        return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
    public function digest(string $s):string{
        return hash_hmac('sha256',$s,$this->config->key('TOKEN_PEPPER'));
    }
    public function encrypt(string $s,string $context):string{
        $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($s,$context,$nonce,$this->config->key('ENCRYPTION_KEY')));
    }
    public function decrypt(string $s,string $context):string{
        $b=base64_decode($s,true);
        if($b===false||strlen($b)<40)throw new Problem('CRYPTO','Protected data could not be opened.',503);
        $r=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($b,24),$context,substr($b,0,24),$this->config->key('ENCRYPTION_KEY'));
        if($r===false)throw new Problem('CRYPTO','Protected data could not be opened.',503);
        return $r;
    }
    public function seal(array $data):string{
        return base64_encode(sodium_crypto_box_seal(self::canonical($data),$this->config->key('OUTBOX_PUBLIC_KEY')));
    }
    public static function normalizePassword(string $password):string{
        if(class_exists(\Normalizer::class))return \Normalizer::normalize($password,\Normalizer::FORM_C)?:$password;
        return $password;
    }
    /** The same whitespace set as JavaScript String.trim used by account forms. */
    public static function blankPassword(string $password):bool{
        return preg_match('/^[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*$/u',$password)===1;
    }
    /** Count normalized Unicode characters, not UTF-8 bytes or UTF-16 code units. */
    public static function validNewPassword(string $password):bool{
        $password=self::normalizePassword($password);
        $length=preg_match_all('/./us',$password,$unused);
        return $length!==false&&$length>=self::PASSWORD_MIN_LENGTH&&$length<=self::PASSWORD_MAX_LENGTH
            &&!self::blankPassword($password)&&!str_contains($password,"\0");
    }
    public function password(string $password):string{
        if(!class_exists(\Normalizer::class)&&$this->config->get('APP_ENV')!=='test')throw new Problem('EXTENSION','Enable the intl PHP extension.',503);
        $password=self::normalizePassword($password);
        Problem::require(self::validNewPassword($password),'PASSWORD_POLICY','Use a '.self::PASSWORD_MIN_LENGTH.'–'.self::PASSWORD_MAX_LENGTH.' character password.');
        $path=$this->config->get('PASSWORD_BLOCKLIST',dirname(__DIR__,2).'/config/password-blocklist.txt');
        Problem::require(is_readable($path),'PASSWORD_POLICY','Password blocklist unavailable.',503);
        $list=array_map('strtolower',file($path,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[]);
        Problem::require(!in_array(strtolower($password),$list,true),'PASSWORD_POLICY','Choose a less common password.');
        Problem::require(defined('PASSWORD_ARGON2ID'),'EXTENSION','Argon2id is required.',503);
        return password_hash($password,PASSWORD_ARGON2ID,['memory_cost'=>65536,'time_cost'=>3,'threads'=>1]);
    }
    public function passwordMatches(string $s,string $hash):bool{
        // Existing credentials keep working even if they predate the new-password policy.
        return password_verify(self::normalizePassword($s),$hash);
    }
}
