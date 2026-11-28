<?php
/*
 * Development server for the status page (status/), with the fixtures as its data:
 *
 *   php -S 127.0.0.1:8081 bin/status-dev.php
 *
 * /status/data/* is served from tests/fixtures/status/ (on the server it is an Apache Alias to the
 * exporter's output directory); everything else from status/. Set STATUS_DATA=DIR to serve the
 * data from another directory instead, e.g. a fresh export.
 */

$root = dirname(__DIR__);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if (str_contains($path, '..') || str_contains($path, "\0")) {
    http_response_code(400);
    return true;
}

if (str_starts_with($path, '/status/data/')) {
    $dir = getenv('STATUS_DATA') ?: $root . '/tests/fixtures/status';
    $file = $dir . '/' . substr($path, strlen('/status/data/'));
} else {
    $file = $root . '/status' . ($path === '/' ? '/index.html' : $path);
}

if (!is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    return true;
}

$types = ['html' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'json' => 'application/json', 'txt' => 'text/plain'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream') . '; charset=utf-8');
header('Cache-Control: no-store');
readfile($file);
return true;
