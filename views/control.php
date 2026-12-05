<?php
declare(strict_types=1);
http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo 'This page is no longer available. Open EC-IPOMS at its saved address; start the host from the computer.';
