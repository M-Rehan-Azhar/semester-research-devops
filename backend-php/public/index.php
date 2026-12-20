<?php

declare(strict_types=1);

use App\Bootstrap;
use App\Http\Request;

// With `php -S ... public/index.php`, let the built-in server serve real files.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/vendor/autoload.php';

Bootstrap::kernel()->handle(Request::fromGlobals())->send();
