<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database, Crypto, Clock};

final class RateLimiter {
    public function __construct(private Database $db, private Crypto $crypto, private Clock $clock) {}

    /** Call outside a business transaction: denial must not roll these counters back. */
    public function take(string $scope, int $limit, int $seconds): bool {
        return $this->reserve($scope, $limit, $seconds, 0);
    }

    /** First attempt anchors the window. A full credential budget blocks for 15 minutes,
     * even if a five-minute wall-clock boundary passes. It never disables the account. */
    public function credential(string $scope, int $limit = 5): bool {
        return $this->reserve('credential:'.$scope, $limit, 300, 900);
    }

    public function credentialSucceeded(string $scope): void {
        $key = $this->crypto->digest('credential:'.$scope).':300';
        $this->db->transaction(function () use ($key) {
            $r = $this->db->lock('SELECT * FROM rate_limits WHERE id=?', [$key]);
            if ($r) $this->db->update('rate_limits', $key, ['count'=>0,'window_start'=>$this->clock->timestamp(),'blocked_until'=>0]);
        });
    }

    private function reserve(string $scope, int $limit, int $seconds, int $cooldown): bool {
        return $this->db->transaction(function () use ($scope, $limit, $seconds, $cooldown) {
            $now = $this->clock->timestamp();
            $key = $this->crypto->digest($scope).':'.$seconds;
            if ($this->db->driver->dialect() === 'mysql') {
                $this->db->run('INSERT INTO rate_limits (id,count,window_start,blocked_until) VALUES (?,0,?,0) ON DUPLICATE KEY UPDATE id=id', [$key,$now]);
            } else {
                $this->db->run('INSERT OR IGNORE INTO rate_limits (id,count,window_start,blocked_until) VALUES (?,0,?,0)', [$key,$now]);
            }
            $r = $this->db->lock('SELECT * FROM rate_limits WHERE id=?', [$key]);
            if ((int)$r['blocked_until'] > $now) return false;
            $start = (int)$r['window_start'];
            $count = (int)$r['count'];
            if ($now >= $start + $seconds) { $start = $now; $count = 0; }
            if ($count >= $limit) return false;
            $count++;
            $blocked = $cooldown && $count >= $limit ? $now + $cooldown : 0;
            $this->db->update('rate_limits', $key, ['count'=>$count,'window_start'=>$start,'blocked_until'=>$blocked]);
            return true;
        });
    }
}
