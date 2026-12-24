<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ForwardedFlagTest extends TestCase
{
    public function testValueLessParametersPreserveTheOriginalFilterAndPortRules()
    {
        $trusted = Request::getTrustedProxies();
        $mask = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_FORWARDED);
            foreach (['for, for=203.0.113.7', 'for=203.0.113.7, for', 'for;host, for=203.0.113.7'] as $line) {
                $request = Request::create('/');
                $request->headers->set('Forwarded', $line);
                self::assertSame(['203.0.113.7'], $request->getClientIps());
                self::assertSame(['203.0.113.7'], $request->getClientIps());
                self::assertSame(80, $request->getPort());
            }

            $request = Request::create('/');
            $request->headers->set('Forwarded', 'for');
            self::assertSame(['127.0.0.1'], $request->getClientIps());
        } finally {
            Request::setTrustedProxies($trusted, $mask);
        }
    }

    public function testValueLessProtoCountsAsTheStringOne()
    {
        $trusted = Request::getTrustedProxies();
        $mask = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_FORWARDED);
            foreach (['for=203.0.113.7;proto' => true, 'proto, for=203.0.113.7;proto=http' => true, 'proto=http, for=203.0.113.7;proto' => false] as $line => $secure) {
                $request = Request::create('http://example.com/path');
                $request->headers->set('Forwarded', $line);
                self::assertSame($secure, $request->isSecure(), $line);
                self::assertSame($secure ? 'https' : 'http', $request->getScheme(), $line);
                self::assertSame(($secure ? 'https' : 'http').'://example.com'.'/path', $request->getSchemeAndHttpHost().$request->getPathInfo(), $line);
            }
        } finally {
            Request::setTrustedProxies($trusted, $mask);
        }
    }

    public function testValueLessHostCountsAsTheStringOne()
    {
        $trusted = Request::getTrustedProxies();
        $mask = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_FORWARDED);
            $request = Request::create('http://example.com/path');
            $request->headers->set('Forwarded', 'by=10.0.0.1, host');
            self::assertSame('1', $request->getHost());
            self::assertSame(80, $request->getPort());
            self::assertSame('1', $request->getHttpHost());
            self::assertSame('http://1/path', $request->getUri());
        } finally {
            Request::setTrustedProxies($trusted, $mask);
        }
    }
}
