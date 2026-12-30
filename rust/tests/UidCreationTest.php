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
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Exception\InvalidArgumentException;
use Symfony\Component\Uid\MaxUlid;
use Symfony\Component\Uid\MaxUuid;
use Symfony\Component\Uid\NilUlid;
use Symfony\Component\Uid\NilUuid;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV1;
use Symfony\Component\Uid\UuidV3;
use Symfony\Component\Uid\UuidV4;
use Symfony\Component\Uid\UuidV5;
use Symfony\Component\Uid\UuidV6;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Uid\UuidV8;

final class UidCreationTest extends TestCase
{
    public function testEveryVersionAndVariant()
    {
        $classes = ['1' => UuidV1::class, '3' => UuidV3::class, '4' => UuidV4::class, '5' => UuidV5::class, '6' => UuidV6::class, '7' => UuidV7::class, '8' => UuidV8::class];
        foreach (str_split('0123456789abcdef') as $version) {
            foreach (str_split('0123456789abcdef') as $variant) {
                $text = "01890a5d-ac96-{$version}74b-{$variant}cce-b302099a8057";
                $class = str_contains('89ab', $variant) ? $classes[$version] ?? Uuid::class : Uuid::class;
                // The second object uses the class that the first one has loaded.
                foreach ([$text, strtoupper($text), hex2bin(str_replace('-', '', $text)), $text] as $value) {
                    $uuid = Uuid::fromString($value);
                    self::assertSame([$class, $text], [$uuid::class, (string) $uuid]);
                }
                foreach ($classes as $digit => $versionClass) {
                    self::assertSame($class === $versionClass, $versionClass::isValid($text));
                }
            }
        }
    }

    #[DataProvider('provideExtremes')]
    public function testExtremes(string $text, string $value, string $class)
    {
        foreach ([1, 2] as $_) {
            $uid = (is_a($class, Ulid::class, true) ? Ulid::class : Uuid::class)::fromString($value);
            self::assertSame([$class, $text], [$uid::class, (string) $uid]);
        }
    }

    public static function provideExtremes(): iterable
    {
        $nil = '00000000-0000-0000-0000-000000000000';
        $max = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
        foreach ([$nil, str_repeat("\0", 16), str_repeat('1', 22), str_repeat('0', 26)] as $value) {
            yield [$nil, $value, NilUuid::class];
            yield [str_repeat('0', 26), $value, NilUlid::class];
        }
        foreach ([$max, 'FFFFffff-ffff-FFFF-ffff-ffffffffffff', str_repeat("\xFF", 16), 'YcVfxkQb6JRzqk5kF2tNLv', '7'.str_repeat('Z', 25), '7'.str_repeat('z', 25)] as $value) {
            yield [$max, $value, MaxUuid::class];
            yield ['7'.str_repeat('Z', 25), $value, MaxUlid::class];
        }
    }

    public function testObjectsAreOrdinary()
    {
        foreach ([Uuid::fromString('01890A5D-AC96-774B-BCCE-B302099A8057'), Ulid::fromString('01h455vb4pex5vsknk084sn02q')] as $uid) {
            $built = new ($uid::class)((string) $uid);
            self::assertEquals($built, $uid);
            self::assertNotSame($uid, $uid::fromString((string) $uid));
            self::assertSame(serialize($built), serialize($uid));
            self::assertSame((string) $uid, (string) unserialize(serialize($uid)));
            self::assertSame((string) $uid, (string) clone $uid);
            self::assertSame('string', (string) (new \ReflectionProperty(AbstractUid::class, 'uid'))->getType());
            self::assertTrue((new \ReflectionProperty(AbstractUid::class, 'uid'))->isInitialized($uid));
        }
    }

    public function testTheStringOfTheCallerDoesNotChange()
    {
        $text = '01890A5D-AC96-774B-BCCE-B302099A8057';
        $lower = strtolower($text);
        $first = Uuid::fromString($text);
        $second = Uuid::fromString($lower);
        $lower[0] = 'f';
        self::assertSame('01890A5D-AC96-774B-BCCE-B302099A8057', $text);
        self::assertSame('01890a5d-ac96-774b-bcce-b302099a8057', (string) $first);
        self::assertSame((string) $first, (string) $second);
    }

    public function testSubclassesUseTheirConstructor()
    {
        $text = '01890a5d-ac96-774b-bcce-b302099a8057';
        foreach ([$text, hex2bin(str_replace('-', '', $text)), '1BzmjTFLHWXwiSK4y3H5iW'] as $value) {
            self::assertSame([$text, false], ConstructedUuid::fromString($value)->arguments);
            self::assertSame([$text], ConstructedUuidV7::fromString($value)->arguments);
        }
        self::assertSame(['01H455VB4PEX5VSKNK084SN02Q'], ConstructedUlid::fromString('01H455VB4PEX5VSKNK084SN02Q')->arguments);
        self::assertSame([str_repeat('0', 26)], ConstructedUlid::fromString(hex2bin(str_replace('-', '', $text)))->arguments);
        self::assertSame('01H455VB4PEX5VSKNK084SN02Q', (string) ConstructedUlid::fromString($text));
    }

