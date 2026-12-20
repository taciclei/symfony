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

final class RouteGenerationParametersTest extends TestCase
{
    private static function generators(RouteCollection $routes, ?RequestContext $context = null): iterable
    {
        yield new UrlGenerator($routes, $context ?? new RequestContext());
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context ?? new RequestContext());
    }

    public static function parameterSets(): iterable
    {
        yield 'one' => ['/{a}', ['a' => 42], '/42'];
        yield 'zero' => ['/{a}', ['a' => 0], '/0'];
        yield 'encoded' => ['/{a}', ['a' => "a b\0\xff"], '/a%20b%00%FF'];
        yield 'reverse' => ['/{a}/{b}', ['b' => 2, 'a' => 1], '/1/2'];
        yield 'same values' => ['/{a}/{b}', ['a' => 'same', 'b' => 'same'], '/same/same'];
        yield 'extra' => ['/{a}', ['a' => 42, 'b' => 'a b'], '/42?b=a%20b'];
        yield 'query' => ['/{a}', ['_query' => ['q' => 'a b'], 'a' => 10], '/10?q=a%20b'];
        yield 'fragment' => ['/{a}', ['a' => 10, '_fragment' => 'a b'], '/10#a%20b'];
        yield 'eight' => ['/{a}/{b}/{c}/{d}/{e}/{f}/{g}/{h}', array_combine(range('h', 'a'), range(8, 1)), '/1/2/3/4/5/6/7/8'];
        yield 'nine' => ['/{a}/{b}/{c}/{d}/{e}/{f}/{g}/{h}/{i}', array_combine(range('a', 'i'), range(1, 9)), '/1/2/3/4/5/6/7/8/9'];
    }

    #[DataProvider('parameterSets')]
    public function testSuppliedKeysAndOrder(string $path, array $parameters, string $url)
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route($path));
        $original = $parameters;
        foreach (self::generators($routes) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($url, $generator->generate('entry', $parameters));
                self::assertSame($original, $parameters);
            }
        }
    }

    public function testMergeOrderAndOmittedDefaults()
    {
        $routes = new RouteCollection();
        $routes->add('archive', new Route('/news/{year}/{month}', ['month' => 1, '_query' => ['mode' => 'grid']]));
        foreach (self::generators($routes) as $generator) {
            $context = $generator->getContext();
            $context->setParameters(['year' => 2025, 'month' => 2]);
            self::assertSame('/news/2025/2?mode=grid', $generator->generate('archive'));
            self::assertSame('/news/2026?mode=grid', $generator->generate('archive', ['month' => 1, 'year' => 2026]));
            self::assertSame('/news/2026/3?mode=list', $generator->generate('archive', ['year' => 2026, 'month' => 3, '_query' => ['mode' => 'list']]));
            $context->setParameters([]);
            self::assertSame('/news/2027?mode=grid', $generator->generate('archive', ['year' => 2027]));
        }
    }

    public function testHostAndPathVariables()
    {
        $routes = new RouteCollection();
        $routes->add('post', new Route('/{id}', host: '{tenant}.example.test'));
        foreach (self::generators($routes) as $generator) {
            self::assertSame('//shop.example.test/1', $generator->generate('post', ['id' => 1, 'tenant' => 'shop']));
            $generator->getContext()->setHost('shop.example.test')->setParameter('tenant', 'other');
            self::assertSame('/2', $generator->generate('post', ['tenant' => 'shop', 'id' => 2]));
            self::assertSame('//other.example.test/3', $generator->generate('post', ['id' => 3]));
        }
    }

    public function testMissingKeysAndRecoveryAfterFailure()
    {
        $routes = new RouteCollection();
        $routes->add('item', new Route('/{a}/{b}/{c}', requirements: ['a' => '\d+']));
        foreach (self::generators($routes) as $generator) {
            self::assertSame('/1/2/3', $generator->generate('item', ['a' => 1, 'b' => 2, 'c' => 3]));
            try {
                $generator->generate('item', ['b' => 2, 'x' => 1, 'y' => 3]);
                self::fail('Expected missing parameters.');
            } catch (MissingMandatoryParametersException $e) {
                self::assertSame('item', $e->getRouteName());
                self::assertSame(['a', 'c'], $e->getMissingParameters());
            }
            try {
                $generator->generate('item', ['a' => 'oops', 'b' => 2, 'c' => 3]);
                self::fail('Expected a failed requirement.');
            } catch (InvalidParameterException $e) {
                self::assertStringContainsString('oops', $e->getMessage());
            }
            self::assertSame('/3/2/1', $generator->generate('item', ['c' => 1, 'b' => 2, 'a' => 3]));
        }
    }

    public function testContextCanReplaceAReferencedParameter()
    {
        $context = new class extends RequestContext {
            public int $calls = 0;
            public string $value = 'start';

            public function getParameters(): array
            {
                $this->value = 'item'.++$this->calls;

                return ['id' => 'other'];
            }
        };
        $parameters = ['id' => &$context->value];
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/{id}'));
        foreach (self::generators($routes, $context) as $generator) {
            $context->calls = 0;
            for ($i = 1; $i <= 3; ++$i) {
                self::assertSame('/item'.$i, $generator->generate('entry', $parameters));
                self::assertSame('item'.$i, $parameters['id']);
                self::assertSame($i, $context->calls);
            }
        }
    }

    public function testTemporaryContextValuesLiveUntilGenerationReturns()
    {
        $context = new class extends RequestContext {
            public ?WeakReference $owner = null;
            public bool $alive = false;

            public function getParameters(): array
            {
                $object = new stdClass();
                $this->owner = WeakReference::create($object);

                return ['owner' => $object];
            }

            public function getHost(): string
            {
                $this->alive = null !== $this->owner?->get();

                return parent::getHost();
            }
        };
        $routes = new RouteCollection();
        $routes->add('fixed', new Route('/news'));
        $routes->add('item', new Route('/news/{id}'));
        foreach (self::generators($routes, $context) as $generator) {
            foreach (['fixed', 'item', 'fixed'] as $name) {
                $context->alive = false;
                $generator->generate($name, 'fixed' === $name ? [] : ['id' => 5]);
                self::assertTrue($context->alive);
                self::assertNull($context->owner->get());
            }
        }
    }

    public function testCompiledTokenReferencesAreReadAfterTheContext()
    {
        $context = new class extends RequestContext {
            public string $path = '/original';
            public int $calls = 0;

            public function getParameters(): array
            {
                $this->path = '/item'.++$this->calls;

                return [];
            }
        };
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/original'));
        $rows = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        $rows['entry'][3][0][1] = &$context->path;
        $generator = new CompiledUrlGenerator($rows, $context);
        self::assertSame('/item1', $generator->generate('entry'));
        self::assertSame('/item2', $generator->generate('entry'));
        self::assertSame('/item3', $generator->generate('entry'));
    }

    public function testDuplicateVariablesCannotConsumeExtraKeys()
    {
        $routes = new RouteCollection();
        $routes->add('entry', new Route('/{id}'));
        $rows = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        $rows['entry'][0] = ['id', 'id'];
        $generator = new CompiledUrlGenerator($rows, new RequestContext());
        for ($i = 1; $i <= 3; ++$i) {
            self::assertSame('/'.$i.'?q=yes', $generator->generate('entry', ['id' => $i, 'q' => 'yes']));
        }
    }
}
