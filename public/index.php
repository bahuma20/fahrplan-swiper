<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path ?? '', '/api/')) {
    $backend = getenv('FAHRPLAN_BACKEND_DIR') ?: dirname(__DIR__) . '/backend';
    require $backend . '/api.php';
    exit;
}

$index = __DIR__ . '/browser/index.html';
if (!is_file($index)) {
    header('Content-Type: text/plain; charset=utf-8');
    exit('Bitte zuerst lando npm ci und lando npm run build ausführen.');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
readfile($index);
