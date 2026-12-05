#!/usr/bin/env php
<?php
declare(strict_types=1);
// Fresh installation preparation only; no application HTTP route loads this file.
require dirname(__DIR__, 2).'/bootstrap.php';
use Eclissi\Core\Config;

$root = dirname(__DIR__, 2);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
try {
    $marker = $root.'/storage/private/fresh-install.started';
    if (is_link($root.'/storage') || is_link($root.'/storage/private') || is_link($marker)
        || !is_file($marker) || trim((string)file_get_contents($marker)) !== 'ec-ipoms-fresh-063') {
        throw new RuntimeException('Run the fresh installer from an untouched extracted bundle.');
    }
    $mode = $argv[1] ?? '';
    if ($mode === 'prepare') {
        // Refuse either unsafe target before changing the other private file.
        freshRequireRegular($root.'/.env');
        freshRequireRegular($root.'/storage/private/worker.env');
        $app = Config::load($root.'/.env')->all();
        $worker = Config::load($root.'/storage/private/worker.env')->all();
        if (($app['APP_ENV'] ?? '') !== 'development' || ($app['BILLING_MODE'] ?? '') !== 'demo'
            || ($app['APP_ORIGIN'] ?? '') !== 'http://localhost:8088'
            || ($worker['MAIL_TRANSPORT'] ?? '') !== 'file'
            || empty($app['DEPLOYMENT_EPOCH'])
            || ($app['DEPLOYMENT_EPOCH'] ?? '') !== ($worker['DEPLOYMENT_EPOCH'] ?? '')
            || ($app['OUTBOX_PUBLIC_KEY'] ?? '') !== ($worker['OUTBOX_PUBLIC_KEY'] ?? '')
            || is_file($root.'/storage/private/demo-access.json')
            || is_file($root.'/storage/private/demo-owner-access.json')) {
            throw new RuntimeException('Fresh development configuration did not match the expected unseeded state.');
        }
        $app['DEMO_OWNER_SHOWCASE'] = '0';
        $app['DEMO_OWNER_LAN_SHOWCASE'] = '0';
        $worker['APP_ORIGIN'] = $app['APP_ORIGIN'];
        $worker['MAIL_FROM'] = 'demo@ecipoms.example.test';
        $worker['MAIL_FROM_NAME'] = 'Eclissi Cafe - Local demonstration';
        $worker['MAIL_SINK_DIR'] = '/app/storage/mail';
        freshWriteExisting($root.'/.env', $app);
        freshWriteExisting($root.'/storage/private/worker.env', $worker);
        echo "Prepared private file-mail settings. No owner or employee account was created; SMTP delivery is not configured.\n";
    } elseif ($mode === 'network') {
        $path = $root.'/storage/private/lan-app.env';
        freshRequireRegular($path);
        freshRequireRegular($root.'/storage/private/lan-compose.env');
        $app = Config::load($path)->all();
        $compose = Config::load($root.'/storage/private/lan-compose.env');
        if (($app['APP_ENV'] ?? '') !== 'development' || ($app['BILLING_MODE'] ?? '') !== 'demo'
            || ($app['LAN_ENABLED'] ?? '') !== '1'
            || ($app['TRUSTED_PROXY_IPS'] ?? '') !== '172.30.85.2'
            || $compose->get('COMPOSE_PROJECT_NAME') !== 'ec-ipoms-fresh-063') {
            throw new RuntimeException('New LAN profile did not match the isolated fresh stack.');
        }
        $app['TRUSTED_PROXY_IPS'] = '172.30.91.2';
        freshWriteExisting($path, $app);
        echo "Prepared the isolated fresh-stack proxy address.\n";
    } else {
        throw new RuntimeException('Choose prepare or network.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Fresh setup stopped: ".$error->getMessage()."\n");
    exit(1);
}

function freshRequireRegular(string $path): void {
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Expected a regular newly generated private file.');
    if (!is_readable($path) || !is_writable($path) || !is_writable(dirname($path))) {
        throw new RuntimeException('New private configuration is not readable and writable by this installer.');
    }
}

function freshWriteExisting(string $path, array $values): void {
    freshRequireRegular($path);
    foreach ($values as $key => $value) {
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/D', (string)$key)
            || str_contains((string)$value, "\n") || str_contains((string)$value, "\r")) {
            throw new RuntimeException('Unsafe private configuration field.');
        }
    }
    $text = implode("\n", array_map(fn($key) => $key.'='.$values[$key], array_keys($values)))."\n";
    $old = umask(0077);
    $temp = $path.'.fresh-'.bin2hex(random_bytes(8));
    try {
        $handle = fopen($temp, 'x');
        if (!$handle) throw new RuntimeException('Cannot prepare private configuration.');
        try {
            if (fwrite($handle, $text) !== strlen($text)) throw new RuntimeException('Incomplete private configuration write.');
        } finally { fclose($handle); }
        chmod($temp, 0600);
        if (!rename($temp, $path)) throw new RuntimeException('Cannot publish private configuration.');
    } finally {
        if (is_file($temp)) unlink($temp);
        umask($old);
    }
}
