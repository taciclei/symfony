<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteCachedHostTest extends TestCase
{
    public static function patterns(): iterable
    {
        yield 'named' => ['{^(?P<tenant>[^.]++)\.example\.org$}D', ['tenant' => 'shop']];
        yield 'numbered only' => ['{^(shop)\.example\.org$}D', []];
        yield 'multiple' => ['{^(?P<tenant>[^.]++)\.(?P<zone>[^.]++)\.org$}D', ['tenant' => 'shop', 'zone' => 'example']];
        yield 'reserved' => ['{^(?P<_route>[^.]++)\.(?P<site>[^.]++)\.org$}D', ['site' => 'example']];
        yield 'optional' => ['{^(?P<missing>www\.)?(?P<tenant>[^.]++)\.example\.org$}D', ['missing' => '', 'tenant' => 'shop']];
        yield 'mark' => ['{^(?P<tenant>[^.]++)\.example\.org(*MARK:label)$}D', ['tenant' => 'shop', 'MARK' => 'label']];
        yield 'no match' => ['{^(?P<tenant>[^.]++)\.other\.org$}D', null];
    }

    #[DataProvider('patterns')]
    public function testRepeatedHostsKeepCaptureOrderAndPcreState(string $pattern, ?array $expected)
    {
        $context = new RequestContext('', 'GET', 'shop.example.org');
        $rows = [
            [['_route' => 'first', 'meta' => ['a']], $pattern, null, null, false, false, null],
            [['_route' => 'next'], null, null, null, false, false, null],
        ];
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], null], $context);
        for ($i = 0; $i < 4; ++$i) {
            preg_match('//u', "\xff");
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            $match = $matcher->match('/a');
            self::assertSame(null === $expected ? ['_route' => 'next'] : ['_route' => 'first', 'meta' => ['a']] + $expected, $match);
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
            $match['meta'][] = $i;
        }
    }

    public function testSwitchHostsAfterAnEarlierSchemeAndMethodMiss()
    {
        $context = new RequestContext('', 'GET', 'shop.org', 'https');
        $pattern = '{^(?P<tenant>[^.]++)\.org$}D';
        $rows = [
            [['_route' => 'other'], 'other.org', null, null, false, false, null],
            [['_route' => 'restricted'], $pattern, ['PUT' => true], ['http' => true], false, false, null],
            [['_route' => 'get'], $pattern, ['GET' => true], null, false, false, null],
            [['_route' => 'fallback'], null, null, null, false, false, null],
        ];
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], null], $context);
        foreach (['shop.org', 'api.org', 'other.org', 'shop.test', 'api.org'] as $name) {
            $context->setHost($name);
            self::assertSame(match ($name) {
                'other.org' => ['_route' => 'other'],
                'shop.test' => ['_route' => 'fallback'],
                default => ['_route' => 'get', 'tenant' => explode('.', $name)[0]],
            }, $matcher->match('/a'));
        }

        $context->setScheme('http');
        $context->setMethod('PUT');
        self::assertSame(['_route' => 'restricted', 'tenant' => 'api'], $matcher->match('/a'));
    }

    public function testHostMismatchContinuesWithDynamicRoutes()
    {
        $routes = new RouteCollection();
        $routes->add('static', new Route('/a', host: '{tenant}.org'));
        $routes->add('dynamic', new Route('/{page}', host: '{tenant}.net'));
        $context = new RequestContext('', 'GET', 'one.org');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        foreach (['one', 'two', 'three'] as $tenant) {
            $context->setHost($tenant.'.org');
            self::assertSame(['_route' => 'static', 'tenant' => $tenant], $matcher->match('/a'));
            $context->setHost($tenant.'.net');
            self::assertSame(['_route' => 'dynamic', 'tenant' => $tenant, 'page' => 'a'], $matcher->match('/a'));
        }
    }

    public function testInvalidUtf8OnACachedHostIsReported()
    {
        $context = new RequestContext('', 'GET', 'valid.org');
        $pattern = '{^(?P<tenant>[^.]++)\.org$}uD';
        $rows = [
            [['_route' => 'utf8'], $pattern, null, null, false, false, null],
            [['_route' => 'next'], null, null, null, false, false, null],
        ];
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], null], $context);
        for ($i = 0; $i < 3; ++$i) {
            $context->setHost('valid.org');
            self::assertSame(['_route' => 'utf8', 'tenant' => 'valid'], $matcher->match('/a'));
            $context->setHost("\xff.org");
            self::assertSame(['_route' => 'next'], $matcher->match('/a'));
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        }
    }
}
