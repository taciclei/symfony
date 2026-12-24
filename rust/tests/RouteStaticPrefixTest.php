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
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCompiler;

final class RouteStaticPrefixTest extends TestCase
{
    public static function prefixes(): iterable
    {
        yield 'literal' => ['/news', [], '/news', []];
        yield 'leading slash' => ['/{id}', [], '', ['id', 'id']];
        yield 'optional' => ['/{id}', ['id' => null], '', ['id', 'id']];
        yield 'important' => ['/{!id}', ['id' => null], '', ['id']];
        yield 'slash' => ['/news/{id}', [], '/news', ['id']];
        yield 'slash and important' => ['/news/{!id}', [], '/news', []];
        yield 'dot' => ['/news.{format}', [], '/news.', ['format', 'format']];
        yield 'null default' => ['/news.{format}', ['format' => null], '/news', ['format', 'format']];
        yield 'important with default' => ['/news.{!format}', ['format' => false], '/news', ['format']];
        yield 'adjacent' => ['/news{id}', [], '/news', ['id', 'id']];
        yield 'later variable' => ['/news-{tag}/{page}', [], '/news-', ['page', 'tag']];
        yield 'optional suffix' => ['/news-{tag}/{page}', ['page' => null], '/news-', ['page', 'tag', 'tag']];
        yield 'trailing text' => ['/news-{tag}/all', [], '/news-', ['tag']];
        yield 'unicode' => ['/café-{tag}', [], '/café-', ['tag', 'tag']];
        yield 'binary' => ["/a\0-{tag}", [], "/a\0-", ['tag', 'tag']];
    }

    #[DataProvider('prefixes')]
    public function testStaticPrefixAndDefaultReads(string $path, array $defaults, string $expected, array $reads)
    {
        $route = new Route($path, $defaults, [], ['utf8' => true]);
        $observable = new class($path, $defaults, [], ['utf8' => true]) extends Route {
            public array $reads = [];

            public function hasDefault(string $name): bool
            {
                $this->reads[] = $name;

                return parent::hasDefault($name);
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            $observable->reads = [];
            $compiled = RouteCompiler::compile($route);
            self::assertSame($expected, $compiled->getStaticPrefix());
            self::assertEquals($compiled, RouteCompiler::compile($observable));
            self::assertSame($reads, $observable->reads);
        }
    }

    public function testPrefixReflectsChangesToNullAndMissingDefaults()
    {
        $route = new Route('/news.{format}');
        foreach ([[], ['format' => null], ['format' => false], []] as $defaults) {
            $route->setDefaults($defaults);
            self::assertSame($defaults ? '/news' : '/news.', $route->compile()->getStaticPrefix());
        }
    }

    public function testCustomSeparatorUsesTheSameBytesAsTheCompiler()
    {
        $compiler = new class extends RouteCompiler {
            public const SEPARATORS = '/§';
        };
        $route = new Route('/café§{slug}', [], [], ['utf8' => true]);
        for ($i = 0; $i < 2; ++$i) {
            $route->setDefaults([]);
            self::assertSame('/café§', $compiler::compile($route)->getStaticPrefix());
            $route->setDefault('slug', null);
            self::assertSame('/café', $compiler::compile($route)->getStaticPrefix());
            self::assertSame('/café§', RouteCompiler::compile($route)->getStaticPrefix());
        }
    }

    public function testPrefixDoesNotInspectOrConvertDefaultValues()
    {
        $value = new class {
            public function __toString(): string
            {
                throw new LogicException('A default is present regardless of its string representation.');
            }
        };
        $route = new Route('/news-{tag}', ['tag' => $value]);
        self::assertSame('/news', RouteCompiler::compile($route)->getStaticPrefix());
        self::assertSame($value, $route->getDefault('tag'));
    }

    public function testHostAndPathCallbacksRemainInOrder()
    {
        $route = new class('/news-{tag}', [], [], [], 'api.{region}.example.org') extends Route {
            public array $reads = [];

            public function hasDefault(string $name): bool
            {
                $this->reads[] = $name;
                if ('tag' === $name && 3 === count($this->reads)) {
                    return true;
                }

                return false;
            }
        };
        self::assertSame('/news', RouteCompiler::compile($route)->getStaticPrefix());
        self::assertSame(['region', 'tag', 'tag'], $route->reads);
    }
}
