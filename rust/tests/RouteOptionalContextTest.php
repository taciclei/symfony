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
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteOptionalContextTest extends TestCase
{
    private static function generators(Route $route, RequestContext $context): iterable
    {
        $routes = new RouteCollection();
        $routes->add('entry', $route);

        yield new UrlGenerator($routes, $context);
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);
    }

    public static function values(): iterable
    {
        yield 'root' => ['/{page}', null, [], [], '/app/'];
        yield 'unrelated' => ['/news/{page}', 1, [], [], '/app/news'];
        yield 'context equal' => ['/news/{page}', 1, ['page' => 1], [], '/app/news'];
        yield 'null overrides' => ['/news/{page}', 1, ['page' => null], [], '/app/news'];
        yield 'changed' => ['/news/{page}', 1, ['page' => 2], [], '/app/news/2'];
        yield 'null explicit' => ['/news/{page}', 1, ['page' => 2], ['page' => null], '/app/news'];
        yield 'explicit wins' => ['/news/{page}', 1, ['page' => 2], ['page' => 3], '/app/news/3'];
        yield 'same cast' => ['/news/{page}', 1, ['page' => 2], ['page' => '1'], '/app/news'];
        yield 'leading zero' => ['/news/{page}', 1, ['page' => '01'], [], '/app/news/01'];
        yield 'signed' => ['/news/{page}', -12, ['page' => '-12'], [], '/app/news'];
        yield 'string default' => ['/news/{page}', '42', ['page' => 42], [], '/app/news'];
        yield 'minimum' => ['/news/{page}', \PHP_INT_MIN, ['page' => (string) \PHP_INT_MIN], [], '/app/news'];
        yield 'literal expression' => ['/news/{page}', \PHP_INT_MIN, ['page' => '-9223372036854775807-1'], [], '/app/news/-9223372036854775807-1'];
        yield 'scientific' => ['/news/{page}', 1, ['page' => '1e0'], [], '/app/news/1e0'];
        yield 'important' => ['/news/{!page}', 1, [], [], '/app/news/1'];
        yield 'important override' => ['/news/{!page}', 1, ['page' => 3], [], '/app/news/3'];
        yield 'static suffix' => ['/news/{page}/show', 1, [], [], '/app/news/1/show'];
        yield 'binary' => ['/news/{page}', "a\0\xff", ['page' => "a\0\xff"], [], '/app/news'];
        yield 'query' => ['/news/{page}', 1, ['page' => 1], ['_query' => ['page' => 'x y']], '/app/news?page=x%20y'];
        yield 'fragment' => ['/news/{page}', 1, ['page' => 1], ['_fragment' => 'top'], '/app/news#top'];
    }

    #[DataProvider('values')]
    public function testPriority(string $pattern, mixed $default, array $values, array $parameters, string $expected)
    {
        $context = new RequestContext('/app');
        $values += ['tenant' => 'shop', 'region' => 'us'];
        $context->setParameters($values);
        $route = new Route($pattern, ['page' => $default]);
        foreach (self::generators($route, $context) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($expected, $generator->generate('entry', $parameters));
                self::assertSame($values, $context->getParameters());
                self::assertSame(['page' => $default], $route->getDefaults());
            }
        }
    }

    public function testOneReadPerCallAndRecovery()
    {
        $context = new class extends RequestContext {
            public int $reads = 0;

            public function getParameters(): array
            {
                return match (++$this->reads % 4) {
                    1 => ['page' => 1],
                    2 => throw new LogicException('Context failed.'),
                    3 => ['page' => 3],
                    0 => ['page' => null],
                };
            }
        };
        foreach (self::generators(new Route('/news/{page}', ['page' => 1]), $context) as $generator) {
            self::assertSame('/news', $generator->generate('entry'));
            try {
                $generator->generate('entry');
                self::fail('A context exception was lost.');
            } catch (LogicException $e) {
                self::assertSame('Context failed.', $e->getMessage());
            }
            self::assertSame('/news/3', $generator->generate('entry'));
            self::assertSame('/news', $generator->generate('entry'));
        }
        self::assertSame(8, $context->reads);
    }

    public function testContextTemporarySurvivesOnlyWhenRetained()
    {
        $context = new class extends RequestContext {
            public bool $shadow = false;
            public ?WeakReference $temporary = null;
            public array $reads = [];

            public function getParameters(): array
            {
                $value = new stdClass();
                $this->temporary = WeakReference::create($value);

                return [($this->shadow ? 'page' : 'tenant') => $value];
            }

            public function getHost(): string
            {
                $this->reads[] = null !== $this->temporary->get();

                return parent::getHost();
            }
        };
        foreach (self::generators(new Route('/news/{page}', ['page' => 1]), $context) as $generator) {
            $context->reads = [];
            $context->shadow = false;
            self::assertSame('/news', $generator->generate('entry'));
            self::assertNull($context->temporary->get());
            self::assertSame('/news/2', $generator->generate('entry', ['page' => 2]));
            self::assertNull($context->temporary->get());
            $context->shadow = true;
            self::assertSame('/news', $generator->generate('entry', ['page' => 1]));
            self::assertNull($context->temporary->get());
            self::assertSame([true, true, false], $context->reads);
        }
    }

    public function testReferencesAndStringsStayObservable()
    {
        $context = new RequestContext();
        foreach (self::generators(new Route('/news/{page}', ['page' => 1]), $context) as $generator) {
            $page = 1;
            $context->setParameters(['page' => &$page]);
            self::assertSame('/news', $generator->generate('entry'));
            $page = 2;
            self::assertSame('/news/2', $generator->generate('entry'));
            $page = new class implements Stringable {
                public int $calls = 0;

                public function __toString(): string
                {
                    ++$this->calls;

                    return '1';
                }
            };
            self::assertSame('/news', $generator->generate('entry'));
            self::assertSame(1, $page->calls);
        }
    }

    public function testMissingVariableAndHostStayVisible()
    {
        $context = new RequestContext();
        $context->setParameters(['tenant' => 'shop']);
        foreach (self::generators(new Route('/news/{page}', ['other' => 1]), $context) as $generator) {
            try {
                $generator->generate('entry');
                self::fail('A required variable was skipped.');
            } catch (MissingMandatoryParametersException $e) {
                self::assertSame(['page'], $e->getMissingParameters());
            }
        }
        foreach (self::generators(new Route('/news/{page}', ['page' => 1], host: '{tenant}.example.test'), $context) as $generator) {
            self::assertSame('//shop.example.test/news', $generator->generate('entry'));
            self::assertSame('//shop.example.test/news/2', $generator->generate('entry', ['page' => 2]));
        }
    }
}
