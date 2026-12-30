<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableCompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class RouteRenderingLimitsTest extends TestCase
{
    #[DataProvider('provideReplacements')]
    public function testAnObjectChangesAnotherParameter(mixed $new, string $expected)
    {
        foreach (self::generators() as $generator) {
            $calls = 0;
            $value = 'before';
            $object = new Code(static function () use (&$calls, &$value, $new) {
                ++$calls;
                $value = $new;

                return 'a';
            });
            self::assertSame($expected, $generator->generate('query', ['o' => $object, 'q' => &$value]));
            self::assertSame(1, $calls);
        }
    }

    public static function provideReplacements(): iterable
    {
        yield 'text' => ['after', '/?o=a&q=after'];
        yield 'object' => [new Code(static fn () => 'b'), '/?o=a&q=b'];
        yield 'array' => [[1, 2], '/?o=a&q%5B0%5D=1&q%5B1%5D=2'];
        yield 'stream' => [fopen('php://memory', 'r'), '/?o=a'];
    }

    public function testValuesOfAnObjectThatHaveNoText()
    {
        foreach (self::generators() as $generator) {
            $calls = 0;
            $object = new Code(static function () use (&$calls) {
                ++$calls;

                return 'a';
            });
            $values = (object) ['nan' => \NAN, 'stream' => fopen('php://memory', 'r'), 'object' => $object];
            $messages = [];
            set_error_handler(static function (int $type, string $message) use (&$messages) {
                $messages[] = $message;

                return true;
            });
            try {
                $url = $generator->generate('query', ['v' => $values]);
            } finally {
                restore_error_handler();
            }
            self::assertSame('/?v%5Bnan%5D=NAN&v%5Bobject%5D=a', $url);
            self::assertSame(\PHP_VERSION_ID >= 80500 ? ['unexpected NAN value was coerced to string'] : [], $messages);
            self::assertSame(1, $calls);
        }
    }

    public function testPrecisionOfNumbers()
    {
        $precision = ini_set('precision', '40');
        try {
            foreach (self::generators() as $generator) {
                $calls = 0;
                $object = new Code(static function () use (&$calls) {
                    ++$calls;

                    return 'a';
                });
                self::assertSame('/?o=a&v%5Bn%5D=0.5&v%5Bm%5D=0.1000000000000000055511151231257827021182', $generator->generate('query', ['o' => $object, 'v' => (object) ['n' => 0.5, 'm' => 0.1]]));
                self::assertSame(1, $calls);
            }
        } finally {
            ini_set('precision', $precision);
        }
    }

    public function testDeepObjects()
    {
        $object = null;
        for ($i = 0; $i < 1200; ++$i) {
            $object = (object) ['n' => $object, 'v' => 1200 === $i + 1 ? 'x' : null];
        }
        foreach (self::generators() as $generator) {
            self::assertSame('/?o%5Bv%5D=x', $generator->generate('query', ['o' => $object]));
        }
    }

    public function testAReferenceInsideAnObjectStaysShared()
    {
        foreach (self::generators() as $generator) {
            $number = 1;
            $values = ['n' => &$number, 'o' => new Code(static fn () => 'a')];
            $object = new \stdClass();
            $object->values = &$values;
            self::assertSame('/?v%5Bvalues%5D%5Bn%5D=1&v%5Bvalues%5D%5Bo%5D=a', $generator->generate('query', ['v' => $object]));
            $number = 2;
            self::assertSame(['n' => 2, 'o' => 'a'], $values);
        }
    }

    public function testAnArrayThatContainsItselfStopsAtItsSecondVisit()
    {
        foreach (self::generators() as $generator) {
            $calls = 0;
            $values = [new Code(static function () use (&$calls) {
                ++$calls;

                return 'a';
            })];
            $values[] = &$values;
            $object = new \stdClass();
            $object->values = &$values;
            try {
                $generator->generate('query', ['v' => $object]);
                self::fail();
            } catch (\Error $e) {
                self::assertSame('Recursion detected', $e->getMessage());
            }
            self::assertSame(1, $calls);
            self::assertSame('a', $values[0]);
            unset($values[1]);
        }
    }

    public function testAnObjectReplacesTheContext()
    {
        foreach (self::generators() as $generator) {
            $context = new class('/other', host: 'other.org', scheme: 'https') extends RequestContext {
                public array $calls = [];

                public function getHost(): string
                {
                    $this->calls[] = 'host';

                    return 'asked.org';
                }

                public function getHttpsPort(): int
                {
                    $this->calls[] = 'port';

                    return 8443;
                }
            };
            $context->calls = [];
            $object = new Code(static function () use ($generator, $context) {
                $generator->setContext($context);

                return 'a';
            });
            self::assertSame('https://asked.org:8443/other/path/a', $generator->generate('path', ['p' => $object], UrlGenerator::ABSOLUTE_URL));
            self::assertSame(['host', 'port', 'port'], $context->calls);
        }
    }

    public function testNullInAHostKeepsItsDeprecation()
    {
        foreach (self::generators() as $generator) {
            $messages = [];
            set_error_handler(static function (int $type, string $message) use (&$messages) {
                $messages[] = $message;

                return true;
            });
            try {
                self::assertSame('//.org/', $generator->generate('host', ['h' => null]));
            } finally {
                restore_error_handler();
            }
            self::assertSame(['preg_match(): Passing null to parameter #2 ($subject) of type string is deprecated'], $messages);
        }
    }

    public function testVariablesThatPhpReadsInItsOwnWay()
    {
        $generator = new class([], new RequestContext()) extends CompiledUrlGenerator {
            public array $changed = [];

            public function render(array $variables, array $tokens, array $parameters): string
            {
                return $this->doGenerate($variables, [], [], $tokens, $parameters, 'name', self::ABSOLUTE_PATH, []);
            }

            public function encodeSpaces(): void
            {
                $this->decodedChars['%20'] = '_';
            }
        };
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('/3', $generator->render(['5'], [['variable', '/', '\d', '5']], ['5' => 3]));
            foreach ([[['a', 'a'], [], ['a']], [['_query'], ['_query' => ['b' => 1]], ['_query']]] as [$variables, $parameters, $missing]) {
                try {
                    $generator->render($variables, [['text', '/']], $parameters);
                    self::fail();
                } catch (MissingMandatoryParametersException $e) {
                    self::assertSame($missing, $e->getMissingParameters());
                }
            }
        }
        $object = new Code(static function () use ($generator) {
            $generator->encodeSpaces();

            return 'a b/.';
        });
        self::assertSame('/a_b/.c', $generator->render(['p'], [['text', 'c'], ['variable', '/', '.+', 'p']], ['p' => $object]));
    }

    public function testAnInvalidExpressionIsReadOnce()
    {
        $routes = new RouteCollection();
        $routes->add('number', new Route('/a/', [], [], [], '', ['5'], ['GET']));
        $routes->add('invalid', new Route('/b/{c}'));
        $tables = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        $tables[2] = [0 => '{^(?'];
        $context = new class extends RequestContext {
            public function setScheme(string $scheme): static
            {
                return parent::setScheme($scheme);
            }
        };
        foreach ([new RequestContext(), $context] as $context) {
            $matcher = new class($tables, $context) extends RedirectableCompiledUrlMatcher {
                public function redirect(string $path, string $route, ?string $scheme = null): array
                {
                    return ['to' => $path, 'scheme' => $scheme];
                }
            };
            for ($i = 0; $i < 3; ++$i) {
                $warnings = 0;
                set_error_handler(static function () use (&$warnings) {
                    ++$warnings;

                    return true;
                });
                try {
                    $match = $matcher->match('/a/');
                } finally {
                    restore_error_handler();
                }
                self::assertSame('5', $match['scheme']);
                self::assertSame('number', $match['_route']);
                self::assertSame(1, $warnings);
            }
        }
    }

    private static function generators(): iterable
    {
        $routes = new RouteCollection();
        $routes->add('query', new Route('/'));
        $routes->add('path', new Route('/path/{p}'));
        $routes->add('host', new Route('/', [], ['h' => '.*'], [], '{h}.org'));
        $compiled = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        foreach ([
            static fn () => new CompiledUrlGenerator($compiled, new RequestContext()),
            static fn () => new class($compiled, new RequestContext()) extends CompiledUrlGenerator {
            },
            static fn () => new UrlGenerator($routes, new RequestContext()),
        ] as $create) {
            // PHP runs each part once before Rust does.
            for ($i = 0; $i < 3; ++$i) {
                $generator = $create();
                $generator->generate('query', ['a' => 1, 'o' => (object) ['t' => new Code(static fn () => 'a')]]);
                $generator->generate('path', ['p' => new Code(static fn () => 'a')], UrlGenerator::ABSOLUTE_URL);
                $generator->generate('host', ['h' => 'a']);
            }
            yield $generator;
        }
    }
}

class Code
{
    public function __construct(private \Closure $code)
    {
    }

    public function __toString(): string
    {
        return ($this->code)();
    }
}
