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
} elseif (!function_exists('symfony_rust_parse_globals')) {
    throw new LogicException('Missing direct request dispatch.');
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new LogicException('Unexpected request source.');
}

class DerivedRequest extends Request
{
}

$server = [
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/products/1',
    'SERVER_NAME' => 'localhost',
    'SERVER_PORT' => '80',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_HOST' => 'localhost',
];
$many = $server;
for ($i = 0; $i < 32; ++$i) {
    $many['HTTP_X_CUSTOM_'.$i] = 'value'.$i;
}
$method = 'POST';
$file = ['error' => \UPLOAD_ERR_NO_FILE, 'name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0];
$factory = static fn (...$args) => new Request(...$args);
$results = [];
foreach ([
    'globalsEmpty' => [],
    'globalsGet' => ['REQUEST_METHOD' => 'GET'],
    'globalsStore' => $server,
    'globalsPost' => ['REQUEST_METHOD' => 'POST'] + $server,
    'globalsHeaders' => $many,
    'globalsFiles' => ['REQUEST_METHOD' => 'POST'] + $server,
    'globalsReference' => ['REQUEST_METHOD' => &$method] + $server,
    'globalsBinary' => ['REQUEST_METHOD' => "PUT\0"] + $server,
    'globalsLower' => ['REQUEST_METHOD' => 'query'] + $server,
    'globalsParseFallback' => ['REQUEST_METHOD' => 'PATCH'] + $server,
    'globalsDerived' => $server,
    'globalsFactory' => $server,
] as $name => $input) {
    $_SERVER = $input;
    $_GET = 'globalsEmpty' === $name ? [] : ['q' => 'one'];
    $_COOKIE = 'globalsEmpty' === $name ? [] : ['mode' => 'compact'];
    $_POST = 'globalsEmpty' === $name ? [] : ['body' => 'value'];
    $_FILES = 'globalsFiles' === $name ? ['file' => $file] : [];
    Request::setFactory('globalsFactory' === $name ? $factory : null);
    $class = 'globalsDerived' === $name ? DerivedRequest::class : Request::class;
    $check = static function (Request $request) use ($class, $name, $input): void {
        if ($request::class !== $class || $request->server->all() !== $input
            || $request->query->all() !== $_GET || $request->cookies->all() !== $_COOKIE
            || $request->request->all() !== $_POST
            || $request->files->all() !== ('globalsFiles' === $name ? ['file' => null] : [])
            || $request->headers->get('host') !== ($input['HTTP_HOST'] ?? null)
        ) {
            throw new LogicException('Unexpected request for '.$name);
        }
    };
    for ($i = 0; $i < 100; ++$i) {
        $check($class::createFromGlobals());
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $request = $class::createFromGlobals();
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    $check($request);
    unset($request);
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
