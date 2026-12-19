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
    throw new RuntimeException('Unexpected request source.');
}

$server = [
    'REQUEST_URI' => '/en/product/42?currency=EUR',
    'REQUEST_METHOD' => 'post',
    'HTTP_X_HTTP_METHOD_OVERRIDE' => 'put',
    'HTTP_ACCEPT_CHARSET' => 'utf-8',
    'HTTP_ACCEPT_ENCODING' => 'br, gzip;q=0.5',
    'HTTP_ACCEPT_LANGUAGE' => 'fr-CA, fr;q=0.7',
    'HTTP_ACCEPT' => 'application/json, text/plain;q=0.5',
];
$request = new Request(server: $server);
$child = new class([], [], [], [], [], $server) extends Request {};
$other = new Request(server: ['REQUEST_URI' => '/other', 'HTTP_ACCEPT_LANGUAGE' => 'en-US']);
$empty = new Request();
$cases = [
    'readerRequestUri' => [static fn () => $request->getRequestUri(), '/en/product/42?currency=EUR'],
    'readerCharsets' => [static fn () => $request->getCharsets(), ['utf-8']],
    'readerEncodings' => [static fn () => $request->getEncodings(), ['br', 'gzip']],
    'readerTypes' => [static fn () => $request->getAcceptableContentTypes(), ['application/json', 'text/plain']],
    'readerEmptyCharsets' => [static fn () => $empty->getCharsets(), []],
    'readerEmptyEncodings' => [static fn () => $empty->getEncodings(), []],
    'readerEmptyTypes' => [static fn () => $empty->getAcceptableContentTypes(), []],
    'readerInheritedMethod' => [static fn () => $child->getMethod(), 'PUT'],
    'readerInheritedExact' => [static fn () => $child->isMethod('put'), true],
    'readerInheritedIdempotent' => [static fn () => $child->isMethodIdempotent(), true],
    'readerInheritedCacheable' => [static fn () => $child->isMethodCacheable(), false],
    'readerInheritedUri' => [static fn () => $child->getRequestUri(), '/en/product/42?currency=EUR'],
    'readerInheritedPath' => [static fn () => $child->getPathInfo(), '/en/product/42'],
    'readerInheritedLanguages' => [static fn () => $child->getLanguages(), ['fr_CA', 'fr']],
    'readerAlternatingPaths' => [static fn () => [$other->getPathInfo(), $request->getPathInfo()], ['/other', '/en/product/42']],
    'readerAlternatingLanguages' => [static fn () => [$request->getLanguages(), $other->getLanguages()], [['fr_CA', 'fr'], ['en_US']]],
    'readerIntendedAndReal' => [static fn () => [$request->getMethod(), $request->getRealMethod()], ['PUT', 'POST']],
    'readerNamedPredicate' => [static fn () => $request->isMethod(method: 'pUt'), true],
    'readerPredicates' => [static fn () => [$request->isMethodSafe(), $request->isMethodIdempotent(), $request->isMethodCacheable()], [false, true, false]],
    'readerFirstAccess' => [static function () use ($server) {
        $fresh = new Request(server: $server);

        return [$fresh->getMethod(), $fresh->getPathInfo(), $fresh->getLanguages(), $fresh->getAcceptableContentTypes(), $fresh->getEncodings(), $fresh->getCharsets()];
    }, ['PUT', '/en/product/42', ['fr_CA', 'fr'], ['application/json', 'text/plain'], ['br', 'gzip'], ['utf-8']]],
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
