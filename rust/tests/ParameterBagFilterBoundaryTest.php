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
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagFilterBoundaryTest extends TestCase
{
    public function testNestedCallbacksUseTheSelectedBackend()
    {
        $frames = [];
        $bag = new ParameterBag(['key' => ['one' => ['two' => 'a'], 'three' => 'b']]);
        $result = $bag->filterCallback('key', static function ($value) use (&$frames) {
            $frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return strtoupper($value);
        });
        self::assertSame(['one' => ['two' => 'A'], 'three' => 'B'], $result);
        self::assertCount(2, $frames);
        foreach ($frames as $stack) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_parameter_filter', $stack, true));
        }
    }

    #[DataProvider('flags')]
    public function testScalarOptionShortcutsKeepPhpBitwiseRules(mixed $flags, mixed $expected)
    {
        self::assertSame($expected, (new ParameterBag(['key' => '42']))->filter('key', null, \FILTER_VALIDATE_INT, $flags));
    }

    public static function flags(): iterable
    {
        yield [0, 42];
        yield ['0', 42];
        yield [false, 42];
        yield [null, 42];
        yield [\FILTER_FORCE_ARRAY, [42]];
        yield [\FILTER_FORCE_ARRAY | \FILTER_REQUIRE_ARRAY | \FILTER_NULL_ON_FAILURE, null];
    }

    public function testReferencedFlagsAreUpdatedInTheOriginalOrder()
    {
        $flags = \FILTER_REQUIRE_ARRAY;
        $options = ['flags' => &$flags, 'options' => strtoupper(...)];
        $result = (new ParameterBag(['key' => ['a']]))->filter('key', null, \FILTER_CALLBACK, $options);
        self::assertSame(['A'], $result);
        self::assertSame(\FILTER_NULL_ON_FAILURE, $flags);
    }

    public function testInvalidCallbackDoesNotMutateFlags()
    {
        $flags = 0;
        try {
            (new ParameterBag(['key' => 'a']))->filter('key', null, \FILTER_CALLBACK, ['flags' => &$flags, 'options' => 'strtoupper']);
            self::fail('A named callback must be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('A Closure must be passed to "Symfony\\Component\\HttpFoundation\\ParameterBag::filter()" when FILTER_CALLBACK is used, "string" given.', $error->getMessage());
            self::assertSame(0, $flags);
        }
    }

    public function testNestedFailuresKeepExceptionIdentityAndPartialReferences()
    {
        $shared = 'a';
        $exception = new RuntimeException('Filtering failed.');
        $bag = new ParameterBag(['key' => ['first' => &$shared, 'nested' => ['last' => 'fail']]]);
        try {
            $bag->filterCallback('key', static function ($value) use ($exception) {
                if ('fail' === $value) {
                    throw $exception;
                }

                return strtoupper($value);
            });
            self::fail('The nested callback must throw.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
            self::assertSame('A', $shared);
        }
    }

    public function testTypedFlagReferencesKeepTheirCoercion()
    {
        $owner = new class {
            public string $flags = '0';
        };
        $result = (new ParameterBag(['key' => '42']))->filter('key', null, \FILTER_VALIDATE_INT, ['flags' => &$owner->flags]);
        self::assertSame(42, $result);
        self::assertSame((string) \FILTER_NULL_ON_FAILURE, $owner->flags);
    }

    public function testDeepArraysDoNotUseTheNativeCallStack()
    {
        $value = '42';
        for ($depth = 0; $depth < 2000; ++$depth) {
            $value = [$value];
        }
        $result = (new ParameterBag(['key' => $value]))->filter('key', null, \FILTER_VALIDATE_INT);
        for ($depth = 0; $depth < 2000; ++$depth) {
            $result = $result[0];
        }
        self::assertSame(42, $result);
    }

    public function testCallbacksCanReenterTheSameBag()
    {
        $bag = new ParameterBag(['outer' => [['a']], 'inner' => ['b']]);
        $result = $bag->filterCallback('outer', static fn ($value) => $value.$bag->filterCallback('inner', strtoupper(...))[0]);
        self::assertSame([['aB']], $result);
    }
}
