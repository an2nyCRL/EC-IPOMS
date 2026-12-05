<?php
declare(strict_types=1);
namespace Eclissi\Core;
interface Driver {
    public function execute(string $sql,array $params=[]): array;
    public function lastId(): int;
    public function begin(): void;
    public function commit(): void;
    public function rollback(): void;
    public function dialect():string;
}
