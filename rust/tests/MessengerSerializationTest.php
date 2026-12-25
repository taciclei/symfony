<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\RustTests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;

class MessengerSerializationTest extends TestCase
{
    public function testMessagesAndStamps()
    {
        $serializer = new Serializer();
        $message = new Order(7, new \DateTimeImmutable('2026-01-02T03:04:05Z'), new Line('A-1', 2));

        for ($i = 0; $i < 3; ++$i) {
            $encoded = $serializer->encode(new Envelope($message, [new BusNameStamp('bus'), new DelayStamp(5)]));
            self::assertSame('{"id":7,"date":"2026-01-02T03:04:05+00:00","line":{"sku":"A-1","quantity":2}}', $encoded['body']);
            self::assertSame('[{"busName":"bus"}]', $encoded['headers']['X-Message-Stamp-'.BusNameStamp::class]);

            $envelope = $serializer->decode($encoded);
            self::assertEquals($message, $envelope->getMessage());
            self::assertEquals(new DelayStamp(5), $envelope->last(DelayStamp::class));
        }
    }

    public function testTheNormalizersOfMessengerAreStillUsed()
    {
        $serializer = new Serializer();
        $message = new Line('A-1', 2);
        $details = new ErrorDetailsStamp(\LogicException::class, 5, 'message', FlattenException::createFromThrowable(new \LogicException('message', 5)));

        for ($i = 0; $i < 3; ++$i) {
            $envelope = $serializer->decode($serializer->encode(new Envelope($message, [new ChainStamp(new Envelope(new Line('B-2', 1))), $details])));
            $next = $envelope->last(ChainStamp::class)->getMessages()[0];
            self::assertEquals(new Line('B-2', 1), $next instanceof Envelope ? $next->getMessage() : $next);
            $error = $envelope->last(ErrorDetailsStamp::class)->getFlattenException();
            self::assertSame(['message', 5, \LogicException::class], [$error->getMessage(), $error->getCode(), $error->getClass()]);
        }
    }
}

class Line
{
    public function __construct(public string $sku, public int $quantity)
    {
    }
}

class Order
{
    public function __construct(public int $id, public \DateTimeImmutable $date, public ?Line $line = null)
    {
    }
}
