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
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteAuthorityTest extends TestCase
{
    private function generators(RequestContext $context): array
    {
        $routes = new RouteCollection();
        $routes->add('news', new Route('/news'));
        $routes->add('secure', new Route('/news', schemes: ['https']));
        $routes->add('tenant', new Route('/news', host: '{tenant}.test'));

        return [new UrlGenerator($routes, $context), new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context)];
    }

    public static function authorities(): iterable
    {
        yield 'default HTTP' => ['http', 'example.test', 80, 443, 'http://example.test', '//example.test'];
        yield 'default HTTPS' => ['https', 'example.test', 80, 443, 'https://example.test', '//example.test'];
        yield 'HTTP on 443' => ['http', 'example.test', 443, 8443, 'http://example.test:443', '//example.test:443'];
        yield 'HTTPS on 80' => ['https', 'example.test', 8080, 80, 'https://example.test:80', '//example.test:80'];
        yield 'IPv6' => ['https', '[::1]', 8080, 8443, 'https://[::1]:8443', '//[::1]:8443'];
        yield 'zero' => ['http', 'x', 0, 0, 'http://x:0', '//x:0'];
        yield 'minimum' => ['http', 'x', \PHP_INT_MIN, 0, 'http://x:'.\PHP_INT_MIN, '//x:'.\PHP_INT_MIN];
        yield 'maximum' => ['https', 'x', 0, \PHP_INT_MAX, 'https://x:'.\PHP_INT_MAX, '//x:'.\PHP_INT_MAX];
        yield 'file' => ['file', '', 8080, 8443, 'file://', '//'];
        yield 'no scheme' => ['', 'x', 8080, 8443, '//x', '//x'];
        yield 'no host' => ['http', '', 8080, 8443, '', ''];
        yield 'empty' => ['', '', 8080, 8443, '', ''];
        yield 'custom' => ['custom', 'host', 8080, 8443, 'custom://host', '//host'];
        yield 'binary' => ['https', "a\xff", 80, 443, "https://a\xff", "//a\xff"];
        yield 'long' => ['http', str_repeat('a', 256), 80, 443, 'http://'.str_repeat('a', 256), '//'.str_repeat('a', 256)];
    }

    #[DataProvider('authorities')]
    public function testAbsoluteUrlAndNetworkPath(string $scheme, string $host, int $http, int $https, string $absolute, string $network)
    {
        $context = new RequestContext('/app', 'GET', $host, $scheme, $http, $https);
        foreach ($this->generators($context) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($absolute.'/app/news', $generator->generate('news', [], UrlGenerator::ABSOLUTE_URL));
                self::assertSame($network.'/app/news', $generator->generate('news', [], UrlGenerator::NETWORK_PATH));
                self::assertSame('/app/news', $generator->generate('news'));
            }
        }
    }

    public function testHostOrSchemeCanForceADifferentReferenceType()
    {
        $context = new RequestContext('/app', 'GET', 'old.test', 'http', 8080, 8443);
        foreach ($this->generators($context) as $generator) {
            foreach ([8080, 8081, 80] as $port) {
                $context->setHttpPort($port)->setHttpsPort($port + 1);
                $suffix = 80 === $port ? '' : ':'.$port;
                self::assertSame('//new.test'.$suffix.'/app/news', $generator->generate('tenant', ['tenant' => 'new']));
                self::assertSame('/app/news', $generator->generate('tenant', ['tenant' => 'old']));
                self::assertSame('https://old.test:'.($port + 1).'/app/news?a=b#c', $generator->generate('secure', ['a' => 'b', '_fragment' => 'c'], UrlGenerator::NETWORK_PATH));
            }
        }
    }

    public function testCustomContextCanChangeThePortOnItsSecondRead()
    {
        $context = new class extends RequestContext {
            public array $calls = [];

            public function getHttpPort(): int
            {
                return $this->calls[] = 8000 + count($this->calls);
            }
        };
        foreach ($this->generators($context) as $generator) {
            $context->calls = [];
            self::assertSame('http://localhost:8001/news', $generator->generate('news', [], UrlGenerator::ABSOLUTE_URL));
            self::assertSame('//localhost:8003/news', $generator->generate('news', [], UrlGenerator::NETWORK_PATH));
            self::assertSame('/news', $generator->generate('news'));
            self::assertSame([8000, 8001, 8002, 8003], $context->calls);
        }
    }
}
