<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class ParameterEscapingTest extends TestCase
{
    public function testSinglePassPreservesBinaryBytesAndOddRuns()
    {
        $bag = new ParameterBag();
        foreach ([0, 1, 6, 7, 8, 14, 15, 29, 30, 31, 32, 47, 64, 4096] as $offset) {
            $prefix = str_repeat("\xff", $offset);
            $input = $prefix."%%\0%%%/%%%%%/a%";
            self::assertSame($prefix."%\0%%/%%%/a%", $bag->unescapeValue(value: $input));
            self::assertSame($prefix."%%%%\0%%%%%%/%%%%%%%%%%/a%%", $bag->escapeValue(value: $input));
            self::assertSame($input, $bag->unescapeValue($bag->escapeValue($input)));
        }
    }

    public function testArrayValuesAreRebuiltWithoutReferencesOrOldCursor()
    {
        $bag = new ParameterBag();
        $text = '%id%';
        $object = new stdClass();
        $nested = [-3 => &$text, 'raw%' => $object, '00' => false];
        $values = ["%key%\0" => &$nested, 4 => &$text, 7 => null, 15 => 'removed'];
        unset($values[15]);
        next($values);
        foreach (['escapeValue' => '%%id%%', 'unescapeValue' => '%id%'] as $method => $expected) {
            $copy = $bag->$method($values);
            self::assertSame(["%key%\0" => [-3 => $expected, 'raw%' => $object, '00' => false], 4 => $expected, 7 => null], $copy);
            self::assertSame("%key%\0", key($copy));
            self::assertSame(4, key($values));
            self::assertNull(ReflectionReference::fromArrayElement($copy, 4));
            self::assertNull(ReflectionReference::fromArrayElement($copy["%key%\0"], -3));
            $copy[] = 'added';
            self::assertSame(8, array_key_last($copy));
            $copy["%key%\0"][-3] = 'changed';
            self::assertSame('%id%', $text);
        }
    }

    public function testInheritedMethodsKeepEnvironmentAndFrozenValues()
    {
        foreach ([new FrozenParameterBag(), new EnvPlaceholderParameterBag()] as $bag) {
            $stream = fopen('php://memory', 'r+');
            try {
                $values = ['%env%' => ['%%app%%', [1, null, $stream, new stdClass()]]];
                $escaped = $bag->escapeValue($values);
                self::assertSame('%%%%app%%%%', $escaped['%env%'][0]);
                self::assertSame($values, $bag->unescapeValue($escaped));
            } finally {
                fclose($stream);
            }
        }
    }

    public function testRecursionCallsTheOverrideAtEveryLevel()
    {
        $bag = new class extends ParameterBag {
            public function escapeValue(mixed $value): mixed
            {
                return is_string($value) ? '['.parent::escapeValue($value).']' : parent::escapeValue($value);
            }

            public function unescapeValue(mixed $value): mixed
            {
                return is_string($value) ? '('.parent::unescapeValue($value).')' : parent::unescapeValue($value);
            }
        };
        $input = ['a%' => ['a%%', ['b%']], 15 => '%%%'];
        self::assertSame(['a%' => ['[a%%%%]', ['[b%%]']], 15 => '[%%%%%%]'], $bag->escapeValue($input));
        self::assertSame(['a%' => ['(a%)', ['(b%)']], 15 => '(%%)'], $bag->unescapeValue($input));
    }

    public function testDeepValuesAndSharedObjectsRemainCollectible()
    {
        $bag = new ParameterBag();
        $object = new stdClass();
        $object->self = $object;
        $weak = WeakReference::create($object);
        $input = ['x%%', $object];
        for ($i = 0; $i < 96; ++$i) {
            $input = ['%' => $input];
        }
        $copy = $bag->escapeValue($input);
        self::assertSame($input, $bag->unescapeValue($copy));
        unset($object, $input);
        gc_collect_cycles();
        self::assertNotNull($weak->get());
        unset($copy);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
