<?php
declare(strict_types=1);
namespace Eclissi\Core;
/** All money is integer centavos; stock is integer 1/10,000 base-unit quantities. */
final class Decimal {
    public static function parse(mixed $v,int $scale=2,bool $signed=false): int {
        Problem::require(is_string($v)||is_int($v),'DECIMAL','Send amounts as decimal text, not binary floating-point numbers.');
        $s=(string)$v;
        $pattern=$signed?'/^(-?)([0-9]{1,8})(?:\.([0-9]{1,'.$scale.'}))?$/D':'/^()([0-9]{1,8})(?:\.([0-9]{1,'.$scale.'}))?$/D';
        Problem::require(preg_match($pattern,$s,$m)===1,'DECIMAL','Invalid decimal amount.');
        $n=(int)$m[2]*(10**$scale)+(int)str_pad($m[3]??'',$scale,'0');
        return ($m[1]??'')==='-'?-$n:$n;
    }
    public static function format(int $v,int $scale=2):string {
        $base=10**$scale;
        return ($v<0?'-':'').intdiv(abs($v),$base).'.'.str_pad((string)(abs($v)%$base),$scale,'0',STR_PAD_LEFT);
    }
    public static function divide(int $n,int $d):int {
        Problem::require($d>0,'DECIMAL','Invalid divisor.');
        return ($n<0?-1:1)*intdiv(abs($n)+intdiv($d,2),$d);
    }
    public static function multiply(int $a,int $b,int $scale=4):int {
        Problem::require(abs($a)<=1000000000000&&abs($b)<=1000000,'RANGE','Quantity exceeds safe range.');
        return self::divide($a*$b,10**$scale);
    }
}
