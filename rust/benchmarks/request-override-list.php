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

if ('rust' === $mode && !function_exists('symfony_rust_http_disallowed')) {
    throw new LogicException('Missing override list operation.');
}

$method = 'CUSTOM';
$sparse = [-2 => 'PATCH', 7 => 'GET', 'tail' => 'PUT'];
unset($sparse[7]);
$results = [];
foreach ([
    'default' => null,
    'empty' => [],
    'one' => ['PATCH'],
    'three' => ['POST', 'PUT', 'DELETE'],
    'many' => array_fill(0, 64, 'PATCH'),
    'sparse' => $sparse,
    'reference' => [&$method, 'POST'],
    'binary' => ['get', "HEAD\0", "\xff", 'Trace'],
    'scalar' => [true, false, null, 2, 'OPTIONS'],
    'invalid' => ['CONNECT'],
    'last invalid' => ['PATCH', 'POST', 'TRACE'],
] as $case => $methods) {
    $invalid = str_ends_with($case, 'invalid');
    if ('rust' === $mode && $invalid !== symfony_rust_http_disallowed($methods)) {
        throw new LogicException('Expected a native decision for '.$case);
    }
    Request::setAllowedHttpMethodOverride(['PUT']);
    $failures = 0;
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        try {
            Request::setAllowedHttpMethodOverride($methods);
        } catch (InvalidArgumentException) {
            ++$failures;
        }
    }
    $results['override list '.$case] = (hrtime(true) - $start) / $iterations;
    if ($failures !== ($invalid ? $iterations : 0) || ($invalid ? ['PUT'] : $methods) !== Request::getAllowedHttpMethodOverride()) {
        throw new LogicException('Incorrect publication for '.$case);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
