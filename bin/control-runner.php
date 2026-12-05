#!/usr/bin/env php
<?php
declare(strict_types=1);
// This compatibility entrypoint never loads a profile, database or Docker socket.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
fwrite(STDERR,"POS Controls were removed. Start EC-IPOMS from Docker Desktop or the saved start script on the host computer.
");
exit(1);
