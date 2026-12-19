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
use Symfony\Component\HttpFoundation\HeaderUtils;

final class HeaderMapTest extends TestCase
{
    public function testDuplicateKeysRetainOrderAndLastValue()
    {
        $parts = [['X-Test', 'first'], ['0', 'digit'], ['X-TEST', null], ['00', false], ["A\0\xff", 'binary'], ['0', 'last']];
        $copy = $parts;
        $expected = ['x-test' => true, 0 => 'last', '00' => false, "a\0\xff" => 'binary'];

        self::assertSame($expected, HeaderUtils::combine($parts));
        self::assertSame($copy, $parts);
        self::assertSame([], HeaderUtils::combine([]));
        self::assertSame(['' => true, 42 => 'last', '042' => true], HeaderUtils::combine([[''], ['42', 'first'], ['042'], ['42', 'last']]));
    }

    public function testReferencedAndSparseRowsUseTheCurrentValues()
    {
        $value = null;
        $row = ['Flag', &$value];
        $parts = [1 => &$row, 7 => [0 => 'Other', 2 => 'ignored']];
        $before = HeaderUtils::combine($parts);
        $value = 'after';
        $row[0] = 'Changed';

        self::assertSame(['flag' => true, 'other' => true], $before);
        self::assertSame(['changed' => 'after', 'other' => true], HeaderUtils::combine($parts));
        self::assertSame('after', $value);
    }

    public function testConversionCanReenterWithoutPublishingAPartialResult()
    {
        $key = new class implements Stringable {
            public array $seen = [];

            public function __toString(): string
            {
                $this->seen[] = HeaderUtils::combine([['Flag'], ['Internal', '42']]);

                return 'First';
            }
        };
        $parts = [['First', 'original'], ['Second'], [$key, 'replaced']];
        self::assertSame(['first' => 'replaced', 'second' => true], HeaderUtils::combine($parts));
        self::assertSame([['flag' => true, 'internal' => '42']], $key->seen);
    }

    public function testFailedKeyConversionLeavesTheNextCallUsable()
    {
        $error = new LogicException('Key conversion failed.');
        $key = new class($error) implements Stringable {
            public int $calls = 0;

            public function __construct(private Throwable $error)
            {
            }

            public function __toString(): string
            {
                ++$this->calls;

                throw $this->error;
            }
        };
        try {
            HeaderUtils::combine([['X', 'before'], [$key]]);
            self::fail('The exception must leave the call.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(1, $key->calls);
        self::assertSame(['x' => true], HeaderUtils::combine([['X']]));
    }
}
