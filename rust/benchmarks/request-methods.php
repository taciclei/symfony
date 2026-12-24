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

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected Request source.');
}

$get = new Request(server: ['REQUEST_METHOD' => 'GET']);
$missing = new Request();
$patch = new Request(server: ['REQUEST_METHOD' => 'pAtCh']);
$query = new Request(server: ['REQUEST_METHOD' => 'QUERY']);
$purge = new Request(server: ['REQUEST_METHOD' => 'PURGE']);
$bytes = new Request(server: ['REQUEST_METHOD' => "x\0\xff"]);
$reset = new Request();
$override = new Request(server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'put']);
$forbidden = new Request(server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'HEAD']);
$cases = [
    'methodCached' => [static fn () => $get->getMethod(), 'GET'],
    'methodReal' => [static fn () => $get->getRealMethod(), 'GET'],
    'methodDefault' => [static fn () => $missing->getRealMethod(), 'GET'],
    'methodMixed' => [static fn () => $patch->getRealMethod(), 'PATCH'],
    'methodExact' => [static fn () => $get->isMethod('GET'), true],
    'methodFold' => [static fn () => $patch->isMethod('paTCh'), true],
    'methodDifferent' => [static fn () => $get->isMethod('post'), false],
    'methodBinary' => [static fn () => $bytes->isMethod("x\0\xff"), true],
    'methodSafe' => [static fn () => $get->isMethodSafe(), true],
    'methodUnsafe' => [static fn () => $patch->isMethodSafe(), false],
    'methodIdempotent' => [static fn () => $purge->isMethodIdempotent(), true],
    'methodNonIdempotent' => [static fn () => $patch->isMethodIdempotent(), false],
    'methodCacheable' => [static fn () => $query->isMethodCacheable(), true],
    'methodUncacheable' => [static fn () => $purge->isMethodCacheable(), false],
    'methodReset' => [static function () use ($reset) {
        $reset->setMethod('GET');

        return $reset->getMethod();
    }, 'GET'],
    'methodPost' => [static function () use ($reset) {
        $reset->setMethod('POST');

        return $reset->getMethod();
    }, 'POST'],
    'methodOverride' => [static function () use ($override) {
        $override->setMethod('post');

        return $override->getMethod();
    }, 'PUT'],
    'methodForbidden' => [static function () use ($forbidden) {
        $forbidden->setMethod('POST');

        return $forbidden->getMethod();
    }, 'POST'],
    'methodFirstPredicate' => [static function () use ($reset) {
        $reset->setMethod('GET');

        return $reset->isMethodSafe();
    }, true],
    'methodDispatch' => [static function () use ($override) {
        $override->setMethod('POST');

        return [$override->isMethod('put'), $override->getMethod(), $override->isMethodIdempotent(), $override->isMethodCacheable(), $override->getRealMethod()];
    }, [true, 'PUT', true, false, 'POST']],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
