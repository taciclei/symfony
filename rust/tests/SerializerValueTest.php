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
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The dates and the enumerations that an object receives.
 */
final class SerializerValueTest extends TestCase
{
    #[DataProvider('values')]
    public function testValues(array $data, string $expected, array $defaults = [], array $context = [])
    {
        $serializer = self::serializer($defaults);
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize($data, SerializerValues::class, null, $context);
            $value = $object->{array_key_first($data)};
            self::assertSame($expected, $value instanceof UnitEnum ? $value::class.'::'.$value->name : $value::class.' '.$value->format('Y-m-d H:i:s.u e'));
        }
    }

    public static function values(): iterable
    {
        $text = '2026-01-02T03:04:05+05:30';
        yield 'text case' => [['text' => 'a'], 'SerializerValueText::A'];
        yield 'empty case' => [['text' => ''], 'SerializerValueText::Nothing'];
        yield 'number case' => [['number' => -5], 'SerializerValueNumber::Low'];
        yield 'interface' => [['date' => $text], 'DateTimeImmutable 2026-01-02 03:04:05.000000 +05:30'];
        yield 'mutable' => [['mutable' => $text], 'DateTime 2026-01-02 03:04:05.000000 +05:30'];
        yield 'own format' => [['day' => '03/02/2026'], 'DateTimeImmutable 2026-02-03 00:00:00.000000 UTC'];
        yield 'own format first' => [['day' => '03/02/2026'], 'DateTimeImmutable 2026-02-03 00:00:00.000000 UTC', [], ['datetime_format' => 'U']];
        yield 'default format' => [['date' => '2026'], 'DateTimeImmutable 2026-01-01 00:00:00.000000 UTC', ['datetime_format' => '!Y']];
        yield 'format of the call' => [['date' => '2026'], 'DateTimeImmutable 2026-01-01 00:00:00.000000 UTC', ['datetime_format' => 'U'], ['datetime_format' => '!Y']];
        yield 'seconds' => [['date' => 86400], 'DateTimeImmutable 1970-01-02 00:00:00.000000 +00:00', ['datetime_format' => 'U']];
        yield 'time zone' => [['date' => '2026'], 'DateTimeImmutable 2026-01-01 00:00:00.000000 Asia/Tokyo', ['datetime_format' => '!Y'], ['datetime_timezone' => 'Asia/Tokyo']];
        yield 'forced time zone' => [['date' => '2026-01-02T03:04:05+00:00'], 'DateTimeImmutable 2026-01-02 12:04:05.000000 Asia/Tokyo', ['datetime_timezone' => 'Asia/Tokyo', 'datetime_force_timezone' => true]];
    }

    #[DataProvider('errors')]
    public function testErrors(array $data, string $message)
    {
        $serializer = self::serializer([]);
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize($data, SerializerValues::class);
                self::fail('The value is not valid.');
            } catch (NotNormalizableValueException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
                self::assertSame(array_key_first($data), $e->getPath());
            }
        }
    }

    public static function errors(): iterable
    {
        yield 'unknown case' => [['text' => 'b'], 'The data must be one of the following values: "a", ""'];
        yield 'text for a number' => [['number' => 'a'], 'The data must be of type int'];
        yield 'number for a text' => [['text' => 1], 'The data must be of type string'];
        yield 'blank date' => [['date' => "\v"], 'The data is either not an string, an empty string, or null'];
        yield 'wrong day' => [['day' => 'x'], 'Parsing datetime string "x" using format "!d/m/Y" resulted in '];
    }

    public function testABlankDateIsNotParsed()
    {
        $serializer = self::serializer([]);
        for ($i = 0; $i < 4; ++$i) {
            new DateTimeImmutable('2026-01-01');
            try {
                $serializer->denormalize(['date' => "\v"], SerializerValues::class);
                self::fail('The date is blank.');
            } catch (NotNormalizableValueException) {
                self::assertFalse(DateTimeImmutable::getLastErrors());
            }
        }
    }

    private static function serializer(array $defaults): Serializer
    {
        return new Serializer([new DateTimeNormalizer($defaults), new BackedEnumNormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))]);
    }
}

enum SerializerValueText: string
{
    case A = 'a';
    case Nothing = '';
}

enum SerializerValueNumber: int
{
    case Low = -5;
}

final class SerializerValues
{
    public function __construct(
        public ?SerializerValueText $text = null,
        public ?SerializerValueNumber $number = null,
        public ?DateTimeInterface $date = null,
        public ?DateTime $mutable = null,
        #[Context(['datetime_format' => '!d/m/Y'])]
        public ?DateTimeImmutable $day = null,
    ) {
    }
}
