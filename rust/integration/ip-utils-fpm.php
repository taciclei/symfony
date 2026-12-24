<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

function filter_var(mixed $value, int $filter = \FILTER_DEFAULT, array|int $options = 0): mixed
{
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_ip_')) {
            $GLOBALS['observed'] = true;
        }
    }

    return ('filter_var')($value, $filter, $options);
}

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$error = null;
$cache = new \ReflectionProperty(IpUtils::class, 'checkedIps');
$initial = \count($cache->getValue());
IpUtils::checkIp4('1.2.3.4', '1.2.3.4');
if ('trusted-mapped' === $mode || 'untrusted-mapped' === $mode) {
    $remote = 'trusted-mapped' === $mode ? '::ffff:10.2.3.4' : '::ffff:8.8.8.8';
    Request::setTrustedProxies(['private_ranges'], Request::HEADER_X_FORWARDED_FOR);
    $request = Request::create('/proxy', 'GET', [], [], [], ['REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => '8.8.8.8']);
    $result = [$request->getClientIp(), IpUtils::checkIp($remote, IpUtils::PRIVATE_RANGES), IpUtils::checkIp($remote, IpUtils::PRIVATE_SUBNETS), IpUtils::isPrivateIp($remote)];
} elseif ('embedded' === $mode) {
    $result = array_map(IpUtils::isPrivateIp(...), ['::ffff:8.8.8.8', '64:ff9b::808:808', '2001:0:4136:e378:8000:63bf:f7f7:f7f7', '2002:a00:1::', '::8.8.8.8', '64:ff9b:1::808:808']);
} elseif ('anonymize' === $mode) {
    $result = [IpUtils::anonymize('[::ffff:1.2.3.4%eth0]'), IpUtils::anonymize('::1', 0, 16), IpUtils::anonymize('255.255.255.255', 3, 16)];
} elseif ('failure' === $mode) {
    try {
        IpUtils::anonymize("::1\0");
    } catch (\ValueError $exception) {
        $error = $exception::class;
    }
    $result = [$error, IpUtils::isPrivateIp('127.0.0.1')];
} elseif ('cache' === $mode) {
    $cache->setValue(null, []);
    $set = new \ReflectionMethod(IpUtils::class, 'setCacheResult');
    for ($i = 0; $i < 1002; ++$i) {
        $set->invoke(null, 'entry'.$i, (bool) ($i % 2));
    }
    $hit = (new \ReflectionMethod(IpUtils::class, 'getCacheResult'))->invoke(null, 'entry500');
    $values = $cache->getValue();
    $result = [\count($values), array_key_first($values), array_key_last($values), $hit, isset($values['entry0'])];
} elseif ('zero-masks' === $mode) {
    $result = [IpUtils::checkIp4('1.2.3.4', '2.3.4.5/0'), IpUtils::checkIp4('1.2.3.4', '2.3.4.5/00'), IpUtils::checkIp6('::1', '::2/0'), IpUtils::checkIp6('::1', '::2/00')];
} else {
    $result = [IpUtils::checkIp6('::1', '::/128'), IpUtils::checkIp4('8.8.8.8', '8.0.0.0/8'), IpUtils::isPrivateIp('8.8.8.8')];
}
$response = new Response(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json']);
$response->send(false);
file_put_contents($_SERVER['SYMFONY_IP_RESULT'], json_encode(['pid' => getmypid(), 'native' => \extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'initial' => $initial, 'error' => $error], \JSON_THROW_ON_ERROR));
