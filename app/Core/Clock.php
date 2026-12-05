<?php
declare(strict_types=1);
namespace Eclissi\Core;
class Clock {
    public function timestamp(): int {
        return time();
    }
    public function now(): string {
        return gmdate('Y-m-d H:i:s',$this->timestamp());
    }
    public function after(int $seconds): string {
        return gmdate('Y-m-d H:i:s',$this->timestamp()+$seconds);
    }
    public function date(): string {
        return (new \DateTimeImmutable('@'.$this->timestamp()))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d');
    }
    public function expired(?string $time): bool {
        return $time!==null && strtotime($time.' UTC')<=$this->timestamp();
    }
}
