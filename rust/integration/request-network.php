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

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$initial = [Request::getTrustedProxies(), Request::getTrustedHeaderSet(), Request::getTrustedHosts()];
$case = (int) $_SERVER['HTTP_X_CASE'];
if (1 === $case || 3 === $case) {
    Request::setTrustedProxies(['REMOTE_ADDR'], Request::HEADER_X_FORWARDED_TRAEFIK | (3 === $case ? Request::HEADER_FORWARDED : 0));
} elseif (2 === $case) {
    Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_FORWARDED);
} elseif (4 === $case) {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER[Request::SUB_REQUEST_TRUSTED_HEADER_SET] = Request::HEADER_X_FORWARDED_TRAEFIK;
} elseif (5 === $case) {
    Request::setTrustedHosts(['^origin\\.test$', '^other[.]test$']);
} elseif (6 === $case) {
    Request::setTrustedHosts(['^allowed\\.test$']);
}
Request::setFactory(static fn (...$arguments) => new class(...$arguments) extends Request {
    public array $frames = [];

    public function isFromTrustedProxy(): bool
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::isFromTrustedProxy();
    }
});
$request = Request::createFromGlobals();
Request::setFactory(null);
$errors = [];
try {
    $ips = $request->getClientIps();
} catch (Throwable $error) {
    $errors[] = $error::class;
    $ips = $request->getClientIps();
}
try {
    $host = $request->getHost();
} catch (Throwable $error) {
    $errors[] = $error::class;
    $host = $request->getHost();
}
$port = $request->getPort();
$secure = $request->isSecure();
$protocol = $request->getProtocolVersion();
$native = [];
foreach (['client_ips', 'host', 'port', 'secure', 'protocol'] as $operation) {
    $native[$operation] = in_array('symfony_rust_request_'.$operation, $request->frames, true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'paths' => $native,
    'authoritative' => $loader->isClassMapAuthoritative(), 'initial' => $initial,
    'ips' => $ips, 'host' => $host, 'port' => $port, 'secure' => $secure, 'protocol' => $protocol, 'errors' => $errors,
], \JSON_THROW_ON_ERROR);
