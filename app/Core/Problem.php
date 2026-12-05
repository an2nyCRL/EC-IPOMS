<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Problem extends \RuntimeException {
    public function __construct(public readonly string $type, string $message, public readonly int $status=422, public readonly array $details=[]){
        parent::__construct($message);
    }
    public static function require(bool $ok,string $type,string $message,int $status=422): void {
        if(!$ok)throw new self($type,$message,$status);
    }
}
