<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation {
    function time(): int
    {
        \CookieFpm::mark();

        return 946684800;
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Cookie;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class CookieFpm
    {
        public static array $frames = [];

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }
    class CookieFpmProbe extends Cookie
    {
        public function __construct(...$arguments)
        {
            CookieFpm::mark();
            parent::__construct(...$arguments);
        }

        public function getName(): string
        {
            CookieFpm::mark();

            return parent::getName();
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $response = new Response('cookies', 200, ['Date' => 'Sat, 01 Jan 2000 00:00:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'text/plain']);
    $error = null;
    if ('clear' === $mode) {
        $response->headers->clearCookie('gone', '/', null, true, true, 'none', true);
    } elseif ('invalid' === $mode) {
        try {
            $response->headers->set('Set-Cookie', ['kept=v', '__Host-x=v; path=/other']);
        } catch (InvalidArgumentException $caught) {
            $error = $caught->getMessage();
            CookieFpm::$frames = array_merge(CookieFpm::$frames, array_column($caught->getTrace(), 'function'));
        }
    } else {
        $header = match ($mode) {
            'plain' => 'a+b=space+%FF; SameSite=None; Partitioned',
            'secure' => '__Host-Http-id=0; HttpOnly; SameSite=Lax',
            'expired' => 'x=v; expires=946684900; max-age=0; HttpOnly',
            default => 'x=one; SameSite=Lax',
        };
        $response->headers->setCookie(CookieFpmProbe::fromString($header, true));
        if ('replace' === $mode) {
            $response->headers->setCookie(CookieFpmProbe::fromString('x=two; SameSite=Lax', true));
            $response->headers->setCookie(CookieFpmProbe::fromString('x=other; path=/other; SameSite=None', true));
        }
    }
    $request = Request::create(('secure' === $mode ? 'https' : 'http').'://origin.test/', 'head' === $mode ? 'HEAD' : 'GET');
    $response->prepare($request)->send(false);
    $observed = false;
    foreach (CookieFpm::$frames as $frame) {
        $observed = $observed || str_starts_with($frame, 'symfony_rust_cookie_');
    }
    file_put_contents($_SERVER['SYMFONY_COOKIE_FILE'], json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error], \JSON_THROW_ON_ERROR));
}
