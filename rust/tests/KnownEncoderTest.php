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
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Encoder\ContextAwareEncoderInterface;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\NormalizationAwareInterface;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Serializer;

final class KnownEncoderTest extends TestCase
{
    public function testTheStandardEncoderSkipsNoOther()
    {
        $serializer = new Serializer([], [new RecordingEncoder(), new JsonEncoder()]);
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame('[1,{"a":null}]', $serializer->serialize([1, ['a' => null]], 'json'));
            self::assertSame('5', $serializer->serialize(5, 'json'));
            self::assertSame('null', $serializer->serialize(null, 'json'));
            self::assertSame('recorded', $serializer->serialize([1], 'json', ['record' => true]));
        }
        // each call asks whether the format is supported, needs a normalization and has an encoder
        self::assertSame(array_fill(0, 36, 'json'), RecordingEncoder::$formats);
    }

    public function testEncodersOfRawValuesStillReceiveThem()
    {
        $serializer = new Serializer([], [new RawEncoder(), new JsonEncoder()]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('stdClass', $serializer->serialize(new stdClass(), 'json'));
        }
    }

    public function testSerializersCanRefuseAFormat()
    {
        $serializer = new RefusingSerializer([], [new JsonEncoder()]);
        self::assertSame('[1]', $serializer->serialize([1], 'json'));
        $refused = 0;
        for ($i = 0; $i < 3; ++$i) {
            try {
                $serializer->serialize([1], 'json', ['refused' => true]);
            } catch (UnsupportedFormatException) {
                ++$refused;
            }
        }
        self::assertSame(3, $refused);
        self::assertSame(4, $serializer->questions);
        $this->expectException(UnsupportedFormatException::class);
        (new Serializer())->serialize([1], 'json');
    }

    public function testObjectsAreNormalizedOnce()
    {
        $data = new class implements JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                return ++$this->calls;
            }
        };
        $serializer = new Serializer([new JsonSerializableNormalizer()], [new JsonEncoder()]);
        for ($i = 1; $i < 5; ++$i) {
            self::assertSame((string) $i, $serializer->serialize($data, 'json'));
        }
        self::assertSame('[5,[6]]', $serializer->serialize([$data, [$data]], 'json'));
    }

    public function testNamesHaveTheSameKeysForAllGroups()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $value = 'referenced';
        foreach ([[], 'a', 5, 1.5, -0.0, 1e20, 1e-7, true, false, [1.5, null, true], ['x' => 'a'], [&$value], ['é', 100000.0]] as $groups) {
            foreach ([[], [true], [false], [null], [1], [0], ['yes'], [[]]] as $flag) {
                $converter = new MetadataAwareNameConverter($factory);
                $context = ['groups' => $groups] + ($flag ? ['enable_default_groups' => $flag[0]] : []);
                $key = GroupedNames::class.hash('xxh128', serialize($groups).(($flag[0] ?? false) ? serialize($flag[0]) : 'b:0;'));
                for ($i = 0; $i < 3; ++$i) {
                    self::assertSame('other', $converter->normalize('other', GroupedNames::class, null, $context));
                }
                self::assertSame([$key => ['other' => false]], (new ReflectionProperty($converter, 'normalizeCache'))->getValue($converter));
            }
        }
        $converter = new MetadataAwareNameConverter($factory);
        self::assertSame('one', $converter->normalize('name', GroupedNames::class, null, ['groups' => ['a']]));
        self::assertSame('one', $converter->normalize('name', GroupedNames::class, null, ['groups' => ['a']]));
        self::assertSame('zero', $converter->normalize('name', GroupedNames::class, null, ['groups' => [true]]));
    }
}

class GroupedNames
{
    #[SerializedName('one', groups: ['a'])]
    #[SerializedName('zero')]
    public $name;
    public $other;
}

class RecordingEncoder implements ContextAwareEncoderInterface
{
    public static array $formats = [];

    public function supportsEncoding(string $format, array $context = []): bool
    {
        self::$formats[] = $format;

        return $context['record'] ?? false;
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        return 'recorded';
    }
}

class RawEncoder implements EncoderInterface, NormalizationAwareInterface
{
    public function supportsEncoding(string $format): bool
    {
        return true;
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        return $data::class;
    }
}

class RefusingSerializer extends Serializer
{
    public int $questions = 0;

    public function supportsEncoding(string $format, array $context = []): bool
    {
        ++$this->questions;

        return !($context['refused'] ?? false) && parent::supportsEncoding($format, $context);
    }
}
