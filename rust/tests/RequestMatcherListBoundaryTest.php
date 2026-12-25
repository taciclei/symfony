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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IpsRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\QueryParameterRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\SchemeRequestMatcher;

final class MatcherListValue implements Stringable
{
    public function __construct(private string $value, private Closure $observe)
    {
    }

    public function __toString(): string
    {
        ($this->observe)(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return $this->value;
    }
}

final class RequestMatcherListBoundaryTest extends TestCase
{
    public static function provideRules(): iterable
    {
        foreach ([MethodRequestMatcher::class => 'methods', SchemeRequestMatcher::class => 'schemes', HeaderRequestMatcher::class => 'headers', QueryParameterRequestMatcher::class => 'parameters', IpsRequestMatcher::class => 'ips'] as $class => $field) {
            yield $field.' empty' => [$class, $field, [], []];
            yield $field.' empty token' => [$class, $field, '', ['']];
            yield $field.' separators' => [$class, $field, [" \t0 ,\r\n1,,", "0,\v\f2 "], [" \t0", '1', '', '', '0', '2 ']];
            yield $field.' sparse' => [$class, $field, [5 => '3, 5', 'name' => '0', -1 => '3'], ['3', '5', '0', '3']];
            yield $field.' scalar coercion' => [$class, $field, [true, false, 12, 1.5], ['1', '', '12', '1.5']];
        }
        yield 'GET implies HEAD once' => [MethodRequestMatcher::class, 'methods', ['get,POST', 'GeT'], ['GET', 'POST', 'GET', 'HEAD']];
        yield 'already contains HEAD' => [MethodRequestMatcher::class, 'methods', ['hEaD,get', 'head'], ['HEAD', 'GET', 'HEAD']];
        yield 'HEAD does not imply GET' => [MethodRequestMatcher::class, 'methods', 'head', ['HEAD']];
        yield 'spaces at edges survive' => [MethodRequestMatcher::class, 'methods', ' get,post ', [' GET', 'POST ']];
        yield 'method bytes' => [MethodRequestMatcher::class, 'methods', "p\0t,\xFFab", ["P\0T", "\xFFAB"]];
        yield 'scheme bytes' => [SchemeRequestMatcher::class, 'schemes', "H\0P, \xFFAB", ["h\0p", "\xFFab"]];
        yield 'header case' => [HeaderRequestMatcher::class, 'headers', 'X-Id, x-ID', ['X-Id', 'x-ID']];
        yield 'query bytes' => [QueryParameterRequestMatcher::class, 'parameters', "X\0Key,\xFF,01", ["X\0Key", "\xFF", '01']];
        yield 'networks' => [IpsRequestMatcher::class, 'ips', ['192.0.2.0/24, ::1', 'FE80::/10'], ['192.0.2.0/24', '::1', 'FE80::/10']];
    }

    #[DataProvider('provideRules')]
    public function testNormalizedRules(string $class, string $field, array|string $input, array $expected)
    {
        $matcher = new $class($input);
        self::assertSame($expected, (new ReflectionProperty($class, $field))->getValue($matcher));
    }

    public static function provideConversions(): iterable
    {
        yield 'method' => [MethodRequestMatcher::class, 'methods', ['GET', 'POST', 'HEAD']];
        yield 'scheme' => [SchemeRequestMatcher::class, 'schemes', ['get', 'post']];
        yield 'header' => [HeaderRequestMatcher::class, 'headers', ['Get', 'Post']];
        yield 'query' => [QueryParameterRequestMatcher::class, 'parameters', ['Get', 'Post']];
        yield 'ip' => [IpsRequestMatcher::class, 'ips', ['Get', 'Post']];
    }

