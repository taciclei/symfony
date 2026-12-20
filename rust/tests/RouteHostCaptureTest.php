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
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteHostCaptureTest extends TestCase
{
    public static function names(): iterable
    {
        yield 'single' => ['{tenant}.example.org', ['tenant' => 'site']];
        yield 'middle' => ['site.{sub}.org', ['sub' => 'example']];
        yield 'multiple' => ['{a}.{b}.org', ['a' => 'site', 'b' => 'example']];
        yield 'reserved' => ['{_route}.example.org', []];
    }

    #[DataProvider('names')]
    public function testNamedCapturesPreserveDefaults(string $host, array $captured)
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/a', ['meta' => ['x']], host: $host));
        $context = new RequestContext('', 'GET', 'SITE.EXAMPLE.ORG');
        $matcher = new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context);
        for ($i = 0; $i < 3; ++$i) {
            $result = $matcher->match('/a');
            self::assertSame(['_route' => 'entry', 'meta' => ['x']] + $captured, $result);
            $result['meta'][] = 'changed';
            unset($result['_route']);
        }
    }

    public function testReservedCaptureAndConditionKeepTheRouteName()
    {
        $seen = [];
        $condition = static function (int $id, RequestContext $context, $request, array $params) use (&$seen): bool {
            $seen[] = $params;

            return false;
        };
        $pattern = '{^(?P<_route>[^.]++)\.(?P<tenant>[^.]++)\.org$}D';
        $rows = [
            [['_route' => 'skip'], 'dev.example.org', null, null, false, false, null],
            [['_route' => 'first'], $pattern, null, null, false, false, -1],
            [['_route' => 'last', 'tenant' => 'initial'], $pattern, null, null, false, false, null],
        ];
        $context = new RequestContext('', 'GET', 'app.site.org');
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], $condition], $context);
        foreach (['site', 'other'] as $tenant) {
            $context->setHost('app.'.$tenant.'.org');
            self::assertSame(['_route' => 'last', 'tenant' => $tenant], $matcher->match('/a'));
        }
        self::assertSame([['_route' => 'first', 'tenant' => 'site'], ['_route' => 'first', 'tenant' => 'other']], $seen);
    }

    public function testRejectedCapturesAreNotReused()
    {
        $seen = [];
        $condition = static function (int $id, RequestContext $context, $request, array $params) use (&$seen): bool {
            $seen[] = $params;

            return false;
        };
        $rows = [
            [['_route' => 'skip', 'a' => 'old'], '{^(?P<a>[^.]++)\.(?P<b>[^.]++)\.org$}D', null, null, false, false, -1],
            [['_route' => 'ok', 'b' => 'kept'], '{^([^.]+)\.(?P<a>[^.]++)\.org$}D', null, null, false, false, null],
        ];
        $context = new RequestContext();
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], $condition], $context);
        foreach (['0', 'two', 'three'] as $label) {
            $context->setHost($label.'.tenant.org');
            self::assertSame(['_route' => 'ok', 'b' => 'kept', 'a' => 'tenant'], $matcher->match('/a'));
            self::assertSame(['_route' => 'skip', 'a' => $label, 'b' => 'tenant'], $seen[array_key_last($seen)]);
        }
        self::assertCount(3, $seen);
    }

    public function testSingleReplacementPreservesAppendPositionAndReferenceWrites()
    {
        $matcher = new class(new RouteCollection(), new RequestContext()) extends UrlMatcher {
            public function capture(array $values, array $defaults): array
            {
                return $this->mergeDefaults($values, $defaults);
            }
        };
        $defaults = ['id' => null, 8 => 'old'];
        unset($defaults[8]);
        $result = $matcher->capture(['id' => 'new'], $defaults);
        $result[] = 'value';
        self::assertSame(['id' => 'new', 9 => 'value'], $result);
        self::assertSame(['id' => null], $defaults);

        $shared = 'source';
        $defaults['id'] = &$shared;
        $result = $matcher->capture(['id' => 'next'], $defaults);
        self::assertSame('next', $shared);
        $result['id'] = false;
        self::assertFalse($shared);
    }

    public function testMergeOverrideReceivesCompletePcreMatches()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/a', ['x' => 'default'], host: '{tenant}.example.org'));
        $context = new RequestContext('', 'GET', 'site.example.org');
        $data = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $base = new CompiledUrlMatcher($data, $context);
        self::assertSame('site', $base->match('/a')['tenant']);
        $matcher = new class($data, $context) extends CompiledUrlMatcher {
            public array $seen = [];

            protected function mergeDefaults(array $params, array $defaults): array
            {
                $this->seen[] = [$params, $defaults];

                return ['virtual' => true] + parent::mergeDefaults($params, $defaults);
            }
        };
        foreach (['one', 'two'] as $tenant) {
            $context->setHost($tenant.'.example.org');
            $result = $matcher->match('/a');
            self::assertTrue($result['virtual']);
            self::assertSame($tenant, $result['tenant']);
            self::assertSame([0 => $tenant.'.example.org', 'tenant' => $tenant, 1 => $tenant, '_route' => 'entry'], $matcher->seen[array_key_last($matcher->seen)][0]);
        }
        self::assertCount(2, $matcher->seen);
    }

    public function testReferenceAndSingleReplacementRemainObservable()
    {
        $tenant = 'old';
        $rows = [
            [['_route' => 'entry', 'tenant' => &$tenant], '{^(?P<tenant>[^.]++)\.org$}D', null, null, false, false, null],
        ];
        $context = new RequestContext('', 'GET', 'one.org');
        $matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], null], $context);
        foreach (['one', 'two'] as $name) {
            $context->setHost($name.'.org');
            $result = $matcher->match('/a');
            self::assertSame($name, $tenant);
            $result['tenant'] = 'updated';
            self::assertSame('updated', $tenant);
        }
    }
}
