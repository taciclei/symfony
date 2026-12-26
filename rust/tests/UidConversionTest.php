<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Uid\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Exception\InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class UidConversionTest extends TestCase
{
    #[DataProvider('provideIdentifiers')]
    public function testFormats(string $rfc, string $base58, string $base32)
    {
        $binary = hex2bin(str_replace('-', '', $rfc));
        foreach ([Uuid::class, Ulid::class] as $class) {
            foreach ([$rfc, strtoupper($rfc), $base58, $base32, strtolower($base32), $binary] as $value) {
                $uid = $class::fromString($value);
                self::assertSame([$rfc, $base58, $base32, $binary], [$uid->toRfc4122(), $uid->toBase58(), $uid->toBase32(), $uid->toBinary()]);
            }
        }
    }

    public static function provideIdentifiers(): iterable
    {
        yield 'version 7' => ['01890a5d-ac96-774b-bcce-b302099a8057', '1BzmjTFLHWXwiSK4y3H5iW', '01H455VB4PEX5VSKNK084SN02Q'];
        yield 'version 4' => ['f0f0f0f0-1234-4abc-8def-000000000001', 'WkeDnaEpopw5NTLWaWaf2Q', '7GY3RF04HM9AY8VVR000000001'];
        yield 'nil' => ['00000000-0000-0000-0000-000000000000', '1111111111111111111111', '00000000000000000000000000'];
        yield 'max' => ['ffffffff-ffff-ffff-ffff-ffffffffffff', 'YcVfxkQb6JRzqk5kF2tNLv', '7ZZZZZZZZZZZZZZZZZZZZZZZZZ'];
    }

    #[DataProvider('provideInvalidIdentifiers')]
    public function testInvalidIdentifiers(string $value)
    {
        foreach ([Uuid::class, Ulid::class] as $class) {
            self::assertFalse($class::isValid($value, $class::FORMAT_ALL));
            try {
                $class::fromString($value);
                self::fail('The identifier is not valid.');
            } catch (InvalidArgumentException $e) {
                self::assertStringStartsWith('Invalid U', $e->getMessage());
            }
        }
    }

    public static function provideInvalidIdentifiers(): iterable
    {
        yield 'base 58, too large' => ['zzzzzzzzzzzzzzzzzzzzzz'];
        yield 'base 58, one too large' => ['YcVfxkQb6JRzqk5kF2tNLw'];
        yield 'base 58, wrong digit' => ['11111111111111111111l1'];
        yield 'base 32, too large' => ['80000000000000000000000000'];
        yield 'base 32, wrong digit' => ['0000000000000000000000000U'];
        yield 'wrong hexadecimal digit' => ['01890a5d-ac96-774b-bcce-b302099a805g'];
        yield 'wrong dash' => ['01890a5d-ac96-774b-bcceb-302099a8057'];
        yield 'wrong length' => ['01890a5d'];
    }

    public function testNativeRefusals()
    {
        $native = \function_exists('symfony_rust_uid_convert');
        self::assertSame(str_repeat('1', 22), $native ? symfony_rust_uid_convert(str_repeat("\0", 16), 22) : str_repeat('1', 22));
        self::assertNull($native ? symfony_rust_uid_convert(str_repeat("\0", 16), 20) : null);
        self::assertNull($native ? symfony_rust_uid_convert('', 16) : null);
    }
}
