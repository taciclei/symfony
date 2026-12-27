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
use Symfony\Component\HttpFoundation\IpUtils;

final class IpMatchTest extends TestCase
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

    /**
     * @param array<string, bool> $decisions
     */
    #[DataProvider('addresses')]
    public function testDecisionsStopAtTheFirstMatchAndFillTheCacheInOrder(string $request, string|array $ranges, bool $expected, array $decisions)
    {
        self::assertSame($expected, IpUtils::checkIp($request, $ranges));
        self::assertSame($decisions, $this->property->getValue());
        self::assertSame($expected, IpUtils::checkIp($request, $ranges));
        self::assertSame($decisions, $this->property->getValue());
    }

    public static function addresses(): iterable
    {
        yield ['10.1.2.3', ['192.168.0.0/16', '10.0.0.0/8', '::1'], true, ['10.1.2.3-192.168.0.0/16-v4' => false, '10.1.2.3-10.0.0.0/8-v4' => true]];
        yield ['10.1.2.3', ['::1/128', 'localhost', '', '10.1.2.3/33', '1.2.3.4/0'], true, ['10.1.2.3-::1/128-v4' => false, '10.1.2.3-localhost-v4' => false, '10.1.2.3--v4' => false, '10.1.2.3-10.1.2.3/33-v4' => false, '10.1.2.3-1.2.3.4/0-v4' => true]];
        yield ['::ffff:10.1.2.3', ['fc00::/7', '10.0.0.0/8'], true, ['::ffff:10.1.2.3-fc00::/7-v6' => false, '::ffff:10.1.2.3-10.0.0.0/8-v6' => false, '10.1.2.3-10.0.0.0/8-v4' => true]];
        yield ['2001:DB8::1', ['2001:db8::/127', '::/0'], true, ['2001:DB8::1-2001:db8::/127-v6' => true]];
        yield ['2001:db8::2', '2001:db8::/127', false, ['2001:db8::2-2001:db8::/127-v6' => false]];
        yield ['example.com', ['0.0.0.0/0', '10.0.0.1'], false, ['example.com-0.0.0.0/0-v4' => false, 'example.com-10.0.0.1-v4' => false]];
        yield ["10.0.0.1\0", '10.0.0.1', false, ["10.0.0.1\0-10.0.0.1-v4" => false]];
        yield ['10.0.0.1', [], false, []];
    }

    public function testAnUnusualRangeRepeatsTheWholeCallInPhp()
    {
        self::assertTrue(IpUtils::checkIp('10.0.0.1', '10.0.0.0/8'));
        self::assertFalse(IpUtils::checkIp('10.0.0.1', ['10.0.0.2', '10.0.0.256/8', 'last']));
        self::assertSame(['10.0.0.1-10.0.0.0/8-v4', '10.0.0.1-10.0.0.2-v4', '10.0.0.1-10.0.0.256/8-v4', '10.0.0.1-last-v4'], array_keys($this->property->getValue()));
        $this->expectException(TypeError::class);
        IpUtils::checkIp('10.0.0.1', ['10.0.0.2', []]);
    }

    public function testTheCacheIsPrunedAtTheSameDecision()
    {
        $this->property->setValue(null, array_fill_keys(array_map(static fn (int $i): string => 'k'.$i, range(1, 998)), true));
        IpUtils::checkIp('10.0.0.1', ['10.0.0.2', '10.0.0.3', '10.0.0.4']);
        self::assertCount(1001, $this->property->getValue());
        IpUtils::checkIp('10.0.0.1', ['10.0.0.5', '10.0.0.6']);
        self::assertCount(503, $this->property->getValue());
        self::assertSame('k501', array_key_first($this->property->getValue()));
        self::assertSame('10.0.0.1-10.0.0.6-v4', array_key_last($this->property->getValue()));
    }
}
