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

final class IpPolicyBoundaryTest extends TestCase
{
    private array $cache;

    protected function setUp(): void
    {
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $this->cache = $property->getValue();
        $property->setValue(null, []);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(IpUtils::class, 'checkedIps'))->setValue(null, $this->cache);
    }

    #[DataProvider('provideMasks')]
    public function testMaskSpellingKeepsProtocolSpecificZeroRules(string $mask, bool $v4, bool $v6)
    {
        self::assertSame($v4, IpUtils::checkIp4('1.2.3.4', '2.3.4.5/'.$mask));
        self::assertSame($v6, IpUtils::checkIp6('::1', '::2/'.$mask));
    }

    public static function provideMasks(): array
    {
        return [['0', true, true], ['00', true, false], ['000', true, false], ['00001', true, true], ['00032', false, true], [str_repeat('0', 100).'64', false, true], ['127', false, false], ['128', false, false], [str_repeat('9', 100), false, false], ['', false, false], ['+1', false, false], ['1e1', false, false], [' 1', false, false], ["1\0", false, false], ['1/1', false, false]];
    }

    public function testMappedFallbackCoercesTheOriginalValueAtEachCall()
    {
        $range = new class implements Stringable {
            public array $calls = [];

            public function __toString(): string
            {
                $this->calls[] = in_array('symfony_rust_ip_check', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                return match (count($this->calls)) {
                    1 => 'not-a-subnet', 2 => '10.0.0.0/8', default => '10.0.0.0/8',
                };
            }
        };
        self::assertTrue(IpUtils::checkIp('::ffff:10.2.3.4', [$range]));
        self::assertSame(array_fill(0, 3, extension_loaded('symfony_rust')), $range->calls);
    }

    public function testTraversalSeesChangesToLaterReferencesAndStopsBeforeBadEntries()
    {
        $later = 'invalid';
        $first = new class($later) implements Stringable {
            public function __construct(public string &$later)
            {
            }

            public function __toString(): string
            {
                $this->later = '10.0.0.0/8';

                return 'invalid';
            }
        };
        self::assertTrue(IpUtils::checkIp('10.2.3.4', [$first, &$later, new stdClass()]));
    }

    public function testInvalidEntryKeepsTheTypedPhpCall()
    {
        try {
            IpUtils::checkIp('1.2.3.4', [[]]);
            self::fail('The subnet argument must be a string.');
        } catch (TypeError $error) {
            self::assertStringContainsString('IpUtils::checkIp4(): Argument #2 ($ip) must be of type string, array given', $error->getMessage());
        }
    }

    public function testSelfBindingKeepsOriginalChecksAndRanges()
    {
        $class = new class extends IpUtils {
            public const PRIVATE_SUBNETS = [];

            public function __construct()
            {
            }

            public static function checkIp4(string $requestIp, string $ip): bool
            {
                throw new LogicException('Subclass check must not run.');
            }

            public static function checkIp6(string $requestIp, string $ip): bool
            {
                throw new LogicException('Subclass check must not run.');
            }
        };
        self::assertTrue($class::checkIp('10.2.3.4', '10.0.0.0/8'));
        self::assertTrue($class::isPrivateIp('127.0.0.1'));
    }

    public function testInvalidPrivateAddressKeepsExactBytesAndNativePath()
    {
        try {
            IpUtils::isPrivateIp("bad\0\xff");
            self::fail('An invalid IP must be rejected.');
        } catch (ValueError $error) {
            self::assertSame("\"bad\0\xff\" is not a valid IP address.", $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_ip_private', array_column($error->getTrace(), 'function'), true));
        }
    }

    #[DataProvider('provideEmbedded')]
    public function testEmbeddedHostsKeepPrefixSpecificRules(string $value, ?string $expected)
    {
        self::assertSame($expected, (new ReflectionMethod(IpUtils::class, 'getEmbeddedIp4'))->invoke(null, $value));
    }

    public static function provideEmbedded(): array
    {
        return [['1.2.3.4', null], ['bad::', null], ['::8.8.8.8', null], ['::FFFF:808:808', '8.8.8.8'], ['64:ff9b::808:808', '8.8.8.8'], ['64:ff9b:1::808:808', null], ['2002:808:808::1', '8.8.8.8'], ['2001:0:4136:e378:8000:63bf:f7f7:f7f7', '8.8.8.8'], ['2001:db8::1', null]];
    }
}
