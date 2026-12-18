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

$local = new Request(server: ['REMOTE_ADDR' => '127.0.0.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_PORT' => '80']);
$secure = new Request(server: ['REMOTE_ADDR' => '192.0.2.1', 'SERVER_PROTOCOL' => 'HTTP/2', 'HTTP_HOST' => 'api.example.test', 'HTTPS' => 'on']);
$off = new Request(server: ['HTTP_HOST' => 'example.test:8080', 'HTTPS' => 'Off']);
$ipv6 = new Request(server: ['HTTP_HOST' => '[2001:db8::1]:8443', 'HTTPS' => '1']);
$missing = new Request();
$spoof = new Request(server: ['REMOTE_ADDR' => '192.0.2.2', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'wrong.test', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1', 'HTTP_VIA' => '1.0 proxy.test', 'HTTP_HOST' => 'app.example.test', 'SERVER_PROTOCOL' => 'HTTP/1.1']);
$cases = [
    'networkTrusted' => [static fn () => $secure->isFromTrustedProxy(), false],
    'networkLocal' => [static fn () => $local->isFromTrustedProxy(), false],
    'networkClient' => [static fn () => $secure->getClientIp(), '192.0.2.1'],
    'networkClients' => [static fn () => $local->getClientIps(), ['127.0.0.1']],
    'networkMissingIp' => [static fn () => $missing->getClientIps(), [null]],
    'networkSecure' => [static fn () => $secure->isSecure(), true],
    'networkOff' => [static fn () => $off->isSecure(), false],
    'networkHttp' => [static fn () => $local->getScheme(), 'http'],
    'networkHttps' => [static fn () => $secure->getScheme(), 'https'],
    'networkProtocol' => [static fn () => $secure->getProtocolVersion(), 'HTTP/2'],
    'networkMissingProtocol' => [static fn () => $missing->getProtocolVersion(), null],
    'networkServerPort' => [static fn () => $local->getPort(), '80'],
    'networkMissingPort' => [static fn () => $missing->getPort(), null],
    'networkPort' => [static fn () => $secure->getPort(), 443],
    'networkCustomPort' => [static fn () => $off->getPort(), 8080],
    'networkIpv6' => [static fn () => $ipv6->getPort(), 8443],
    'networkHttpHost' => [static fn () => $secure->getHttpHost(), 'api.example.test'],
    'networkCustomHost' => [static fn () => $off->getHttpHost(), 'example.test:8080'],
    'networkIpv6Host' => [static fn () => $ipv6->getHttpHost(), '[2001:db8::1]:8443'],
    'networkOrigin' => [static fn () => $secure->getSchemeAndHttpHost(), 'https://api.example.test'],
    'networkSpoof' => [static fn () => [$spoof->getScheme(), $spoof->getHttpHost(), $spoof->getProtocolVersion(), $spoof->getClientIps()], ['http', 'app.example.test', 'HTTP/1.1', ['192.0.2.2']]],
];

$proxied = new Request(server: [
    'REMOTE_ADDR' => '192.0.2.15',
    'HTTP_HOST' => 'internal.example.test',
    'HTTP_X_FORWARDED_FOR' => '203.0.113.8',
    'HTTP_X_FORWARDED_HOST' => 'public.example.test',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'HTTP_X_FORWARDED_PORT' => '8443',
]);
$forwarded = new Request(server: [
    'REMOTE_ADDR' => '192.0.2.15',
    'HTTP_FORWARDED' => 'for=203.0.113.8;host="public.example.test:8443";proto=https',
]);
// Clone before the warmup loop fills the two original requests.
$fresh = clone $proxied;
$freshForwarded = clone $forwarded;
$without = new Request(server: ['REMOTE_ADDR' => '192.0.2.2', 'HTTP_HOST' => 'api.example.test', 'HTTPS' => 'on']);
$proxyCases = [
    'proxyTrusted' => [static fn () => $proxied->isFromTrustedProxy(), true],
    'proxyClient' => [static fn () => $proxied->getClientIp(), '203.0.113.8'],
    'proxyClients' => [static fn () => $proxied->getClientIps(), ['203.0.113.8']],
    'proxySecure' => [static fn () => $proxied->isSecure(), true],
    'proxyScheme' => [static fn () => $proxied->getScheme(), 'https'],
    'proxyPort' => [static fn () => $proxied->getPort(), 8443],
    'proxyHost' => [static fn () => $proxied->getHost(), 'public.example.test'],
    'proxyHttpHost' => [static fn () => $proxied->getHttpHost(), 'public.example.test:8443'],
    'proxyOrigin' => [static fn () => $proxied->getSchemeAndHttpHost(), 'https://public.example.test:8443'],
    'proxyForwarded' => [static fn () => $forwarded->getSchemeAndHttpHost(), 'https://public.example.test:8443'],
    'proxyUntrusted' => [static fn () => [$spoof->getScheme(), $spoof->getHttpHost(), $spoof->getClientIps()], ['http', 'app.example.test', ['192.0.2.2']]],
    'newProxyScheme' => [static fn () => (clone $fresh)->getScheme(), 'https'],
    'newProxyClient' => [static fn () => (clone $fresh)->getClientIp(), '203.0.113.8'],
    'newProxyOrigin' => [static fn () => (clone $fresh)->getSchemeAndHttpHost(), 'https://public.example.test:8443'],
    'newForwarded' => [static fn () => (clone $freshForwarded)->getSchemeAndHttpHost(), 'https://public.example.test:8443'],
    'newUntrusted' => [static fn () => (clone $without)->getSchemeAndHttpHost(), 'https://api.example.test'],
    'newScheme' => [static fn () => (new Request(server: ['REMOTE_ADDR' => '192.0.2.15', 'HTTP_X_FORWARDED_PROTO' => 'https']))->getScheme(), 'https'],
    'newProxyHeader' => [static fn () => (new Request(server: ['REMOTE_ADDR' => '192.0.2.15', 'HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'demo.test', 'HTTP_X_FORWARDED_PORT' => '443']))->getSchemeAndHttpHost(), 'https://demo.test'],
];

$measurements = [];
foreach ($cases + $proxyCases as $name => [$operation, $expected]) {
    if ('proxyTrusted' === $name) {
        Request::setTrustedProxies(['192.0.2.15'], Request::HEADER_X_FORWARDED_TRAEFIK | Request::HEADER_FORWARDED);
    }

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

Request::setTrustedProxies([], -1);

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
