<?php

declare(strict_types=1);
if (getenv('OPENVK_DISPLAY_ERRORS') === '1') {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
}
error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . "/../bootstrap.php";
bootstrap_openvk();
