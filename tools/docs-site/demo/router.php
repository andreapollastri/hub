<?php

/**
 * The demo installation behind the TLS proxy of shots.mjs: the application sees an HTTPS request, so every address
 * it prints (the clone address above all) starts with https://hub.example.com.
 *
 *   php -S 127.0.0.1:8123 -t public tools/docs-site/demo/router.php
 */
$_SERVER['HTTPS'] = 'on';
$_SERVER['SERVER_PORT'] = 443;

$public = dirname(__DIR__, 3).'/public';
$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if ($uri !== '/' && is_file($public.$uri)) {
    return false;
}

$app = require __DIR__.'/hub.php';

// The version under the name of Hub would make every picture look old at the next release: only the page about it says it.
if (! str_starts_with($uri, '/updates')) {
    $app->booted(static fn () => config(['app.version' => null]));
}

$app->handleRequest(Illuminate\Http\Request::capture());
