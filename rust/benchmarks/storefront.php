<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

if ('fpm-fcgi' !== \PHP_SAPI || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new LogicException('The storefront needs PHP-FPM with OPcache.');
}
$native = 'rust' === $_SERVER['BENCH_BACKEND'];
if ($native !== extension_loaded('symfony_rust') || ($native && !function_exists('symfony_rust_decorator_transfer'))) {
    throw new LogicException('Unexpected storefront backend.');
}
if (('preload' === $_SERVER['BENCH_PRELOAD']) !== class_exists(Request::class, false)) {
    throw new LogicException('Unexpected preload state.');
}

require __DIR__.'/vendor/autoload.php';

$kernel = new Kernel('prod', false);
$kernel->boot();
// SQLite searches attached databases after the empty in-memory database.
// Keep the application mapping unchanged and avoid creating data in the timed request.
$connection = $kernel->getContainer()->get('doctrine')->getConnection();
$connection->executeStatement('ATTACH DATABASE ? AS catalog', [__DIR__.'/catalog.sqlite']);
$connection->executeStatement('PRAGMA query_only = ON');
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->headers->set('X-Storefront-Worker', (string) getmypid());
$response->send(false);
$kernel->terminate($request, $response);
$kernel->shutdown();
