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
use Symfony\Component\HttpFoundation\ServerEvent;

final class ServerEventBoundaryTest extends TestCase
{
    #[DataProvider('provideFields')]
    public function testFramingPreservesBytesAndPhpTruthiness(string|array $data, ?string $type, ?int $retry, ?string $id, ?string $comment, array $expected)
    {
        self::assertSame($expected, iterator_to_array((new ServerEvent($data, $type, $retry, $id, $comment))->getIterator()));
    }

    public static function provideFields(): array
    {
        return [
            ['', '0', 0, '0', '0', ['', "\n"]],
            ['0', '', -1, '', '', ['', "data: 0\n", "\n"]],
            [[], null, null, null, null, ['', "\n"]],
            [[false, 0, ''], null, null, null, null, ['', "data: \n", "data: 0\n", "data: \n", "\n"]],
            ["a\r\nb\rc\nd\n", "n\ra\nme\xff", \PHP_INT_MAX, "i\rd\0\n", "\ncomment\r\n", [": \n: comment\n: \nid: id\0\nretry: ".\PHP_INT_MAX."\nevent: name\xff\n", "data: a\ndata: b\ndata: c\ndata: d\ndata: \n", "\n"]],
        ];
    }

    public function testGeneratorDefersReadsAndKeepsPublicSuspensionBehavior()
    {
        $event = new ServerEvent('before', 'before', 1, 'before', 'before');
        $iterator = $event->getIterator();
        self::assertInstanceOf(Generator::class, $iterator);
        $event->setComment('comment')->setId('id')->setType('type')->setRetry(2);
        self::assertSame(0, $iterator->key());
        self::assertSame(": comment\nid: id\nretry: 2\nevent: type\n", $iterator->current());
        $event->setData(['first', 'second'])->setType('ignored');
        self::assertSame("data: first\n", $iterator->send('ignored'));
        self::assertSame(1, $iterator->key());
        $event->setData('replacement');
        $iterator->next();
        self::assertSame("data: second\n", $iterator->current());
        $iterator->next();
        self::assertSame("\n", $iterator->current());
        $iterator->next();
        self::assertFalse($iterator->valid());
        self::assertNull($iterator->getReturn());
    }

    public function testThrowIntoSuspendedGeneratorClosesWithoutReadingData()
    {
        $event = new ServerEvent(new class implements IteratorAggregate {
            public function getIterator(): Traversable
            {
                throw new LogicException('Must remain lazy.');
            }
        });
        $iterator = $event->getIterator();
        self::assertSame('', $iterator->current());
        $error = new RuntimeException('Stop.');
        try {
            $iterator->throw($error);
            self::fail('The injected exception must propagate.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertFalse($iterator->valid());
    }

    public function testConfiguredPcreFailureKeepsOriginalErrorAndNativeHeadPath()
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '0');
        try {
            try {
                (new ServerEvent('data', null, null, null, "a\nb"))->getIterator()->current();
                self::fail('The original split must fail.');
            } catch (TypeError $error) {
                self::assertStringContainsString('implode()', $error->getMessage());
                self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_sse_head', array_column($error->getTrace(), 'function'), true));
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }
}
