<?php
declare(strict_types=1);
// Synthetic browser-test mailbox helper; never routed by public/index.php.
if(PHP_SAPI!=='cli'||!getenv('ECIPOMS_HTTP_FIXTURE'))exit(1);
$dir=realpath(getenv('ECIPOMS_HTTP_FIXTURE'));
if(!$dir||!str_starts_with(basename($dir),'ec-ipoms-browser-'))exit(1);
$root=dirname(__DIR__,2);require $root.'/bootstrap.php';require $root.'/tests/SqlitePdoDriver.php';
$db=new Eclissi\Core\Database(new EclissiTests\SqlitePdoDriver($dir.'/app.sqlite'));
$command=$argv[1]??'';$recipient=$argv[2]??'';
if($command==='mail'){
    if(!str_ends_with($recipient,'@example.test'))exit(1);
    $purpose=$argv[3]??'invitation';
    $row=$db->one('SELECT * FROM email_outbox WHERE recipient=? AND purpose=? ORDER BY created_at DESC,id DESC LIMIT 1',[$recipient,$purpose]);
    if(!$row)throw new RuntimeException('Synthetic message missing');
    $app=json_decode(file_get_contents($dir.'/config.json'),true,64,JSON_THROW_ON_ERROR);$worker=json_decode(file_get_contents($dir.'/worker.json'),true,64,JSON_THROW_ON_ERROR);
    $kp=sodium_crypto_box_keypair_from_secretkey_and_publickey(base64_decode($worker['OUTBOX_PRIVATE_KEY']),base64_decode($app['OUTBOX_PUBLIC_KEY']));
    $raw=sodium_crypto_box_seal_open(base64_decode($row['ciphertext']),$kp);echo $raw;exit;
}
if($command==='facts'){
    $out=[];foreach(['staff','invitations','customer_orders','payments','sales_invoices','purchases','inventory_counts','business_days','financial_entries']as $t)$out[$t]=$db->one("SELECT COUNT(*) AS n FROM `$t`")['n'];
    $out['staff_profiles']=$db->rows('SELECT id,username,role_id,is_owner,status FROM staff ORDER BY id');
    $out['counts']=$db->rows('SELECT expected_stock,counted_stock,variance FROM inventory_counts ORDER BY id');
    $out['stock']=$db->rows('SELECT current_stock FROM inventory_items ORDER BY id');
    echo json_encode($out,JSON_THROW_ON_ERROR);exit;
}
exit(1);
