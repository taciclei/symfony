<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session {
    function headers_list()
    {
        cookie_fpm_record('list');

        return ('headers_list')();
    }
    function header_remove($name)
    {
        cookie_fpm_record('remove');
        ('header_remove')($name);
    }
    function header($value, $replace)
    {
        cookie_fpm_record('header');
        ('header')($value, $replace);
    }
    if ('prefix-hook' === $_SERVER['HTTP_X_CASE']) {
        function stripos($a, $b)
        {
            return '0';
        }
    }
    if ('position-hook' === $_SERVER['HTTP_X_CASE']) {
        function strpos($a, $b, $offset)
        {
            return '11';
        }
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\SessionUtils;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

    function cookie_fpm_record(string $name): void
    {
        $GLOBALS['calls'][] = $name;
        foreach (debug_backtrace() as $frame) {
            if ('symfony_rust_session_cookie' === $frame['function']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['masked'] = $frame['args'][0] instanceof SensitiveParameterValue;
            }
        }
    }

    $mode = $_SERVER['HTTP_X_CASE'];
    $calls = [];
    $observed = $masked = false;
    $cookies = match ($mode) {
        'exact' => ['SID=token; Path=/', 'Other=x; HttpOnly', 'SID=token; Path=/two'],
        'old-last' => ['SID=token; Path=/', 'Other=x;', 'SID=old; Path=/old'],
        'no-match' => ['sid=token; Path=/', 'Other=x;'],
        'encoded' => ['my+name=a%2Bb%00; Path=/', 'Other=x;'],
        default => ['SID=token; Path=/', 'Other=x;'],
    };
    header('X-Unrelated: kept');
    foreach ($cookies as $cookie) {
        header('Set-Cookie: '.$cookie, false);
    }
    $selected = SessionUtils::popSessionCookie('encoded' === $mode ? 'my name' : 'SID', 'encoded' === $mode ? "a+b\0" : 'token');
    $second = null;
    if ('twice' === $mode) {
        header('Set-Cookie: SID=next; Path=/', false);
        $second = SessionUtils::popSessionCookie('SID', 'next');
    }
    header('Content-Type: application/json');
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'masked' => $masked, 'selected' => $selected, 'second' => $second, 'calls' => $calls], \JSON_THROW_ON_ERROR);
}
