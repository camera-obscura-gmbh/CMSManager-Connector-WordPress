<?php
declare(strict_types=1);

if (getenv('CMSMANAGER_BROWSER') === '1') {
    return false;
}

// The fixture server listens on loopback and simulates the hosting web server's HTTPS flag.
$_SERVER['HTTPS'] = 'on';
if (str_starts_with($_SERVER['REQUEST_URI'], '/api/index.php/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    $_SERVER['PHP_SELF'] = '/api/index.php';
    $_SERVER['PATH_INFO'] = substr($_SERVER['REQUEST_URI'], strlen('/api/index.php'));
    require 'api/index.php';
} else {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    require 'index.php';
}
