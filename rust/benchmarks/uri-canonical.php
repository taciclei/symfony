<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\UriSigner;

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

if (!str_starts_with((new ReflectionClass(UriSigner::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected signer source.');
}

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromTimestamp(100);
    }
};
$secret = "new\0\xff";
$version = "v\0\x80";
$signer = new UriSigner([$secret, 'old'], 'h', 'e', $clock);
$cases = [];
foreach ([
    'first' => ['/p', ['x' => 'foo'], ''],
    'middle' => ['https://example.test/items', ['z' => '2', 'a' => '1'], '#fragment'],
    'last' => ['//user:pass@host:0/path', ['b' => '1', 'a' => '2'], ''],
    'encoded' => ['/', ['x' => " +\0~/\xff", 'y' => 'a=b&c'], '#0'],
    'many' => ['/path', array_fill_keys(array_map(static fn ($n) => 'q'.$n, range(16, 1)), 'test'), ''],
] as $name => [$path, $params, $fragment]) {
    $target = $signer;
    $key = 'h';
    if ('first' === $name) {
        $key = 'a';
        $target = new UriSigner($secret, $key, 'e', $clock);
    }

    $uri = $path.'?'.http_build_query($params, '', '&').$fragment;
    $params['e'] = '200';
    ksort($params, \SORT_STRING);
    $unsigned = $path.'?'.http_build_query($params, '', '&').$fragment;
    $signature = hash_hmac('sha256', $unsigned."\0".$version, $secret, true);
    $params[$key] = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    ksort($params, \SORT_STRING);
    $signed = $path.'?'.http_build_query($params, '', '&').$fragment;
    $cases['uriSign_'.$name] = [static fn () => $target->sign($uri, 200, $version), $signed];
    $cases['uriCheck_'.$name] = [static fn () => $target->check($signed, $version), true];
}

$legacy = '/?h='.rawurlencode(base64_encode(hash_hmac('sha256', '/', 'old', true)).'==');
$expired = '/?e=100&h='.rawurlencode(base64_encode(hash_hmac('sha256', '/?e=100', $secret, true)));
$invalid = '/?h='.str_repeat('A', 43);
$cases['uriLegacyRotation'] = [static fn () => $signer->check($legacy), true];
$cases['uriExactDeadline'] = [static fn () => $signer->check($expired), false];
$cases['uriInvalidSignature'] = [static fn () => $signer->check($invalid), false];
$cases['uriNewSigner'] = [static fn () => (new UriSigner($secret, 'h', 'e', $clock))->check($expired), false];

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
