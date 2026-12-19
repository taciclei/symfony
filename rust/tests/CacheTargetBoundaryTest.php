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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\TargetedCacheControl;

final class CacheTargetBoundaryTest extends TestCase
{
    public function testEveryByteOfTheTarget()
    {
        $response = new Response();
        $header = new ReflectionProperty(TargetedCacheControl::class, 'header');
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz!#$%&\'*+-.^_`|~';
        for ($byte = 0; $byte <= 255; ++$byte) {
            $target = 'Edge'.chr($byte).'0';
            if (str_contains($alphabet, chr($byte))) {
                self::assertSame($target.'-Cache-Control', $header->getValue($response->cacheControl($target)));
                continue;
            }

            try {
                $response->cacheControl($target);
                self::fail('Unexpected target byte '.$byte);
            } catch (InvalidArgumentException $e) {
                self::assertSame('The cache-control target "'.$target.'" is not a valid token.', $e->getMessage());
            }
        }
    }

    public function testLengthBoundAndCasePreserveTheExactFieldName()
    {
        $response = new Response();
        $header = new ReflectionProperty(TargetedCacheControl::class, 'header');
        foreach (['0', 'a+Z', 'CDN', 'cDn', str_repeat('A', 8192), str_repeat('Z', 8193)] as $target) {
            self::assertSame($target.'-Cache-Control', $header->getValue($response->cacheControl($target)));
        }
        foreach (['', "CDN\n", str_repeat('A', 8192).':'] as $target) {
            try {
                new TargetedCacheControl($response->headers, $target);
                self::fail('An invalid cache target was accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('The cache-control target "'.$target.'" is not a valid token.', $e->getMessage());
            }
        }
    }

    public function testPreviousPcreErrorAndConfiguredMatchLimitRemainObservable()
    {
        $response = new Response();
        $response->cacheControl('CDN');
        preg_match('//u', "\xff");
        $before = preg_last_error();
        $response->cacheControl('CDN');
        $after = preg_last_error();
        self::assertSame(\PREG_BAD_UTF8_ERROR, $before);
        self::assertSame(\PREG_NO_ERROR, $after);

        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            $response->cacheControl('CDN');
            self::fail('The match limit was ignored.');
        } catch (InvalidArgumentException $e) {
            $error = preg_last_error();
            self::assertSame('The cache-control target "CDN" is not a valid token.', $e->getMessage());
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
        $response->cacheControl('CDN');
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }
}
