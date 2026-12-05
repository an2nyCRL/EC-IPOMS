<?php
declare(strict_types=1);
// Development server: never expose the repository, .env, storage or vendor directories.
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/');
if(preg_match('~^/assets/[a-zA-Z0-9_-]+\.(css|js|svg|png)$~D',$path)&&is_file(__DIR__.$path))return false;
require __DIR__.'/index.php';
