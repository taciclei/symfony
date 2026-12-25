<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Generator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteFullGenerationTest extends TestCase
{
    #[DataProvider('provideUsualUrls')]
    public function testUsualUrls(string $expected, string $name, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH)
    {
        $generator = self::createGenerator();
        self::assertSame($expected, $generator->generate($name, $parameters, $type));
        // Both backends must have the same number of assertions.
        self::assertSame($expected, \extension_loaded('symfony_rust') ? symfony_rust_route_generate($generator, $name, $parameters, $type) : $expected);
    }

    public static function provideUsualUrls(): iterable
    {
        yield 'root' => ['/app/', 'home'];
        yield 'query' => ['/app/?q=a%20b/%C3%A9&n=3&t=1&f=0', 'home', ['q' => 'a b/é', 'none' => null, 'n' => 3, 't' => true, 'f' => false]];
        yield 'placeholder' => ['/app/post/some-slug', 'post', ['slug' => 'some-slug']];
        yield 'encoded value' => ['/app/any/%C3%A9%20@', 'any', ['value' => 'é @']];
        yield 'all defaults' => ['/app/page', 'page'];
        yield 'default value' => ['/app/page', 'page', ['number' => '1', '_format' => 'html']];
        yield 'last optional value' => ['/app/page/1.xml', 'page', ['_format' => 'xml']];
        yield 'default that is not in the path' => ['/app/extra?b=2', 'extra', ['a' => '1', 'b' => 2]];
        yield 'locale of the context' => ['/app/en/about', 'about'];
        yield 'given locale' => ['/app/fr/a-propos', 'about', ['_locale' => 'fr_BE']];
        yield 'absolute' => ['http://localhost:8080/app/post/a', 'post', ['slug' => 'a'], UrlGeneratorInterface::ABSOLUTE_URL];
        yield 'network' => ['//localhost:8080/app/post/a', 'post', ['slug' => 'a'], UrlGeneratorInterface::NETWORK_PATH];
    }

    #[DataProvider('provideCasesForPhp')]
    public function testUnusualCasesStayInPhp(string|false $expected, string $name, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH)
    {
        $generator = self::createGenerator();
        self::assertNull(\extension_loaded('symfony_rust') ? symfony_rust_route_generate($generator, $name, $parameters, $type) : null);
        if (false === $expected) {
            $this->expectException(InvalidParameterException::class);
        }
        self::assertSame($expected, $generator->generate($name, $parameters, $type));
    }

    public static function provideCasesForPhp(): iterable
    {
        yield 'invalid value' => [false, 'post', ['slug' => 'A_B']];
        yield 'dots' => [false, 'any', ['value' => '..']];
        yield 'dots before an encoded slash' => [false, 'encoded', ['value' => '..']];
        yield 'dots before a slash encoded by two parts' => [false, 'split', ['value' => '..', 'end' => '2Fx']];
        yield 'digit outside of ASCII' => [false, 'letters', ['value' => "\u{663}"]];
        yield 'array' => ['/app/?a%5B0%5D=1', 'home', ['a' => [1]]];
        yield 'object' => ['/app/post/x', 'post', ['slug' => new class {
            public function __toString(): string
            {
                return 'x';
            }
        }]];
        yield 'fragment' => ['/app/#top', 'home', ['_fragment' => 'top']];
        yield 'query parameters' => ['/app/?a=1', 'home', ['_query' => ['a' => 1]]];
        yield 'scheme' => ['https://localhost/app/secure', 'secure'];
        yield 'host' => ['//api.example.com:8080/app/host', 'host', ['sub' => 'api']];
        yield 'relative' => ['../post/a', 'post', ['slug' => 'a'], UrlGeneratorInterface::RELATIVE_PATH];
    }

    public function testInheritedClassesStayInPhp()
    {
        $context = new class('/app') extends RequestContext {
            public function getBaseUrl(): string
            {
                return '/other';
            }
        };
        $generator = self::createGenerator();
        $generator->setContext($context);
        self::assertSame('/other/', $generator->generate('home'));

        $generator = new class([], new RequestContext('/app')) extends CompiledUrlGenerator {
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return parent::generate($name, $parameters, $referenceType);
            }

            protected function doGenerate(array $variables, array $defaults, array $requirements, array $tokens, array $parameters, string $name, int $referenceType, array $hostTokens, array $requiredSchemes = []): string
            {
                return 'custom';
            }
        };
        (new \ReflectionProperty(CompiledUrlGenerator::class, 'compiledRoutes'))->setValue($generator, ['home' => [[], [], [], [['text', '/']], [], [], []]]);
        self::assertSame('custom', $generator->generate('home'));
    }

    public function testStateIsReadAgain()
    {
        $generator = self::createGenerator();
        self::assertSame('/app/post/a', $generator->generate('post', ['slug' => 'a']));
        $generator->getContext()->setBaseUrl('/new');
        self::assertSame('/new/post/a', $generator->generate('post', ['slug' => 'a']));
        $generator->setStrictRequirements(null);
        self::assertSame('/new/post/A_B', $generator->generate('post', ['slug' => 'A_B']));
        $generator->setStrictRequirements(false);
        self::assertSame('', $generator->generate('post', ['slug' => 'A_B']));
    }

    public function testLastPcreErrorIsClearedByAValidatedValue()
    {
        $generator = self::createGenerator();
        preg_match('//u', "\xff");
        $generator->generate('home');
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        $generator->generate('post', ['slug' => 'a']);
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionsOfTheNamespaceAreCalled()
    {
        $generator = self::createGenerator();
        eval('namespace Symfony\Component\Routing\Generator; function http_build_query(...$arguments) { return "replaced"; }');
        self::assertSame('/app/?replaced', $generator->generate('home', ['a' => 1]));
    }

    private static function createGenerator(): CompiledUrlGenerator
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('post', new Route('/post/{slug}', [], ['slug' => '[a-z0-9-]+']));
        $routes->add('any', new Route('/any/{value}'));
        $routes->add('encoded', new Route('/encoded/{value}%2Fend'));
        $routes->add('split', new Route('/split/{value}%{end}'));
        $routes->add('letters', new Route('/letters/{value}', [], ['value' => '[^\d]+'], ['utf8' => true]));
        $routes->add('page', new Route('/page/{number}.{_format}', ['number' => 1, '_format' => 'html'], ['number' => '\d+', '_format' => 'html|xml']));
        $routes->add('extra', new Route('/extra', ['a' => 1]));
        $routes->add('secure', new Route('/secure', [], [], [], '', ['https']));
        $routes->add('host', new Route('/host', [], [], [], '{sub}.example.com'));
        foreach (['en' => '/en/about', 'fr' => '/fr/a-propos'] as $locale => $path) {
            $routes->add('about.'.$locale, new Route($path, ['_locale' => $locale, '_canonical_route' => 'about'], ['_locale' => $locale]));
        }
        $context = new RequestContext('/app', 'GET', 'localhost', 'http', 8080, 443, '/app/x');
        $context->setPathInfo('/x/y');
        $context->setParameter('_locale', 'en');

        return new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);
    }
}
