<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Config {
    public function __construct(private array $values) {
    }
    public static function load(string $file): self {
        $values=[];
        if (is_file($file)) foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $line=trim($line);
            if ($line==='' || $line[0]==='#') continue;
            [$k,$v]=array_pad(explode('=', $line, 2),2,'');
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/D',$k)) throw new \RuntimeException('Invalid configuration key.');
            $values[$k]=trim($v,"\"'");
        }
        return new self($values);
    }
    public function get(string $k, string $default=''): string {
        return (string)($this->values[$k]??$default);
    }
    public function int(string $k, int $d=0): int {
        return (int)$this->get($k,(string)$d);
    }
    public function production(): bool {
        return $this->get('APP_ENV')==='production';
    }
    public function key(string $k): string {
        $x=base64_decode($this->get($k),true);
        if ($x===false || strlen($x)!==32) throw new \RuntimeException("Missing/invalid $k; run the private key setup.");
        return $x;
    }
    public function all(): array {
        return $this->values;
    }
}
