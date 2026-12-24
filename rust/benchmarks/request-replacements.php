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
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
} elseif (!function_exists('symfony_rust_request_replacements')) {
    throw new LogicException('Missing native replacements.');
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new LogicException('Unexpected request source.');
}

$server = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.test', 'HTTP_X_SITE' => 'old'];
$source = new Request(['q' => 1], ['body' => 'one'], ['id' => 1], ['cart' => 'one'], [], $server, 'payload');
$route = new Request(attributes: ['_format' => 'xml']);
$explicit = new Request();
$explicit->setRequestFormat('json');
$changed = ['REQUEST_METHOD' => 'POST', 'HTTP_X_SITE' => 'new'];
$file = ['name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0, 'error' => \UPLOAD_ERR_NO_FILE];
$results = [];
foreach ([
    'duplicateNone' => [$source, []],
    'duplicateQuery' => [$source, [['q' => 2]]],
    'duplicatePost' => [$source, [null, ['body' => 'two']]],
    'duplicateRoute' => [$source, [null, null, ['id' => 2]]],
    'duplicateCookies' => [$source, [null, null, null, []]],
    'duplicateFile' => [$source, [null, null, null, null, ['file' => $file]]],
    'duplicateServer' => [$source, [null, null, null, null, null, $changed]],
    'duplicateAll' => [$source, [[], [], [], [], [], $changed]],
    'duplicateFormat' => [$route, [null, null, ['id' => 2]]],
    'duplicateOverride' => [$route, [null, null, ['_format' => 'json']]],
    'duplicateNull' => [$route, [null, null, ['_format' => null]]],
    'duplicateCached' => [$explicit, []],
] as $name => [$base, $args]) {
    $check = static function (Request $copy) use ($base, $args, $name): void {
        foreach (['query', 'request', 'attributes', 'cookies', 'files', 'server'] as $i => $key) {
            $expected = $args[$i] ?? $base->{$key}->all();
            if ('attributes' === $key && $base->attributes->has('_format')) {
                $expected += ['_format' => $base->attributes->get('_format')];
            }
            if ('files' === $key && $expected) {
                $expected = ['file' => null];
            }
            if ($base->{$key} === $copy->{$key} || $expected !== $copy->{$key}->all()) {
                throw new LogicException('Unexpected '.$key.' for '.$name);
            }
        }
        if ($copy->headers === $base->headers || $copy->headers->get('x-site') !== (isset($args[5]) ? 'new' : $base->headers->get('x-site'))
            || $copy->getRequestFormat(null) !== ($args[2]['_format'] ?? $base->getRequestFormat(null))
            || $base->getContent() !== $copy->getContent()) {
            throw new LogicException('Unexpected request for '.$name);
        }
    };
    for ($i = 0; $i < 100; ++$i) {
        $check($base->duplicate(...$args));
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $copy = $base->duplicate(...$args);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    $check($copy);
    unset($copy);
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
