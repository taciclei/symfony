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

$root = Request::create('https://api.example.test/a/b/index');
$search = Request::create('https://api.example.test:8443/search?q=term&page=2');
$script = new Request(server: [
    'REQUEST_URI' => '/site/front.php/products/1?b=3&a=1',
    'PHP_SELF' => '/site/front.php/products/1',
    'SCRIPT_NAME' => '/site/front.php',
    'SCRIPT_FILENAME' => '/var/www/site/front.php',
    'HTTP_HOST' => 'example.test',
    'SERVER_PORT' => 80,
    'QUERY_STRING' => 'b=3&a=1',
]);
$server = $script->server->all();
$plain = new Request(server: ['REQUEST_URI' => '/list?tag=new', 'HTTP_HOST' => 'example.test', 'QUERY_STRING' => 'tag=new']);
$encoded = Request::create('http://example.test/a%20b?p=a+b&a%5B%5D=1&a%5B%5D=3');
$cases = [
    'pathCached' => [static fn () => $root->getPathInfo(), '/a/b/index'],
    'baseCached' => [static fn () => $root->getBasePath(), ''],
    'baseScript' => [static fn () => $script->getBaseUrl(), '/site/front.php'],
    'basePlain' => [static fn () => $plain->getBaseUrl(), ''],
    'uriPlain' => [static fn () => $root->getUri(), 'https://api.example.test/a/b/index'],
    'uriPort' => [static fn () => $search->getUri(), 'https://api.example.test:8443/search?page=2&q=term'],
    'uriScript' => [static fn () => $script->getUri(), 'http://example.test/site/front.php/products/1?a=1&b=3'],
    'uriEscaped' => [static fn () => $encoded->getUri(), 'http://example.test/a%20b?a%5B0%5D=1&a%5B1%5D=3&p=a%20b'],
    'uriForPath' => [static fn () => $root->getUriForPath('/login'), 'https://api.example.test/login'],
    'uriForScript' => [static fn () => $script->getUriForPath('/order'), 'http://example.test/site/front.php/order'],
    'relativeSame' => [static fn () => $root->getRelativeUriForPath('/a/b/index'), ''],
    'relativePeer' => [static fn () => $root->getRelativeUriForPath('/a/b/c'), 'c'],
    'relativeParent' => [static fn () => $root->getRelativeUriForPath('/a/'), '../'],
    'relativeOutside' => [static fn () => $root->getRelativeUriForPath('/export/data'), '../../export/data'],
    'relativeColon' => [static fn () => $root->getRelativeUriForPath('/a/b/a:b'), './a:b'],
    'relativePassthrough' => [static fn () => $root->getRelativeUriForPath('../index'), '../index'],
    'queryEmpty' => [static fn () => $root->getQueryString(), null],
    'querySingle' => [static fn () => $plain->getQueryString(), 'tag=new'],
    'querySorted' => [static fn () => $script->getQueryString(), 'a=1&b=3'],
    'queryList' => [static fn () => $encoded->getQueryString(), 'a%5B0%5D=1&a%5B1%5D=3&p=a%20b'],
    'queryNormalize' => [static fn () => Request::normalizeQueryString('q=a+b&name=Lee'), 'name=Lee&q=a%20b'],
    'queryRepeat' => [static fn () => Request::normalizeQueryString('q=a&q=b&x=3'), 'q=b&x=3'],
    'queryFlag' => [static fn () => Request::normalizeQueryString('q'), 'q='],
    'newScriptPath' => [static fn () => (new Request(server: $server))->getPathInfo(), '/products/1'],
    'newScriptBase' => [static fn () => (new Request(server: $server))->getBasePath(), '/site'],
    'newScriptUri' => [static fn () => (new Request(server: $server))->getUri(), 'http://example.test/site/front.php/products/1?a=1&b=3'],
    'newPlainPath' => [static fn () => (new Request(server: ['REQUEST_URI' => '/a?tag=1']))->getPathInfo(), '/a'],
    'newPlainUri' => [static fn () => (new Request(server: ['REQUEST_URI' => '/a?tag=1', 'QUERY_STRING' => 'tag=1', 'HTTP_HOST' => 'site.test', 'SERVER_PORT' => 80]))->getUri(), 'http://site.test/a?tag=1'],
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
