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
}
