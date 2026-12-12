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

final class IpAnonymizeBoundaryTest extends TestCase
{
    #[DataProvider('provideAddresses')]
    public function testAnonymizationKeepsWrappingScopeAndEmbeddedFamilies(string $address, int $v4, int $v6, string $expected)
    {
        self::assertSame($expected, IpUtils::anonymize($address, $v4, $v6));
    }

    public static function provideAddresses(): array
    {
        return [['[1.2.3.4]', 1, 8, '[1.2.3.0]'], ['1.2.3.4%eth0', 1, 8, '1.2.3.0'], ['[fe80::abcd%eth0]', 1, 0, '[fe80::abcd]'], ['::%zone', 1, 8, '::'], ['::1', 0, 16, '::1'], ['::1', 4, 0, '::'], ['::ffff:1.2.3.4', 0, 16, '::ffff:1.2.3.4'], ['::ffff:1.2.3.4', 4, 0, '::ffff:0.0.0.0'], ['::1:0:1', 4, 0, '::1:0:1'], ['255.255.255.255', 1, 16, '255.255.255.0'], ['2001:db8:1122:3344:5566:7788:99aa:bbcc', 4, 3, '2001:db8:1122:3344:5566:7788:9900:0']];
    }

    #[DataProvider('provideInvalid')]
    public function testInvalidAddressesRetainThePhpOperatorError(string $address)
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Unsupported operand types: bool & string');
        IpUtils::anonymize($address);
    }

    public static function provideInvalid(): array
    {
        return [['bad'], [''], ['[]'], ['[[::1]]'], ['::1/0']];
    }

    public function testNullByteKeepsTheAddressCodecError()
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('inet_pton(): Argument #1 ($ip) must not contain any null bytes');
        IpUtils::anonymize("::1\0");
    }

    public function testNegativeLimitWinsBeforeUpperLimitsAndAddressParsing()
    {
        try {
            IpUtils::anonymize('bad', 5, \PHP_INT_MIN);
            self::fail('Negative limits must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Cannot anonymize less than 0 bytes.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_ip_anonymize', array_column($error->getTrace(), 'function'), true));
        }
    }
}
