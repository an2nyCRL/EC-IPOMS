<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Input {
    public static function text(mixed $v,int $max=255,bool $required=true): string {
        Problem::require(is_string($v),'INPUT','A text value is required.');
        $v=trim($v);
        Problem::require((!$required||$v!=='')&&strlen($v)<=$max&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v),'INPUT',"Invalid text (maximum $max bytes).");
        return $v;
    }
    public static function id(mixed $v): int {
        Problem::require((is_int($v)||is_string($v))&&preg_match('/^[1-9][0-9]{0,9}$/D',(string)$v)===1,'INPUT','A positive record identifier is required.');
        return (int)$v;
    }
    public static function integer(mixed $v,int $min=0,int $max=1000000): int {
        Problem::require((is_int($v)||is_string($v))&&preg_match('/^[0-9]{1,10}$/D',(string)$v)===1,'INPUT','A whole number is required.');
        $n=(int)$v;
        Problem::require($n>=$min&&$n<=$max,'INPUT','Whole number outside allowed range.');
        return $n;
    }
    public static function choice(mixed $v,array $allowed): string {
        Problem::require(is_string($v)&&in_array($v,$allowed,true),'INPUT','Invalid selection.');
        return $v;
    }
    public static function key(mixed $v): string {
        Problem::require(is_string($v)&&preg_match('/^[A-Za-z0-9_-]{16,100}$/D',$v)===1,'INPUT','A valid submission identifier is required.');
        return $v;
    }
    public static function email(mixed $v): string {
        $v=self::text($v,254);
        $at=strrpos($v,'@');
        Problem::require($at!==false,'EMAIL','Enter a valid email address.');
        $domain=substr($v,$at+1);
        if(function_exists('idn_to_ascii'))$domain=idn_to_ascii($domain,IDNA_DEFAULT,INTL_IDNA_VARIANT_UTS46)?:'';
        $email=substr($v,0,$at).'@'.strtolower($domain);
        Problem::require(filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'EMAIL','Enter a valid email address.');
        return $email;
    }
    public static function username(mixed $v): string {
        $s=self::text($v,50);
        Problem::require(preg_match('/^[A-Za-z][A-Za-z0-9_.-]{2,49}$/D',$s)===1,'USERNAME','Use 3-50 letters, numbers, dots, underscores or hyphens.');
        return strtolower($s);
    }
    public static function date(mixed $v): string {
        $s=self::text($v,10);
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$s);
        Problem::require($d!==false&&$d->format('Y-m-d')===$s,'DATE','Use a valid YYYY-MM-DD date.');
        return $s;
    }
    public static function version(array $row,mixed $expected): void {
        Problem::require((int)$row['record_version']===self::integer($expected,1),'STALE_RECORD','This record changed. Reload it before trying again.',409);
    }
    public static function exactKeys(array $a,array $keys):void {
        Problem::require(array_diff(array_keys($a),$keys)===[],'INPUT','Unexpected fields were rejected.');
    }
}
