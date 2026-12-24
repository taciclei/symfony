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
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteAliasTest extends TestCase
{
    public function testLiveTargetsAndNumericNames()
    {
        $routes = new RouteCollection();
        $target = new Route('/a');
        $routes->add('0', $target);
        $names = ['0', '01', '1', '1.0', '1e0', '-0', '', "\0a", "\0b", "\xff"];
        for ($i = 1; $i < count($names); ++$i) {
            $routes->addAlias($names[$i], $names[$i - 1]);
            self::assertSame($target, $routes->get($names[$i]));
        }
        $copy = clone $routes;
        $replacement = new Route('/b');
        $routes->add('01', $replacement);
        self::assertSame($replacement, $routes->get("\xff"));
        self::assertSame('/a', $copy->get("\xff")->getPath());
        $routes->remove('01');
        self::assertNull($routes->get("\xff"));
        $routes->addAlias('1', '0');
        self::assertSame($target, $routes->get("\xff"));
    }

    public function testMissingTargetDuringCompilation()
    {
        $routes = new RouteCollection();
        $routes->addAlias('start', 'middle');
        $routes->addAlias('middle', 'missing');
        self::assertNull($routes->get('start'));

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('Target route "missing" for alias "start" does not exist.');
        (new CompiledUrlGeneratorDumper($routes))->getCompiledAliases();
    }

    #[DataProvider('cycles')]
    public function testExactCyclePath(int $prefix, int $length)
    {
        $routes = new RouteCollection();
        $names = ['01', '1', "a\0", "\xfe", '', '0'];
        for ($i = count($names); $i < $prefix + $length; ++$i) {
            $names[] = 'route'.$i;
        }
        for ($i = 0; $i < $prefix + $length; ++$i) {
            $routes->addAlias($names[$i], $names[$i + 1 === $prefix + $length ? $prefix : $i + 1]);
        }
        $cycle = array_slice($names, $prefix, $length);
        foreach (['lookup', 'compile'] as $operation) {
            if ('compile' === $operation && !$prefix) {
                $cycle[] = array_shift($cycle);
            }
            $path = [...$cycle, $cycle[0]];
            try {
                if ('lookup' === $operation) {
                    $routes->get($names[0]);
                } else {
                    (new CompiledUrlGeneratorDumper($routes))->getCompiledAliases();
                }
                self::fail('Expected an alias cycle.');
            } catch (RouteCircularReferenceException $e) {
                self::assertSame(sprintf('Circular reference detected for route "%s", path: "%s".', $cycle[0], implode(' -> ', $path)), $e->getMessage());
            }
        }
    }

    public static function cycles(): iterable
    {
        foreach ([0, 1, 2, 7, 32, 129] as $prefix) {
            foreach ([2, 3, 4, 17, 128] as $length) {
                yield [$prefix, $length];
            }
        }
    }

    public function testDeprecatedAliasCanChangeALaterHop()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a'));
        $routes->add('b', $expected = new Route('/b'));
        $routes->addAlias('start', 'old');
        $routes->addAlias('old', 'last')->setDeprecated('example', '1.0', 'Retired %alias_id%.');
        $routes->addAlias('last', 'a');
        $calls = [];
        set_error_handler(static function (int $level, string $message) use ($routes, &$calls): bool {
            $calls[] = [$level, $message];
            $routes->addAlias('last', 'b');

            return true;
        }, \E_USER_DEPRECATED);
        try {
            self::assertSame($expected, $routes->get('start'));
            $routes->addAlias('last', 'a');
            $dumper = new CompiledUrlGeneratorDumper($routes);
            $compiled = $dumper->getCompiledAliases();
            self::assertSame($dumper->getCompiledRoutes()['b'][3], $compiled['start'][3]);
            self::assertSame([$routes->getAlias('old')->getDeprecation('old')], $compiled['start'][6]);
        } finally {
            restore_error_handler();
        }
        self::assertSame(array_fill(0, 2, [\E_USER_DEPRECATED, 'Since example 1.0: Retired old.']), $calls);
    }

    public function testOverriddenAliasLookupInCompiler()
    {
        $routes = new class extends RouteCollection {
            public array $calls = [];

            public function getAlias(string $name): ?Alias
            {
                $this->calls[] = $name;

                return 'middle' === $name ? new Alias('b') : parent::getAlias($name);
            }
        };
        $routes->add('a', new Route('/a'));
        $routes->add('b', new Route('/b'));
        $routes->addAlias('start', 'middle');
        $routes->addAlias('middle', 'a');
        $dumper = new CompiledUrlGeneratorDumper($routes);
        self::assertSame($dumper->getCompiledRoutes()['b'], $dumper->getCompiledAliases()['start']);
        self::assertSame(['middle', 'b', 'a'], $routes->calls);
    }

    public function testOverriddenAndLazyAliasMethods()
    {
        $routes = new RouteCollection();
        $routes->add('target', $target = new Route('/live'));
        $routes->addAlias('start', 'next');
        $alias = new class('ignored') extends Alias {
            public int $calls = 0;

            public function getId(): string
            {
                ++$this->calls;

                return 'lazy';
            }
        };
        $initializations = 0;
        $lazy = (new ReflectionClass(Alias::class))->newLazyGhost(static function (Alias $instance) use (&$initializations): void {
            ++$initializations;
            $instance->__construct('target');
        });
        (new ReflectionProperty(RouteCollection::class, 'aliases'))->setValue($routes, $routes->getAliases() + ['next' => $alias, 'lazy' => $lazy]);
        self::assertSame($target, $routes->get('start'));
        self::assertSame(1, $initializations);
        self::assertSame(1, $alias->calls);
        $dumper = new CompiledUrlGeneratorDumper($routes);
        self::assertSame($dumper->getCompiledRoutes()['target'], $dumper->getCompiledAliases()['start']);
        self::assertSame(3, $alias->calls);
    }
}
