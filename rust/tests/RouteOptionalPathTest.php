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
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteOptionalPathTest extends TestCase
{
    private static function generators(RouteCollection $routes): iterable
    {
        yield new UrlGenerator($routes, new RequestContext());
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext());
    }

    public static function paths(): iterable
    {
        yield 'only variables' => ['/{a}/{b}', ['a' => null, 'b' => null], [], [], '/'];
        yield 'defaults' => ['/archive/{a}/{b}', ['a' => 2026, 'b' => 1], [], [], '/archive'];
        yield 'empty values' => ['/news/{a}/{b}', ['a' => '', 'b' => false], [], [], '/news'];
        yield 'empty context overrides' => ['/news/{a}/{b}', ['a' => 1, 'b' => 2], ['a' => null, 'b' => null], [], '/news'];
        yield 'cast' => ['/news/{a}/{b}', ['a' => 1, 'b' => '02'], ['a' => '1'], [], '/news'];
        yield 'different representation' => ['/news/{a}/{b}', ['a' => 1, 'b' => '02'], ['a' => '01'], [], '/news/01'];
        yield 'float' => ['/news/{a}/{b}', ['a' => 1.25, 'b' => 2], [], [], '/news'];
        yield 'binary' => ['/news/{a}/{b}', ['a' => "a\0\xff", 'b' => 'x'], [], [], '/news'];
        yield 'context with suffix' => ['/news/{a}/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3], ['a' => 9], [], '/news/9'];
        yield 'non default last value' => ['/news/{a}/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3], ['c' => 9], [], '/news/1/2/9'];
        yield 'required prefix' => ['/news/{!a}/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3], [], [], '/news/1'];
        yield 'required suffix' => ['/news/{a}/{b}/{!c}', ['a' => 1, 'b' => 2, 'c' => 3], [], [], '/news/1/2/3'];
        yield 'static separator' => ['/news/{a}/page/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3], [], [], '/news/1/page'];
        yield 'multiple static separators' => ['/news/{a}/page/{b}/id/{c}/{d}', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4], [], [], '/news/1/page/2/id'];
        yield 'escaped prefix' => ['/café/{a}/{b}', ['a' => 0, 'b' => 1], [], [], '/caf%C3%A9'];
        yield 'query and fragment' => ['/news/{a}/{b}', ['a' => 1, 'b' => 2, '_query' => ['x' => 1]], [], ['q' => 'a b', '_fragment' => 'news'], '/news?x=1&q=a%20b#news'];
        yield 'explicit prefix' => ['/news/{a}/{b}/{c}', ['b' => 2, 'c' => 3], [], ['a' => 'café'], '/news/caf%C3%A9'];
        yield 'changed first' => ['/news/{a}/{b}/{c}/{d}', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4], ['a' => 3], ['a' => 8, 'b' => 9], '/news/8/9'];
        yield 'dates' => ['/archive/{year}-{month}-{day}', ['year' => '2025', 'month' => 1, 'day' => 1], [], [], '/archive'];
    }

    #[DataProvider('paths')]
    public function testPath(string $pattern, array $defaults, array $values, array $parameters, string $expected)
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route($pattern, $defaults, options: ['utf8' => str_contains($pattern, 'é')]));
        foreach (self::generators($routes) as $generator) {
            $generator->getContext()->setParameters($values);
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($expected, $generator->generate('entry', $parameters));
                self::assertSame($values, $generator->getContext()->getParameters());
                self::assertSame($defaults, $routes->get('entry')->getDefaults());
            }
        }
    }

    public function testMandatoryPrefixAndRecovery()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news/{id}/{a}/{b}', ['a' => 1, 'b' => 2], ['id' => '\d+']));
        foreach (self::generators($routes) as $generator) {
            self::assertSame('/news/42', $generator->generate('entry', ['id' => 42]));
            try {
                $generator->generate('entry');
                self::fail('A required prefix was lost.');
            } catch (MissingMandatoryParametersException $e) {
                self::assertSame(['id'], $e->getMissingParameters());
            }
            try {
                $generator->generate('entry', ['id' => 'invalid']);
                self::fail('A prefix requirement was lost.');
            } catch (InvalidParameterException $e) {
                self::assertSame('Parameter "id" for route "entry" must match "\d+" ("invalid" given) to generate a corresponding URL.', $e->getMessage());
            }
            $generator->setStrictRequirements(false);
            self::assertSame('', $generator->generate('entry', ['id' => 'invalid']));
            $generator->setStrictRequirements(null);
            self::assertSame('/news/invalid', $generator->generate('entry', ['id' => 'invalid']));
        }
    }

    public function testHostUsesTheSameParameters()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/news/{a}/{b}', ['a' => 1, 'b' => 2], host: '{tenant}.example.test'));
        foreach (self::generators($routes) as $generator) {
            $generator->getContext()->setParameter('tenant', 'shop');
            self::assertSame('//shop.example.test/news', $generator->generate('entry'));
            self::assertSame('//other.example.test/news', $generator->generate('entry', ['tenant' => 'other']));
        }
    }

    public function testReferencesAndCastsRemainObservable()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/{a}/{b}/{c}', ['a' => 1, 'b' => 2, 'c' => 3]));
        foreach (self::generators($routes) as $generator) {
            $value = 1;
            $generator->getContext()->setParameters(['a' => &$value]);
            self::assertSame('/', $generator->generate('entry'));
            $value = 9;
            self::assertSame('/9', $generator->generate('entry'));
            $value = new class implements Stringable {
                public int $calls = 0;

                public function __toString(): string
                {
                    ++$this->calls;

                    return '1';
                }
            };
            self::assertSame('/', $generator->generate('entry'));
            self::assertSame(1, $value->calls);
        }
    }

    public function testUnusedCustomTokenLivesThroughTheContextRead()
    {
        $events = new ArrayObject();
        $context = new class($events) extends RequestContext {
            public function __construct(private ArrayObject $events)
            {
                parent::__construct();
            }

            public function getHost(): string
            {
                $this->events[] = 'host';

                return parent::getHost();
            }
        };
        $generator = new class(new RouteCollection(), $context) extends UrlGenerator {
            public function custom(ArrayObject $events): string
            {
                return $this->doGenerate(['a', 'b'], ['a' => 1, 'b' => 2], [], [
                    ['variable', '/', new class($events) {
                        public function __construct(private ArrayObject $events)
                        {
                        }

                        public function __destruct()
                        {
                            $this->events[] = 'release';
                        }
                    }, 'b'],
                    ['variable', '/', '\d+', 'a'],
                    ['text', '/news'],
                ], [], 'entry', self::ABSOLUTE_PATH, []);
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            $events->exchangeArray([]);
            self::assertSame('/news', $generator->custom($events));
            self::assertSame(['host', 'release'], $events->getArrayCopy());
        }
    }
}
