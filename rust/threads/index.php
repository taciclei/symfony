<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;

// The worker script of FrankenPHP: each thread keeps its own kernel.
ignore_user_abort(true);
$kernel = require __DIR__.'/app.php';
$handler = static function () use ($kernel) {
    $request = Request::createFromGlobals();
    $response = $kernel->handle($request);
    $response->headers->set('X-Extension', extension_loaded('symfony_rust') ? '1' : '0');
    $response->send();
    $kernel->terminate($request, $response);
};
while (frankenphp_handle_request($handler)) {
}
