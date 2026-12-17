<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session;

/**
 * Session utility functions.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 * @author Rémon van de Kamp <rpkamp@gmail.com>
 *
 * @internal
 */
final class SessionUtils
{
    /**
     * Finds the session header amongst the headers that are to be sent, removes it, and returns
     * it so the caller can process it further.
     */
    public static function popSessionCookie(string $sessionName, #[\SensitiveParameter] string $sessionId): ?string
    {
        if (\extension_loaded('symfony_rust')) {
            // Mirror the three independent PHP function call caches within this request.
            static $prefixNative, $nameNative, $idNative;
            $sessionCookie = null;
            /** @var string|null $sessionCookiePrefix */
            $sessionCookiePrefix = null;
            /** @var string|null $sessionCookieWithId */
            $sessionCookieWithId = null;
            /** @var string[]|null $headers */
            $headers = null;
            /** @var string|null $h */
            $h = null;
            $otherCookies = [];
            $calls = [
                'prefixes' => static function () use ($sessionName, $sessionId, &$sessionCookiePrefix, &$sessionCookieWithId) {
                    $sessionCookiePrefix = \sprintf(' %s=', urlencode($sessionName));
                    $sessionCookieWithId = \sprintf('%s%s;', $sessionCookiePrefix, urlencode($sessionId));
                },
                'headers' => static fn () => headers_list(),
                'iterate' => static function () use (&$headers) { foreach ($headers as $value) { yield $value; } },
                'prefix' => static function () use (&$h) { return stripos($h, 'Set-Cookie:'); },
                'prefix_global' => static function () use (&$h) { return ('stripos')($h, 'Set-Cookie:'); },
                'name' => static function () use (&$h, &$sessionCookiePrefix) { return strpos($h, $sessionCookiePrefix, 11); },
                'name_global' => static function () use (&$h, &$sessionCookiePrefix) { return ('strpos')($h, $sessionCookiePrefix, 11); },
                'id' => static function () use (&$h, &$sessionCookieWithId) { return strpos($h, $sessionCookieWithId, 11); },
                'id_global' => static function () use (&$h, &$sessionCookieWithId) { return ('strpos')($h, $sessionCookieWithId, 11); },
                'remove' => static function () { header_remove('Set-Cookie'); },
                'header' => static function () use (&$h) { header($h, false); },
            ];
            try {
                return symfony_rust_session_cookie([&$sessionCookie, &$sessionCookiePrefix, &$sessionCookieWithId, &$otherCookies, &$headers, &$h, &$calls, &$prefixNative, &$nameNative, &$idNative]);
            } finally {
                $calls = [];
                try {
                    $headers = null;
                } finally {
                    try {
                        $sessionCookie = null;
                    } finally {
                        $sessionCookiePrefix = $sessionCookieWithId = null;
                        try {
                            $otherCookies = [];
                        } finally {
                            $h = null;
                        }
                    }
                }
            }
        }

        $sessionCookie = null;
        $sessionCookiePrefix = \sprintf(' %s=', urlencode($sessionName));
        $sessionCookieWithId = \sprintf('%s%s;', $sessionCookiePrefix, urlencode($sessionId));
        $otherCookies = [];
        foreach (headers_list() as $h) {
            if (0 !== stripos($h, 'Set-Cookie:')) {
                continue;
            }
            if (11 === strpos($h, $sessionCookiePrefix, 11)) {
                $sessionCookie = $h;

                if (11 !== strpos($h, $sessionCookieWithId, 11)) {
                    $otherCookies[] = $h;
                }
            } else {
                $otherCookies[] = $h;
            }
        }
        if (null === $sessionCookie) {
            return null;
        }

        header_remove('Set-Cookie');
        foreach ($otherCookies as $h) {
            header($h, false);
        }

        return $sessionCookie;
    }
}
