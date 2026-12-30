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
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\NoConfigurationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

final class RouteRecognitionTest extends TestCase
{
    private static function table(array $routes): array
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => $route) {
            $collection->add($name, $route);
        }

        return (new CompiledUrlMatcherDumper($collection))->getCompiledRoutes();
    }

    private static function blog(): array
    {
        return [
            'home' => new Route('/{_locale}', ['_locale' => 'en', '_controller' => 'home'], ['_locale' => 'en|fr|pt_BR']),
            'post' => new Route('/{_locale}/posts/{slug}', ['_locale' => 'en'], ['_locale' => 'en|fr|pt_BR', 'slug' => '[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*'], methods: ['GET']),
            'comment' => new Route('/{_locale}/posts/{slug}', ['_locale' => 'en'], ['_locale' => 'en|fr|pt_BR'], methods: ['POST']),
            'edit' => new Route('/admin/{id}/edit', [], ['id' => '\d+'], methods: ['GET', 'POST']),
            'page' => new Route('/page/{page}.{_format}', ['page' => 1, '_format' => 'html'], ['page' => '[1-9]\d*', '_format' => 'html|xml']),
            'secure' => new Route('/account/{tab}', ['tab' => null], [], [], '', ['https']),
            'login' => new Route('/login', ['_controller' => 'login']),
            'any' => new Route('/files/{path}', [], ['path' => '.+']),
            'upper' => new Route('/u/{word}', [], ['word' => '\p{Lu}+'], ['utf8' => true]),
        ];
    }

    public static function paths(): iterable
    {
        yield 'default locale' => ['/', ['_route' => 'home', '_locale' => 'en', '_controller' => 'home']];
        yield 'locale' => ['/pt_BR', ['_route' => 'home', '_locale' => 'pt_BR', '_controller' => 'home']];
        yield 'prefix of a locale' => ['/pt', null];
        yield 'slug' => ['/fr/posts/a-b-c', ['_route' => 'post', '_locale' => 'fr', 'slug' => 'a-b-c']];
        yield 'refused by the first requirement' => ['/fr/posts/a--b', ['POST']];
        yield 'other method' => ['/fr/posts/a--b', ['_route' => 'comment', '_locale' => 'fr', 'slug' => 'a--b'], 'POST'];
        yield 'no accepted method' => ['/fr/posts/a-b', ['GET', 'POST'], 'PUT'];
        yield 'head' => ['/admin/12/edit', ['_route' => 'edit', 'id' => '12'], 'HEAD'];
        yield 'not a number' => ['/admin/1x/edit', null];
        yield 'encoded path' => ['/admin/%312/edit', ['_route' => 'edit', 'id' => '12']];
        yield 'all optional' => ['/page', ['_route' => 'page', 'page' => 1, '_format' => 'html']];
        yield 'one optional' => ['/page/7', ['_route' => 'page', 'page' => '7', '_format' => 'html']];
        yield 'both optional' => ['/page/7.xml', ['_route' => 'page', 'page' => '7', '_format' => 'xml']];
        yield 'wrong format' => ['/page/7.xm', null];
        yield 'static' => ['/login', ['_route' => 'login', '_controller' => 'login']];
        yield 'static with a slash' => ['/login/', null];
        yield 'slashes in a variable' => ['/files/a/b//c/', ['_route' => 'any', 'path' => 'a/b//c/']];
        yield 'new line at the end' => ["/files/a\n", ['_route' => 'any', 'path' => "a\n"]];
        yield 'dot segment' => ['/files/a/../b', null];
        yield 'unicode requirement' => ['/u/'.rawurlencode('É'), ['_route' => 'upper', 'word' => 'É']];
        yield 'default of the last variable' => ['/account', ['_route' => 'secure', 'tab' => null], 'GET', 'https'];
        yield 'wrong scheme' => ['/account/keys', null];
        yield 'absent' => ['/absent', null];
        yield 'long variable' => ['/files/'.str_repeat('a/', 2000).'z', ['_route' => 'any', 'path' => str_repeat('a/', 2000).'z']];
    }

    /**
     * @param array|null $expected The parameters, the allowed methods, or null when no route matches
     */
    #[DataProvider('paths')]
    public function testPath(string $path, ?array $expected, string $method = 'GET', string $scheme = 'http')
    {
        $matcher = new CompiledUrlMatcher(self::table(self::blog()), new RequestContext('', $method, 'example.org', $scheme));

        // The second call finds the expressions of the first one.
        foreach ([1, 2] as $_) {
            $error = null;
            try {
                $actual = $matcher->match($path);
            } catch (MethodNotAllowedException $error) {
                $actual = $error->getAllowedMethods();
            } catch (ResourceNotFoundException $error) {
                $actual = null;
                self::assertSame('No routes found for "'.rawurldecode($path).'".', $error->getMessage());
            }
            if (null !== $expected && null !== $actual && !array_is_list($expected)) {
                ksort($expected);
                ksort($actual);
            }
            self::assertSame($expected, $actual);
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
        }
    }

    public function testBrokenUnicodeKeepsTheErrorOfTheExpression()
    {
        $matcher = new CompiledUrlMatcher(self::table(self::blog()), new RequestContext());

        try {
            $matcher->match("/u/\xff");
            self::fail('The path is not valid.');
        } catch (ResourceNotFoundException $error) {
            self::assertSame("No routes found for \"/u/\xff\".", $error->getMessage());
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        }
    }

    public function testNamesThatAreNotAscii()
    {
        $collection = new RouteCollection();
        foreach (['actualité', "x\xff", 'réglages_éditoriaux'] as $name) {
            foreach (['fr', 'en'] as $locale) {
                $collection->add("$name.$locale", new Route("/$locale/{id}", ['_locale' => $locale, '_canonical_route' => $name], ['_locale' => $locale]));
            }
        }
        $context = new RequestContext();
        $generator = new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($collection))->getCompiledRoutes(), $context);
        $context->setParameter('_locale', 'fr_CA');

        foreach (['actualité', "x\xff", 'réglages_éditoriaux'] as $name) {
            self::assertSame('/fr/1', $generator->generate($name, ['id' => 1]));
            self::assertSame('/en/2', $generator->generate($name, ['id' => 2, '_locale' => 'en']));
        }
    }

    public function testRootWithoutRoutes()
    {
        $matcher = new CompiledUrlMatcher(self::table(['a' => new Route('/a')]), new RequestContext());

        $this->expectException(NoConfigurationException::class);
        $matcher->match('/');
    }

    public function testHosts()
    {
        $table = self::table([
            'exact' => new Route('/a', [], [], [], 'example.org'),
            'region' => new Route('/a', ['region' => 'none'], ['region' => 'fr|en'], [], '{region}.example.org'),
            'user' => new Route('/users/{id}', [], [], [], '{region}.example.org'),
            'other' => new Route('/a'),
        ]);
        $context = new RequestContext('', 'GET', 'Example.org');
        $matcher = new CompiledUrlMatcher($table, $context);

        self::assertSame(['_route' => 'exact'], $matcher->match('/a'));
        $context->setHost('FR.example.org');
        self::assertEquals(['_route' => 'region', 'region' => 'fr'], $matcher->match('/a'));
        self::assertEquals(['_route' => 'user', 'region' => 'fr', 'id' => '7'], $matcher->match('/users/7'));
        $context->setHost('de.example.org');
        self::assertSame(['_route' => 'other'], $matcher->match('/a'));
    }

    public function testInheritedMethodsAreCalledTheSameWay()
    {
        $context = new class('', 'GET', 'fr.example.org') extends RequestContext {
            public array $calls = [];

            public function getMethod(): string
            {
                $this->calls[] = 'method';

                return parent::getMethod();
            }

            public function getScheme(): string
            {
                $this->calls[] = 'scheme';

                return 'https';
            }
        };
        $table = self::table([
            'first' => new Route('/a/{id}', [], [], [], '', ['http']),
            'second' => new Route('/a/{name}', [], [], [], '', ['https']),
        ]);

        self::assertSame('second', (new CompiledUrlMatcher($table, $context))->match('/a/1')['_route']);
        self::assertSame(['method', 'scheme', 'scheme'], $context->calls);

        $matcher = new class(self::table(['host' => new Route('/a', ['x' => 1], [], [], '{region}.example.org')]), new RequestContext('', 'GET', 'fr.example.org')) extends CompiledUrlMatcher {
            public array $calls = [];

            protected function mergeDefaults(array $params, array $defaults): array
            {
                $this->calls[] = [$params['region'], $params['_route'], $defaults['x']];

                return parent::mergeDefaults($params, $defaults);
            }
        };
        self::assertEquals(['_route' => 'host', 'x' => 1, 'region' => 'fr'], $matcher->match('/a'));
        self::assertSame([['fr', 'host', 1]], $matcher->calls);
    }

    public function testPlainSubclassOfTheContext()
    {
        $context = new class('', 'POST', 'example.org') extends RequestContext {
            private string $method = 'GET';

            public function other(): string
            {
                return $this->method;
            }
        };
        $matcher = new CompiledUrlMatcher(self::table(['a' => new Route('/a', methods: ['POST'])]), $context);

        self::assertSame(['_route' => 'a'], $matcher->match('/a'));
        self::assertSame('GET', $context->other());
    }

    public function testRedirections()
    {
        $context = new RequestContext('', 'GET', 'example.org');
        $matcher = new class(self::table([
            'list' => new Route('/list/', ['x' => 1]),
            'item' => new Route('/item/{id}', schemes: ['https', 'http']),
            'secure' => new Route('/secure/{id}', schemes: ['https']),
            'post' => new Route('/post/', methods: ['POST']),
        ]), $context) extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface {
            public array $calls = [];

            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                $this->calls[] = [$path, $route, $scheme, $this->context->getScheme()];
                if ('/secure/0' === $path) {
                    throw new LogicException('Refused.');
                }

                return ['_controller' => 'redirect'];
            }
        };

        self::assertEquals(['_controller' => 'redirect', '_route' => 'list', 'x' => 1], $matcher->match('/list'));
        self::assertEquals(['_controller' => 'redirect', '_route' => 'item', 'id' => '4'], $matcher->match('/item/4/'));
        self::assertEquals(['_controller' => 'redirect', '_route' => 'secure', 'id' => '4', '_scheme_redirect' => true], $matcher->match('/secure/4'));
        self::assertSame([['/list/', 'list', null, 'http'], ['/item/4', 'item', null, 'http'], ['/secure/4', 'secure', 'https', 'https']], $matcher->calls);

        try {
            $matcher->match('/secure/0');
            self::fail('The exception was lost.');
        } catch (LogicException $error) {
            self::assertSame('Refused.', $error->getMessage());
        }
        self::assertSame('http', $context->getScheme());

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/post');
    }

    public function testParametersAreNotShared()
    {
        $matcher = new CompiledUrlMatcher(self::table(self::blog()), new RequestContext());

        $first = $matcher->match('/login');
        $first['_controller'] = 'changed';
        self::assertSame('login', $matcher->match('/login')['_controller']);

        $second = $matcher->match('/page/7');
        $second['_format'] = 'changed';
        self::assertSame('html', $matcher->match('/page/8')['_format']);
    }

    public function testManyRoutes()
    {
        $routes = [];
        for ($i = 0; $i < 1500; ++$i) {
            $routes["route$i"] = new Route('/'.md5((string) $i)."/{id}/item$i", [], ['id' => '\d+']);
        }
        $matcher = new CompiledUrlMatcher(self::table($routes), new RequestContext());

        foreach ([0, 9, 10, 749, 1499] as $i) {
            self::assertEquals(['_route' => "route$i", 'id' => '5'], $matcher->match('/'.md5((string) $i)."/5/item$i"));
        }
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/'.md5('3').'/5/item4');
    }

    public function testRouterCallsItsOwnGenerator()
    {
        $collection = new RouteCollection();
        $collection->add('a', new Route('/a/{id}'));
        $routes = (new CompiledUrlGeneratorDumper($collection))->getCompiledRoutes();
        $router = new class($routes) extends Router {
            public int $calls = 0;

            public function __construct(private array $table)
            {
                $this->context = new RequestContext('/app');
            }

            public function getGenerator(): UrlGeneratorInterface
            {
                ++$this->calls;

                return $this->generator ??= new CompiledUrlGenerator($this->table, $this->context);
            }
        };

        self::assertSame('/app/a/3', $router->generate('a', ['id' => 3]));
        self::assertSame('/app/a/4?b=c', $router->generate('a', ['id' => 4, 'b' => 'c']));
        self::assertSame(2, $router->calls);
    }
}