    #[DataProvider('provideErrors')]
    public function testErrors(string $class, string $value, string $message)
    {
        foreach (['fromString', null] as $method) {
            try {
                $method ? $class::$method($value) : new $class($value);
                self::fail('The identifier is not valid.');
            } catch (InvalidArgumentException $e) {
                self::assertSame([$message, $value], [$e->getMessage(), $e->invalidValue]);
            }
        }
    }

    public static function provideErrors(): iterable
    {
        $text = '01890a5d-ac96-774b-bcce-b302099a8057';
        foreach (['', 'foo', substr($text, 1), $text."\n", ' '.$text, '{'.$text.'}', str_repeat($text, 100), str_replace('-', '', $text), 'g'.substr($text, 1), str_replace('-', '0', $text), substr($text, 0, 35)."\0"] as $value) {
            // Without a version, the class of the error is always Uuid.
            yield [Uuid::class, str_replace('774b', '074b', $value), 'Invalid UUID.'];
            yield [UuidV7::class, $value, 'Invalid UUIDv7.'];
            yield [Ulid::class, $value, 'Invalid ULID.'];
        }
        yield [UuidV1::class, $text, 'Invalid UUIDv1.'];
        yield [UuidV4::class, $text, 'Invalid UUIDv4.'];
        yield [UuidV7::class, '01890a5d-ac96-774b-ccce-b302099a8057', 'Invalid UUIDv7.'];
        yield [Ulid::class, '80000000000000000000000000', 'Invalid ULID.'];
    }

    public function testAnErrorOfTheVariantComesAfterTheText()
    {
        $caught = new CatchingUuid('01890A5D-AC96-774B-CCCE-B302099A8057', true);
        self::assertSame(['Invalid UUID.', '01890a5d-ac96-774b-ccce-b302099a8057'], [$caught->message, $caught->text()]);
        $caught = new CatchingUuid('g1890A5D-AC96-774B-CCCE-B302099A8057', true);
        self::assertSame(['Invalid UUID.', null], [$caught->message, $caught->text()]);
    }

    public function testOtherTextsInASubclass()
    {
        $uuid = new RawUuid('01890A5D-AC96-774B-BCCE-B302099A8057');
        self::assertSame('01890a5dac96774bbcceb302099a8057', bin2hex($uuid->toBinary()));
        $uuid = new RawUuid('0189-0a5dac96774bbcceb302099a80-57-');
        self::assertSame('01890a5dac96774bbcceb302099a8057', bin2hex($uuid->toBinary()));
        $uuid = new RawUuid('0123456789abcdef');
        self::assertSame('0123456789abcdef', bin2hex($uuid->toBinary()));
        self::assertSame('0x0123456789abcdef', $uuid->toHex());
    }

    public function testNativeRefusals()
    {
        $native = \function_exists('symfony_rust_uuid_create');
        foreach (['', 'foo', 12, null, [], '01890a5d-ac96-774b-bcce-b302099a805g'] as $value) {
            self::assertNull($native ? symfony_rust_uuid_create($value) : null);
            self::assertNull($native ? symfony_rust_ulid_create($value) : null);
            self::assertFalse($native ? symfony_rust_uuid_normalize($value) : false);
            self::assertNull($native ? symfony_rust_uuid_to_binary($value) : null);
            self::assertNull($native ? symfony_rust_ulid_to_binary($value) : null);
        }
        self::assertNull($native ? symfony_rust_ulid_to_binary('01h455vb4pex5vsknk084sn02q') : null);
        self::assertNull($native ? symfony_rust_ulid_to_binary(str_repeat("\0", 16)) : null);
        self::assertNull($native ? symfony_rust_uuid_to_binary(str_repeat("\0", 16)) : null);
    }
}

class ConstructedUuid extends Uuid
{
    public array $arguments;

    public function __construct(string $uuid, bool $checkVariant = false)
    {
        parent::__construct($uuid, $checkVariant);
        $this->arguments = [$uuid, $checkVariant];
    }
}

class ConstructedUuidV7 extends UuidV7
{
    public array $arguments;

    public function __construct(?string $uuid = null)
    {
        parent::__construct($uuid);
        $this->arguments = \func_get_args();
    }
}

class ConstructedUlid extends Ulid
{
    public array $arguments;

    public function __construct(?string $ulid = null)
    {
        parent::__construct($ulid);
        $this->arguments = \func_get_args();
    }
}

class CatchingUuid extends Uuid
{
    public string $message = '';

    public function __construct(string $uuid, bool $checkVariant = false)
    {
        try {
            parent::__construct($uuid, $checkVariant);
        } catch (InvalidArgumentException $e) {
            $this->message = $e->getMessage();
        }
    }

    public function text(): ?string
    {
        return $this->uid ?? null;
    }
}

class RawUuid extends Uuid
{
    public function __construct(string $uuid)
    {
        $this->uid = $uuid;
    }
}
