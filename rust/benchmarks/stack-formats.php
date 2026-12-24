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
use Symfony\Component\HttpFoundation\RequestStack;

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

foreach ([Request::class, RequestStack::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$stack = new RequestStack();
$child = new class extends RequestStack {};
$request = new Request();
$property = new ReflectionProperty(Request::class, 'formats');
$types = ['application/sample', 'text/sample'];

$cases = [
    'formatWriteString' => [static fn () => $request->setFormat('sample', 'text/sample'), ['text/sample']],
    'formatWriteList' => [static fn () => $request->setFormat('sample', $types), $types],
    'formatReset' => [static fn () => $stack->resetRequestFormats(), null],
    'formatResetChild' => [static fn () => $child->resetRequestFormats(), null],
    'formatCycle' => [static function () use ($stack, $request) {
        $request->setFormat('sample', 'text/sample');
        $stack->resetRequestFormats();
    }, null],
    'formatListCycle' => [static function () use ($stack, $request, $types) {
        $request->setFormat('sample', $types);
        $stack->resetRequestFormats();
    }, null],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        $operation();
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $operation();
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
    $formats = $property->getValue();
    if (null === $expected ? null !== $formats : $expected !== ($formats['sample'] ?? null)) {
        throw new LogicException('Unexpected format registry after '.$name);
    }
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
