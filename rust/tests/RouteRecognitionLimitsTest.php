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
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Expressions that the native matcher must leave to PCRE, and PHP code that runs during a match.
 */
final class RouteRecognitionLimitsTest extends TestCase
{
    /**
     * Each "(*:N)" of the expressions becomes the name that the dumper would write, with a route for these methods.
     */
    private static function table(array $expressions, ?array $methods = null): array
    {
        $list = $routes = [];
        $offset = 0;
        foreach ($expressions as $expression) {
            $names = [];
            while (false !== $position = strpos($expression, '(*:N)')) {
                $names[] = $name = $offset + $position + 2;
                $expression = substr_replace($expression, (string) $name, $position + 3, 1);
                $routes[$name] = [[['_route' => 'r'.\count($routes)], ['a', 'b'], $methods, null, false, true, null]];
            }
            if ($names) {
                $routes[end($names)][] = [null, null, null, null, false, false, 0];
            }
            $list[$offset] = $expression;
            $offset += \strlen($expression);
        }

        return [false, [], $list, $routes, null];
    }

    /**
     * @return array{array|class-string<Throwable>|string, list<string>}
     */
    private static function match(CompiledUrlMatcher $matcher, string $path, ?Closure $handler = null): array
    {
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings, $handler) {
            $warnings[] = preg_replace('/ at offset \d+$/', '', $message);
            $handler && $handler();

            return true;
        });
        try {
            return [$matcher->match($path), $warnings];
        } catch (MethodNotAllowedException $e) {
            return [implode(',', $e->getAllowedMethods()), $warnings];
        } catch (Throwable $e) {
            return [$e::class, $warnings];
        } finally {
            restore_error_handler();
        }
    }

    public static function expressions(): iterable
    {
        yield 'reference without the case' => ['{^(?|/(a)\1(*:N))$}sDi', '/aA', ['_route' => 'r0', 'a' => 'a']];
        yield 'reference in a part without the case' => ['{^(?|/(?i:(a)\1)(*:N))$}sD', '/aA', ['_route' => 'r0', 'a' => 'a']];
        yield 'reference with the case' => ['{^(?|/(a)\1(*:N))$}sD', '/aA', ResourceNotFoundException::class];
        yield 'open first branch' => ['{^/\d{2}a(*:N)|/\d{2}b$}sD', '/12azz', ['_route' => 'r0']];
        yield 'large number' => ['{^(?|/(\d{1,65535})(*:N))$}sD', '/12', ['_route' => 'r0', 'a' => '12']];
        yield 'number too large' => ['{^(?|/(\d{1,65536})(*:N))$}sD', '/12', ResourceNotFoundException::class, ['preg_match(): Compilation failed: number too big in {} quantifier']];
        yield 'invalid UTF-8' => ["{^(?|/(a|\xff)(*:N))$}sDu", '/a', ResourceNotFoundException::class, ['preg_match(): Compilation failed: UTF-8 error: illegal byte (0xfe or 0xff)']];
    }

    #[DataProvider('expressions')]
    public function testExpressionsHaveTheMeaningOfPcre(string $expression, string $path, array|string $expected, array $warnings = [])
    {
        $matcher = new CompiledUrlMatcher(self::table([$expression]), new RequestContext());

        self::assertSame([$expected, $warnings], self::match($matcher, $path));
        self::assertSame([$expected, $warnings], self::match($matcher, $path));
    }

    public function testRoutesCanBeRefusedInAnyOrder()
    {
        // The second route comes first here, and PHP then damages the expression: it replaces the text before ":".
        $matcher = new CompiledUrlMatcher(self::table(['{^(?|/(\w*)(?|(\d)(*:N)|(*:N))|/z(*:N))$}sD'], ['POST' => 0]), new RequestContext());

        $warnings = ['preg_match(): Compilation failed: unmatched closing parenthesis'];

        self::assertSame(['POST', $warnings], self::match($matcher, '/11'));
    }

    public function testAWarningIsNotRepeated()
    {
        $table = self::table(['{^(?|/[0-9)$}sD', '{^(?|/ok/([^/]++)(*:N))$}sD'], ['GET' => 0]);
        $warnings = ['preg_match(): Compilation failed: missing terminating ] for character class'];

        foreach (['GET' => ['_route' => 'r0', 'a' => '1'], 'POST' => 'GET', '123' => 'GET'] as $method => $expected) {
            self::assertSame([$expected, $warnings], self::match(new CompiledUrlMatcher($table, new RequestContext('', $method)), '/ok/1'));
        }
    }

    public function testTheHandlerOfAWarningCanReplaceTheContext()
    {
        $table = self::table(['{^(?|/[0-9)$}sD', '{^(?|/ok/([^/]++)(*:N))$}sD'], ['GET' => 0]);
        for ($i = 0; $i < 20; ++$i) {
            $matcher = new CompiledUrlMatcher($table, new RequestContext('', substr("GET$i", 0, 3), str_repeat('h', 20 + $i)));
            $kept = [];
            [$result] = self::match($matcher, '/ok/1', static function () use ($matcher, &$kept, $i) {
                $matcher->setContext(new RequestContext('', 'POST'));
                for ($j = 0; $j < 50; ++$j) {
                    $kept[] = str_repeat('x', $j).$i;
                }
            });

            self::assertSame(['_route' => 'r0', 'a' => '1'], $result);
        }
    }

    public function testAnOverriddenSetSchemeIsCalledWithoutAnyRedirection()
    {
        $collection = new RouteCollection();
        $collection->add('fixed', new Route('/fixed', schemes: ['https'], methods: ['POST']));
        $collection->add('dynamic', new Route('/dynamic/{id}', schemes: ['https'], methods: ['POST']));
        $context = new class extends RequestContext {
            public array $schemes = [];

            public function setScheme(string $scheme): static
            {
                $this->schemes[] = $scheme;

                return parent::setScheme($scheme);
            }
        };
        $matcher = new class((new CompiledUrlMatcherDumper($collection))->getCompiledRoutes(), $context) extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface {
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return [];
            }
        };

        foreach (['/fixed', '/dynamic/1'] as $path) {
            $context->schemes = [];
            self::assertSame([ResourceNotFoundException::class, []], self::match($matcher, $path));
            self::assertSame(['https', 'http'], $context->schemes);
        }
    }
}
