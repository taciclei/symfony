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
use Symfony\Component\Routing\Alias;
use Symfony\Component\Routing\Exception\RouteCircularReferenceException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteLocalizedGenerationTest extends TestCase
{
    private static function generators(RouteCollection $routes, ?string $default = null): iterable
    {
        yield new UrlGenerator($routes, new RequestContext(), null, $default);
        $dumper = new CompiledUrlGeneratorDumper($routes);
        yield new CompiledUrlGenerator($dumper->getCompiledRoutes() + $dumper->getCompiledAliases(), new RequestContext(), null, $default);
    }

    private static function variant(string $path, string $name, string $locale): Route
    {
        return new Route($path, ['_canonical_route' => $name, '_locale' => $locale]);
    }

    public static function names(): iterable
    {
        yield 'ordinary' => ['news', 'fr'];
        yield 'numeric name' => ['0', 'fr'];
        yield 'non-ASCII' => ['actualité', 'fr'];
        yield 'binary' => ["a\0\xff", "b\0\xc0"];
        yield 'exact fit' => [str_repeat('x', 125), 'fr'];
        yield 'one byte over' => [str_repeat('x', 126), 'fr'];
        yield 'large' => [str_repeat('x', 4096), str_repeat('y', 4096)];
    }

    #[DataProvider('names')]
    public function testLanguagePrecedenceAndFallback(string $name, string $locale)
    {
        $routes = new RouteCollection();
        $routes->add($name, new Route('/base'));
        $routes->add($name.'.'.$locale, self::variant('/language', $name, $locale));
        $routes->add($name.'.'.$locale.'_CA', self::variant('/regional', $name, $locale.'_CA'));
        $routes->add($name.'.en', new Route('/unrelated', ['_locale' => 'en']));
        foreach (self::generators($routes, $locale) as $generator) {
            self::assertSame('/language', $generator->generate($name));
            $generator->getContext()->setParameter('_locale', $locale.'_CA');
            self::assertSame('/regional', $generator->generate($name));
            self::assertSame('/language', $generator->generate($name, ['_locale' => $locale]));
            self::assertSame('/language', $generator->generate($name, ['_locale' => $locale.'_CA_extra']));
            self::assertSame('/language', $generator->generate($name, ['_locale' => $locale.'_CH']));
            $generator->getContext()->setParameter('_locale', 'en');
            self::assertSame('/base', $generator->generate($name));
            $generator->getContext()->setParameter('_locale', 'unknown');
            self::assertSame('/base', $generator->generate($name));
            self::assertSame('/regional', $generator->generate($name, ['_locale' => $locale.'_CA']));
        }
    }

    public function testAliasWithMatchingAndUnrelatedSuffixes()
    {
        $routes = new RouteCollection();
        $routes->add('news', new Route('/base'));
        $routes->add('actualites', self::variant('/fr', 'actualites', 'fr'));
        $routes->addAlias('news.fr', 'actualites');
        $routes->addAlias('news.de', 'actualites');
        foreach (self::generators($routes) as $generator) {
            foreach (['fr' => '/fr', 'de' => '/base', 'fr_CA' => '/fr', 'it' => '/base'] as $locale => $expected) {
                $generator->getContext()->setParameter('_locale', $locale);
                self::assertSame($expected, $generator->generate('news'));
            }
        }
    }

    public function testDeprecatedAliasOnEachGeneration()
    {
        $routes = new RouteCollection();
        $routes->add('actualites', self::variant('/fr', 'actualites', 'fr'));
        $routes->addAlias('news.fr', 'actualites')->setDeprecated('example', '1.0', 'Retired %alias_id%.');
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = [$level, $message];

            return true;
        }, \E_USER_DEPRECATED);
        try {
            foreach (self::generators($routes) as $generator) {
                self::assertSame('/fr', $generator->generate('news', ['_locale' => 'fr']));
                self::assertSame('/fr', $generator->generate('news', ['_locale' => 'fr_CA']));
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame(array_fill(0, 4, [\E_USER_DEPRECATED, 'Since example 1.0: Retired news.fr.']), $messages);
    }

    public function testCircularAliasTakesPrecedenceOverBaseRoute()
    {
        $routes = new RouteCollection();
        $routes->add('news', new Route('/base'));
        $routes->addAlias('news.fr', 'next');
        $routes->addAlias('next', 'news.fr');
        $generator = new UrlGenerator($routes, new RequestContext());
        $this->expectException(RouteCircularReferenceException::class);
        $generator->generate('news', ['_locale' => 'fr']);
    }

    public function testNoRouteReportsTheOriginalName()
    {
        foreach (self::generators(new RouteCollection()) as $generator) {
            try {
                $generator->generate('missing', ['_locale' => 'fr_CA']);
                self::fail('Expected a missing route.');
            } catch (RouteNotFoundException $e) {
                self::assertStringContainsString('"missing"', $e->getMessage());
            }
        }
    }

    public function testChangesToRoutesAndDefaultsAreVisible()
    {
        $routes = new RouteCollection();
        $generator = new UrlGenerator($routes, new RequestContext(), null, 'fr');
        $routes->add('news', new Route('/base'));
        $routes->add('news.fr', $route = self::variant('/first', 'news', 'fr'));
        self::assertSame('/first', $generator->generate('news'));
        $route->setDefault('_canonical_route', 'wrong');
        self::assertSame('/base', $generator->generate('news'));
        $routes->add('news.fr', self::variant('/next', 'news', 'fr'));
        self::assertSame('/next', $generator->generate('news'));
        $routes->remove('news.fr');
        self::assertSame('/base', $generator->generate('news'));
    }

    public function testCustomCollectionSeesEveryLookup()
    {
        $routes = new class extends RouteCollection {
            public array $calls = [];

            public function get(string $name): ?Route
            {
                $this->calls[] = $name;

                return parent::get($name);
            }

            public function getAlias(string $name): ?Alias
            {
                $this->calls[] = 'alias '.$name;

                return parent::getAlias($name);
            }
        };
        $routes->add('news.fr_CA', new Route('/unrelated'));
        $routes->add('news.fr', self::variant('/fr', 'news', 'fr'));
        $generator = new UrlGenerator($routes, new RequestContext());
        self::assertSame('/fr', $generator->generate('news', ['_locale' => 'fr_CA']));
        self::assertSame(['news.fr_CA', 'alias news.fr_CA', 'news.fr'], $routes->calls);
    }

    public function testOverriddenDefaultCanChangeTheSelection()
    {
        $route = new class('/chosen') extends Route {
            public array $calls = [];

            public function getDefault(string $name): mixed
            {
                $this->calls[] = $name;

                return '_canonical_route' === $name ? 'news' : parent::getDefault($name);
            }
        };
        $routes = new RouteCollection();
        $routes->add('news.fr', $route);
        $generator = new UrlGenerator($routes, new RequestContext(), null, 'fr');
        self::assertSame('/chosen', $generator->generate('news'));
        self::assertSame(['_canonical_route', '_locale'], $route->calls);
    }

    public function testCompiledCanonicalNameByReference()
    {
        $routes = new RouteCollection();
        $routes->add('news', new Route('/base'));
        $routes->add('news.fr', self::variant('/fr', 'news', 'fr'));
        $rows = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        $canonical = 'news';
        $rows['news.fr'][1]['_canonical_route'] = &$canonical;
        $generator = new CompiledUrlGenerator($rows, new RequestContext(), null, 'fr');
        self::assertSame('/fr', $generator->generate('news'));
        $canonical = 'other';
        self::assertSame('/base', $generator->generate('news'));
    }
}
