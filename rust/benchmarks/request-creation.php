<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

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

foreach ([Request::class, ServerBag::class, HeaderBag::class, FileBag::class, ParameterBag::class, InputBag::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$uri = 'https://example.test/dir/page?a=1';
$request = Request::create($uri);
$server = $request->server;
$params = $server->all();
$headers = $server->getHeaders();
$many = $params;
for ($i = 0; $i < 32; ++$i) {
    $many['HTTP_X_CUSTOM_'.$i] = 'value'.$i;
}
$large = new ServerBag($many);
$extra = $large->getHeaders();
$empty = new ServerBag();
$one = new ServerBag(['HTTP_FOO_BAR' => 'ok']);
$auth = new ServerBag($params + ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('user:password')]);
if (5 !== count($headers) || 37 !== count($extra) || '1' !== $request->query->get('a') || 'example.test' !== $request->getHost()) {
    throw new LogicException('Unexpected request fixture.');
}

$cases = [
    'serverEmpty' => static fn () => $empty->getHeaders(),
    'serverOne' => static fn () => $one->getHeaders(),
    'serverHeaders' => static fn () => $server->getHeaders(),
    'serverMany' => static fn () => $large->getHeaders(),
    'serverBasic' => static fn () => $auth->getHeaders(),
    'headerEmpty' => static fn () => new HeaderBag(),
    'headerOne' => static fn () => new HeaderBag(['Foo_Bar' => 'ok']),
    'headerInitial' => static fn () => new HeaderBag($headers),
    'headerMany' => static fn () => new HeaderBag($extra),
    'fileEmpty' => static fn () => new FileBag(),
    'inputInitial' => static fn () => new InputBag(['q' => 'hello']),
    'requestEmpty' => static fn () => new Request(),
    'requestServer' => static fn () => new Request(server: $params),
    'createRoot' => static fn () => Request::create('/'),
    'createAbsolute' => static fn () => Request::create($uri),
    'createPost' => static fn () => Request::create('/p?a=1', 'POST', ['name' => 'test']),
    'createMany' => static fn () => Request::create('/', 'GET', [], [], [], $many),
    'createAuth' => static fn () => Request::create('https://user:pass@example.test/page'),
    'createGetParams' => static fn () => Request::create('/search', 'GET', ['term' => 'hello world', 'page' => 3]),
    'createGetMerge' => static fn () => Request::create('/search?q=a&name=b', 'GET', ['page' => 2]),
    'createPort' => static fn () => Request::create('https://foo.test:8080/a?a=1'),
    'createFragment' => static fn () => Request::create('https://example.test/a?b=1#c'),
    'createIpv6' => static fn () => Request::create('https://[::1]/a'),
    'createNetwork' => static fn () => Request::create('//example.test/path'),
    'createPatch' => static fn () => Request::create('/resource', 'PATCH', ['n' => 7]),
    'createQuery' => static fn () => Request::create('https://example.org?q=abc'),
    'createPortRoot' => static fn () => Request::create('https://test:443'),
    'createEncoded' => static fn () => Request::create('/a%20b?q=%0A&v=1'),
];

// Compare the observable bags and key order across processes outside the
// timed loop. The two clocks vary even between consecutive factory calls.
$snapshot = static function (array|Request|ParameterBag|HeaderBag $result): array {
    if (!$result instanceof Request) {
        return is_array($result) ? $result : $result->all();
    }

    $server = $result->server->all();
    foreach (['REQUEST_TIME', 'REQUEST_TIME_FLOAT'] as $clock) {
        if (array_key_exists($clock, $server)) {
            $server[$clock] = get_debug_type($server[$clock]);
        }
    }

    return [$result->query->all(), $result->request->all(), $result->attributes->all(), $result->cookies->all(), $result->files->all(), $server, $result->headers->all()];
};

$measurements = $values = [];
foreach ($cases as $name => $operation) {
    $expected = $snapshot($operation());
    for ($i = 0; $i < 100; ++$i) {
        if ($snapshot($operation()) !== $expected) {
            throw new LogicException('Inconsistent warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $result = $operation();
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
    if ($snapshot($result) !== $expected) {
        throw new LogicException('Inconsistent result for '.$name);
    }
    $values[$name] = hash('sha256', serialize($expected));
    unset($result);
}

echo json_encode([$measurements, $values], \JSON_THROW_ON_ERROR);
