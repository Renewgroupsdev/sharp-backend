<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// On the live server the API is served from /sharp/backend through the root .htaccess, which rewrites into public/. PHP then
// reports /sharp/backend/public/index.php as the script, so tell Laravel its real base path or no route is found.
if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/sharp/backend/')) {
    $_SERVER['SCRIPT_NAME'] = '/sharp/backend/index.php';
    $_SERVER['PHP_SELF'] = '/sharp/backend/index.php';
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
