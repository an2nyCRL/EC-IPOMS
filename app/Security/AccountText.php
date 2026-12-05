<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\Problem;

/** Human account details use character limits, matching their VARCHAR columns and forms. */
final class AccountText {
    public static function trim(string $value):string {
        Problem::require(preg_match('//u',$value)===1,'INPUT','Enter valid text.');
        if(class_exists(\Normalizer::class))$value=\Normalizer::normalize($value,\Normalizer::FORM_C)?:$value;
        // Unicode separators, ASCII whitespace and BOM match JavaScript String.trim.
        return preg_replace('/^[\p{Z}\x{0009}-\x{000D}\x{FEFF}]+|[\p{Z}\x{0009}-\x{000D}\x{FEFF}]+$/u','',$value)??$value;
    }
    public static function value(mixed $value,int $maximum,bool $required=true):string {
        Problem::require(is_string($value),'INPUT','A text value is required.');
        $value=self::trim($value);$length=preg_match_all('/./us',$value);
        Problem::require($length!==false&&$length<=$maximum&&(!$required||$value!=='')
            &&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$value),
            'INPUT','Use a valid value of '.$maximum.' characters or fewer.');
        return $value;
    }
}
