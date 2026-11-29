<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($path !== '/' && $path !== '/index.php') { http_response_code(404); exit('Not found'); }
}

require dirname(__DIR__).'/terminal.php';