    #[DataProvider('provideConversions')]
    public function testLaterReferencesAreReadAfterConversion(string $class, string $field, array $expected)
    {
        $next = 'ignored';
        $routes = [];
        $value = new MatcherListValue('Get', static function ($frames) use (&$routes, &$next) {
            $next = 'Post';
            $routes[] = in_array('symfony_rust_matcher_list', $frames, true);
        });
        $weak = WeakReference::create($value);
        $matcher = new $class([$value, &$next]);
        unset($value);
        self::assertSame([extension_loaded('symfony_rust') && 'methods' !== $field], $routes);
        self::assertSame($expected, (new ReflectionProperty($class, $field))->getValue($matcher));
        self::assertNull($weak->get());
    }

    #[DataProvider('provideConversions')]
    public function testFailedReconstructionKeepsPreviousRules(string $class, string $field, array $expected)
    {
        $matcher = new $class(['Get', 'Post']);
        $value = new MatcherListValue('unused', static fn () => throw new LogicException('conversion failed'));
        $weak = WeakReference::create($value);
        try {
            $matcher->__construct(['new', $value]);
            self::fail('Expected string conversion to throw.');
        } catch (LogicException $error) {
            self::assertSame('conversion failed', $error->getMessage());
        }
        unset($value, $error);
        self::assertSame($expected, (new ReflectionProperty($class, $field))->getValue($matcher));
        self::assertNull($weak->get());
    }

    public function testSingleStringUsesTheTypedSplitterOnce()
    {
        $calls = [];
        $split = static function (array $prefix, string $value) use (&$calls) {
            $calls[] = [$prefix, $value];

            return ['named' => $value, 'duplicate' => $value];
        };
        if (extension_loaded('symfony_rust')) {
            $state = ["gEt,\0\xFF", $split];
            $native = null;
            $result = symfony_rust_matcher_list([&$state, &$native, 1]);
        } else {
            $result = array_reduce(array_map('strtoupper', ["gEt,\0\xFF"]), $split, []);
        }
        self::assertSame([[[], "GET,\0\xFF"]], $calls);
        self::assertSame(['named' => "GET,\0\xFF", 'duplicate' => "GET,\0\xFF"], $result);
    }

    public function testChunkAssemblyDoesNotCopyEarlierPrefixes()
    {
        $prefixes = [];
        $split = static function (array $prefix, string $value) use (&$prefixes) {
            $prefixes[] = $prefix;

            return array_merge($prefix, explode(',', $value));
        };
        $values = ['Get,POST', 'Put', 'Get,,PATCH'];
        if (extension_loaded('symfony_rust')) {
            $state = [$values, $split];
            $native = null;
            $result = symfony_rust_matcher_list([&$state, &$native, 1]);
        } else {
            $result = array_reduce(array_map('strtoupper', $values), $split, []);
        }
        self::assertSame(['GET', 'POST', 'PUT', 'GET', '', 'PATCH'], $result);
        self::assertSame(extension_loaded('symfony_rust') ? [[], [], []] : [[], ['GET', 'POST'], ['GET', 'POST', 'PUT']], $prefixes);
    }

    public static function provideHeadRules(): iterable
    {
        yield 'strict GET' => [[true, 1, 'get'], false];
        yield 'strict HEAD' => [['GET', true, 'head'], true];
        yield 'early HEAD' => [['HEAD', 'GET'], false];
        yield 'late HEAD' => [['GET', 'other', 'HEAD'], false];
        yield 'duplicate GET' => [['GET', 'GET'], true];
        yield 'binary' => [["GET\0", "\xFFHEAD"], false];
    }

    #[DataProvider('provideHeadRules')]
    public function testHeadDecisionOnOrdinaryArrays(array $methods, bool $expected)
    {
        $decision = extension_loaded('symfony_rust') ? symfony_rust_matcher_head([&$methods]) : in_array('GET', $methods, true) && !in_array('HEAD', $methods, true);
        self::assertSame($expected, $decision);
    }

    public function testHeadExpansionAfterReconstruction()
    {
        $matcher = new MethodRequestMatcher('post');
        $request = Request::create('/', 'HEAD');
        self::assertFalse($matcher->matches($request));
        $matcher->__construct('get');
        self::assertTrue($matcher->matches($request));
        $matcher->__construct(['put,patch']);
        self::assertFalse($matcher->matches($request));
    }
}
