<?php
// A changed asset gets a changed URL even when a browser still has an older cached copy.
$ecipomsAssetVersion = static function (string $name): string {
    $path = dirname(__DIR__).'/public/assets/'.$name;
    $digest = is_file($path) && is_readable($path) ? @hash_file('sha256', $path) : false;
    return is_string($digest) ? $digest : '0.7.8';
};
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="theme-color" content="#8a3028"><meta name="mobile-web-app-capable" content="yes"><link rel="manifest" href="/manifest.webmanifest"><link rel="icon" type="image/svg+xml" href="/assets/pos-icon.svg"><title>Eclissi Cafe | EC-IPOMS</title><link rel="stylesheet" href="/assets/app.css?v=<?= $ecipomsAssetVersion('app.css') ?>"><link rel="stylesheet" href="/assets/auth-v064.css?v=<?= $ecipomsAssetVersion('auth-v064.css') ?>"><link rel="stylesheet" href="/assets/inventory-v064.css?v=<?= $ecipomsAssetVersion('inventory-v064.css') ?>"><link rel="stylesheet" href="/assets/reports-v064.css?v=<?= $ecipomsAssetVersion('reports-v064.css') ?>"><link rel="stylesheet" href="/assets/payment-qr-v064.css?v=<?= $ecipomsAssetVersion('payment-qr-v064.css') ?>"><link rel="stylesheet" href="/assets/service-v064.css?v=<?= $ecipomsAssetVersion('service-v064.css') ?>"><script type="module" src="/assets/app.js?v=<?= $ecipomsAssetVersion('app.js') ?>"></script></head>
<body><div id="app"><div class="loading"><span class="emblem">e</span><h1>Eclissi Cafe</h1><p>Opening your workspace...</p></div></div><div id="toast" role="status" aria-live="polite"></div><dialog id="modal"></dialog><noscript>This application requires JavaScript for its forms and status displays.</noscript></body>
</html>
