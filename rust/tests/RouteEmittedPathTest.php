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
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteEmittedPathTest extends TestCase
{
    private static function generators(Route $route, ?LoggerInterface $logger = null): iterable
    {
        $routes = new RouteCollection();
        $routes->add('entry', $route);

        yield new UrlGenerator($routes, new RequestContext(), $logger);
        yield new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext(), $logger);
    }

    public static function requirements(): iterable
    {
        yield 'positive ahead' => ['a(?=b)', 'a', 'a'];
        yield 'negative ahead' => ['(?!draft)[a-z]+', 'draft', 'draft'];
        yield 'positive behind' => ['(?<=b)c', 'c', 'c'];
        yield 'negative behind' => ['a(?<!a)b', 'ab', 'ab'];
        yield 'groups' => ['a(?=b(?:c|d)(?:e))f', 'af', 'af'];
        yield 'escaped close' => ['a(?!b\\)c)d', 'ad', 'ad'];
        yield 'escaped open' => ['a(?<=b\\(c)d', 'ad', 'ad'];
        yield 'consecutive' => ['(?<!a)(?=b)(?!c)(?<=d)x', 'x', 'x'];
        yield 'alternation' => ['(foo|bar)(?=/)', 'BAR', 'BAR'];
        yield 'nested assertion' => ['(?=(?!bad)[a-z]+)rest', 'rest', 'rest'];
        yield 'escaped backslash' => ['a(?=b\\\\)c', 'ac', 'ac'];
        yield 'decoded slash' => ['a/(?=end)b', 'a%2Fb', 'a%2Fb'];
        yield 'utf8' => ['(?<=x)\\p{L}+', 'été', '%C3%A9t%C3%A9', true];
        yield 'bounded fallback' => [str_repeat('a', 280).'(?=z)', str_repeat('a', 280), str_repeat('a', 280)];
        yield 'deep fallback' => ['(?='.str_repeat('(?:', 12).'n'.str_repeat(')', 12).')ok', 'ok', 'ok'];
        yield 'integer' => ['(?<!a)\\d+', 123, '123'];
    }

    #[DataProvider('requirements')]
    public function testEmittedValue(string $requirement, string|int $value, string $expected, bool $utf8 = false)
    {
        $route = new Route('/news/{id}', [], ['id' => $requirement], ['utf8' => $utf8]);
        foreach (self::generators($route) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('/news/'.$expected, $generator->generate('entry', ['id' => $value]));
                self::assertSame(\PREG_NO_ERROR, preg_last_error());
            }
        }
    }

    public function testHostAndPathUseTheirOwnRequirements()
    {
        $route = new Route('/{name}', [], ['name' => '(?!draft)[a-z]+', 'lang' => '(?<=x)en|fr'], [], '{lang}.example.org');
        foreach (self::generators($route) as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('//en.example.org/draft', $generator->generate('entry', ['name' => 'draft', 'lang' => 'en']));
                try {
                    $generator->generate('entry', ['name' => 'draft', 'lang' => 'french']);
                    self::fail('Expected an invalid host parameter.');
                } catch (InvalidParameterException $e) {
                    self::assertSame('Parameter "lang" for route "entry" must match "(?<=x)en|fr" ("french" given) to generate a corresponding URL.', $e->getMessage());
                }
            }
        }
    }

    public function testLastSegmentIsCheckedFirstAndTheOriginalRuleIsReported()
    {
        $logger = new class extends AbstractLogger {
            public array $entries = [];

            public function log($level, $message, array $context = []): void
            {
                $this->entries[] = [$level, $message, $context];
            }
        };
        $route = new Route('/{first}/{last}', [], ['first' => '\\d+', 'last' => '(?!cat)cat|dog']);
        foreach (self::generators($route, $logger) as $generator) {
            $logger->entries = [];
            $params = ['first' => 'x', 'last' => 'cats'];
            self::assertSame('/42/cat', $generator->generate('entry', ['first' => 42, 'last' => 'cat']));
            try {
                $generator->generate('entry', $params);
                self::fail('Expected an invalid trailing parameter.');
            } catch (InvalidParameterException $e) {
                self::assertSame('Parameter "last" for route "entry" must match "(?!cat)cat|dog" ("cats" given) to generate a corresponding URL.', $e->getMessage());
            }
            $generator->setStrictRequirements(false);
            self::assertSame('', $generator->generate('entry', $params));
            self::assertSame([['error', 'Parameter "{parameter}" for route "{route}" must match "{expected}" ("{given}" given) to generate a corresponding URL.', [
                'parameter' => 'last', 'route' => 'entry', 'expected' => '(?!cat)cat|dog', 'given' => 'cats',
            ]]], $logger->entries);
            $generator->setStrictRequirements(null);
            self::assertSame('/x/cats', $generator->generate('entry', $params));
            $generator->setStrictRequirements(true);
            self::assertSame('/12/dog', $generator->generate('entry', ['first' => 12, 'last' => 'dog']));
            self::assertCount(1, $logger->entries);
        }
    }

    public function testConversionsAndRecoveryAfterInvalidUtf8()
    {
        $value = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                return ++$this->calls % 2 ? 'cat' : 'rendered';
            }
        };
        $route = new Route('/{item}', [], ['item' => '(?!cat)cat'], ['utf8' => true]);
        foreach (self::generators($route) as $generator) {
            $value->calls = 0;
            self::assertSame('/cat', $generator->generate('entry', ['item' => 'cat']));
            self::assertSame('/rendered', $generator->generate('entry', ['item' => $value]));
            self::assertSame(2, $value->calls);
            try {
                $generator->generate('entry', ['item' => "\xff"]);
                self::fail('Expected an invalid UTF-8 parameter.');
            } catch (InvalidParameterException) {
                self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            }
            self::assertSame('/cat', $generator->generate('entry', ['item' => 'cat']));
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
        }
    }
}
