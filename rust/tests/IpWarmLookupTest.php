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
use Symfony\Component\HttpFoundation\IpUtils;

final class IpWarmLookupTest extends TestCase
{
    private ReflectionProperty $property;
    private array $previous;

    protected function setUp(): void
    {
        $this->property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $this->previous = $this->property->getValue();
        $this->property->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $this->property->setValue(null, $this->previous);
    }

    public function testReplayMovesOnlyVisitedEntriesAndPreservesSnapshots()
    {
        $request = '10.1.0.1';
        $miss = '192.168.0.0/16';
        $hit = '10.0.0.0/8';
        $other = '172.16.0.0/12';
        $a = $request.'-'.$miss.'-v4';
        $b = $request.'-'.$hit.'-v4';
        $c = $request.'-'.$other.'-v4';
        self::assertTrue(IpUtils::checkIp($request, $hit));
        self::assertFalse(IpUtils::checkIp($request, [$miss, $other]));
        $snapshot = $this->property->getValue();
        self::assertTrue(IpUtils::checkIp($request, ['miss' => $miss, 7 => $miss, 'hit' => $hit, new stdClass()]));
        self::assertSame([$c => false, $a => false, $b => true], $this->property->getValue());
        self::assertSame([$b => true, $a => false, $c => false], $snapshot);
        self::assertFalse(IpUtils::checkIp($request, $other));
        self::assertSame([$a => false, $b => true, $c => false], $this->property->getValue());
    }

    public function testPartialHitAllowsAConversionToChangeTheFollowingRange()
    {
        $request = '10.0.0.1';
        $later = 'invalid';
        $change = new class($later) implements Stringable {
            public int $calls = 0;

            public function __construct(public string &$range)
            {
            }

            public function __toString(): string
            {
                ++$this->calls;
                $this->range = '10.0.0.0/8';

                return '127.0.0.0/8';
            }
        };
        self::assertFalse(IpUtils::checkIp($request, '192.168.0.0/16'));
        self::assertTrue(IpUtils::checkIp($request, ['192.168.0.0/16', $change, &$later]));
        self::assertSame(1, $change->calls);
        self::assertSame([
            '10.0.0.1-192.168.0.0/16-v4' => false,
            '10.0.0.1-127.0.0.0/8-v4' => false,
            '10.0.0.1-10.0.0.0/8-v4' => true,
        ], $this->property->getValue());
    }

    public function testBinaryKeysAndReferencedHitsPreservePhpValueSemantics()
    {
        $request = "host\0\xff";
        $range = "subnet\0";
        $key = $request.'-'.$range.'-v4';
        $this->property->setValue(null, [$key => true, 'other' => false]);
        self::assertTrue(IpUtils::checkIp($request, $range));
        self::assertSame(['other' => false, $key => true], $this->property->getValue());
        $value = false;
        $this->property->setValue(null, [$key => &$value, 'other' => true]);
        self::assertFalse(IpUtils::checkIp($request, $range));
        $value = true;
        self::assertSame(['other' => true, $key => false], $this->property->getValue());
    }
}
