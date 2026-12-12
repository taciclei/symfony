<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;
use SymfonyRustIntegration\Scenario;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
if ('cli' === \PHP_SAPI) {
    [$mode, $directory, $expectedNative, $authoritative] = array_slice($argv, 1);
} else {
    parse_str($_SERVER['QUERY_STRING'], $query);
    $mode = $query['mode'];
    $directory = $_SERVER['SYMFONY_LIFECYCLE_DIR'];
    $expectedNative = $_SERVER['SYMFONY_EXPECT_NATIVE'];
    $authoritative = $_SERVER['SYMFONY_AUTHORITATIVE'];
    header('Content-Type: application/json');
}

Scenario::check(('1' === $expectedNative) === extension_loaded('symfony_rust'), 'The extension selection does not match the requested backend.');
Scenario::check(('1' === $authoritative) === $loader->isClassMapAuthoritative(), 'Unexpected Composer autoload mode.');
Scenario::check(!class_exists('SymfonyRustIntegration\\MissingClass'), 'An autoload miss resolved to a class.');
Scenario::check(realpath((new ReflectionClass(EventDispatcher::class))->getFileName()) === realpath(dirname(__DIR__, 2).'/src/Symfony/Component/EventDispatcher/EventDispatcher.php'), 'Composer loaded EventDispatcher from another checkout.');
$metadata = ['pid' => getmypid(), 'mode' => $mode, 'authoritative' => $loader->isClassMapAuthoritative(), 'opcache' => (bool) (opcache_get_status(false)['opcache_enabled'] ?? false)];

if (in_array($mode, ['fatal', 'exit'], true)) {
    $native = null;
    register_shutdown_function(static function () use (&$native, $metadata, $mode): void {
        echo json_encode($metadata + ['native' => $native, 'shutdown' => true, 'fatal' => 'fatal' === $mode && \E_ERROR === (error_get_last()['type'] ?? null)], \JSON_THROW_ON_ERROR);
    });
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener('stop', static function () use (&$native, $mode): void {
        $native = in_array('symfony_rust_call_listeners', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
        if ('exit' === $mode) {
            exit;
        }
        throw new RuntimeException('Expected lifecycle probe failure.');
    });
    $dispatcher->dispatch(new Event(), 'stop');
    throw new LogicException('The terminating listener returned.');
}

Scenario::check(in_array($mode, ['compiled', 'debug'], true), 'Unknown lifecycle mode.');
$result = Scenario::run($directory.'/'.$mode, 'debug' === $mode);
echo json_encode($metadata + $result, \JSON_THROW_ON_ERROR);
