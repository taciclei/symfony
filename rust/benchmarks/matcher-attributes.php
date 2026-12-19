<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;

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

final class ForwardingAttributeBag extends ParameterBag
{
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->parameters[$key] ?? $default;
    }
}

foreach ([Request::class, ParameterBag::class, AttributesRequestMatcher::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$measurements = [];
foreach ([1, 2, 4, 8, 16, 24, 32, 48, 64] as $width) {
    $values = $rules = [];
    for ($i = 0; $i < $width; ++$i) {
        $values['attr'.$i] = 'product_'.$i;
        $rules['attr'.$i] = '^product_'.$i.'$';
    }
    $matcher = new AttributesRequestMatcher($rules);
    $last = 'attr'.($width - 1);
    $request = new Request(attributes: $values);
    foreach (['map', 'virtual'] as $kind) {
        if ('virtual' === $kind) {
            $request->attributes = new ForwardingAttributeBag($values);
        }
        $case = $kind.' '.$width;
        if (!$matcher->matches($request)) {
            throw new RuntimeException('Unexpected initial rejection for '.$case);
        }
        $request->attributes->set($last, 'changed');
        if ($matcher->matches($request)) {
            throw new RuntimeException('Ignored the changed final value for '.$case);
        }
        $request->attributes->set($last, $values[$last]);
        for ($i = 0; $i < 100; ++$i) {
            if (!$matcher->matches($request)) {
                throw new RuntimeException('Unexpected warmup rejection for '.$case);
            }
        }

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            if (!$matcher->matches($request)) {
                throw new RuntimeException('Unexpected rejection for '.$case);
            }
        }
        $measurements[$case] = (hrtime(true) - $start) / $iterations;
    }
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
