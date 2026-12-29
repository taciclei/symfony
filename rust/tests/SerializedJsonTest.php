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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The first object of a class goes to PHP, so each test repeats its calls.
 */
final class SerializedJsonTest extends TestCase
{
    private const TEXT = "</é> & 'b' \"c\"\\/\u{2028}\u{1f600}\x01\n\x7f";

    protected function setUp(): void
    {
        JsonDocument::$calls = [];
    }

    public function testObjectsListsAndNames()
    {
        $serializer = self::serializer();
        $data = ['x' => new JsonDocument([1, 'k' => [], 5 => [true, null]]), 7 => new JsonNames(), new JsonEmpty(), JsonState::On];
        $expected = '{"x":{"value":{"0":1,"k":[],"5":[true,null]},"computed":"c"},"7":{"\u00e9\"\/":1,"@id":2},"8":[],"9":"on"}';
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, $serializer->serialize($data, 'json'));
            self::assertSame('{"value":2,"computed":"c"}', $serializer->serialize(new JsonDocument(2), 'json'));
            self::assertSame('[{"m":{"x":1,"y":2},"z":3}]', $serializer->serialize([new JsonPaths()], 'json'));
        }
        self::assertCount(6, JsonDocument::$calls);
    }

    #[DataProvider('provideOptions')]
    public function testTheOptionsOfTheEncoder(mixed $options)
    {
        $serializer = self::serializer();
        $values = [self::TEXT, 'plain', 1.0, 0.1, 1e25, -0.0, 12, null, true, ['k<' => self::TEXT], str_repeat('é/', 40)];
        $expected = json_encode([['value' => $values, 'computed' => 'c'], ['value' => 1.5, 'computed' => 'c']], $options ?? \JSON_PRESERVE_ZERO_FRACTION);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, $serializer->serialize([new JsonDocument($values), new JsonDocument(1.5)], 'json', ['json_encode_options' => $options]));
        }
    }

    public static function provideOptions(): iterable
    {
        yield [null];
        foreach ([0, 15, 1, 2, 4, 8, \JSON_UNESCAPED_UNICODE, \JSON_UNESCAPED_SLASHES, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION, \JSON_PRETTY_PRINT, \JSON_NUMERIC_CHECK, \JSON_FORCE_OBJECT, \JSON_PARTIAL_OUTPUT_ON_ERROR] as $options) {
            yield [$options];
        }
    }

    public function testTheDefaultOptionsOfTheEncoders()
    {
        foreach ([
            '[{"value":1.0,"computed":"c"},"\/"]' => new JsonEncoder(),
            '[{"value":1,"computed":"c"},"/"]' => new JsonEncoder(null, null, ['json_encode_options' => \JSON_UNESCAPED_SLASHES]),
            '[{"value":1,"computed":"c"},"\/"]' => new JsonEncoder(new JsonEncode(['json_encode_options' => 0])),
            'custom' => new class implements EncoderInterface {
                public function encode(mixed $data, string $format, array $context = []): string
                {
                    return 'custom';
                }

                public function supportsEncoding(string $format): bool
                {
                    return 'json' === $format;
                }
            },
        ] as $expected => $encoder) {
            $serializer = new Serializer([new ObjectNormalizer()], [$encoder]);
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($expected, $serializer->serialize([new JsonDocument(1.0), '/'], 'json'));
            }
        }
    }

    #[TestWith([0])]
    #[TestWith([\JSON_THROW_ON_ERROR])]
    public function testAnErrorComesAfterAllTheGetters(int $options)
    {
        $serializer = self::serializer();
        $deep = 1;
        for ($i = 0; $i < 600; ++$i) {
            $deep = [$deep];
        }
        foreach ([
            [5, 'Malformed UTF-8 characters, possibly incorrectly encoded', "\xff"],
            [7, 'Inf and NaN cannot be JSON encoded', \NAN],
            [5, 'Malformed UTF-8 characters, possibly incorrectly encoded', [\INF, "\xff", \NAN]],
            [5, 'Malformed UTF-8 characters, possibly incorrectly encoded', ["\xff" => 1]],
            [1, 'Maximum stack depth exceeded', new JsonCustom($deep)],
            [8, 'Type is not supported', new JsonCustom([\STDIN])],
            [11, 'Non-backed enums have no default serialization', new JsonCustom([JsonUnit::Case])],
            [7, 'Inf and NaN cannot be JSON encoded', [new JsonCustom([new JsonLate(\NAN)]), 1, new JsonCustom([new JsonLate(1)])]],
        ] as [$code, $message, $value]) {
            for ($i = 0; $i < 3; ++$i) {
                JsonDocument::$calls = [];
                json_encode(1);
                try {
                    $serializer->serialize([new JsonDocument($value), new JsonDocument(1)], 'json', ['json_encode_options' => $options]);
                    self::fail('An exception was expected.');
                } catch (NotEncodableValueException $e) {
                    self::assertSame($message, $e->getMessage());
                    self::assertSame($options ? $code : null, $e->getPrevious()?->getCode());
                }
                self::assertSame($options ? 0 : $code, json_last_error());
                self::assertCount(2, array_keys(JsonDocument::$calls, 'getComputed', true));
            }
        }
    }

    public function testTheLastErrorIsClearedOnSuccess()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 3; ++$i) {
            json_encode("\xff");
            $serializer->serialize([new JsonDocument(1), 2], 'json', ['json_encode_options' => \JSON_THROW_ON_ERROR]);
            self::assertSame(\JSON_ERROR_UTF8, json_last_error());
            $serializer->serialize([new JsonDocument(1), 2], 'json');
            self::assertSame(\JSON_ERROR_NONE, json_last_error());
        }
    }

    public function testTheObjectsOfAResultAreEncodedLast()
    {
        $serializer = self::serializer();
        $list = new ArrayObject();
        $changed = 1;
        $data = [
            new JsonCustom(new JsonResult(static fn () => [new JsonLate('a'), 2.0])),
            new JsonCustom($list),
            new JsonCustom([$list, 'r' => &$changed]),
            new JsonDocument(static function () use ($list, &$changed) {
                $list['added'] = true;
                $changed = 'changed';
            }),
            new JsonCustom([new JsonLate(new JsonLate('b')), [['"],[' => '\\"']]]),
        ];
        for ($i = 0; $i < 3; ++$i) {
            JsonDocument::$calls = [];
            self::assertSame('[["a",2.0],{"added":true},{"0":{"added":true},"r":"changed"},{"value":"called","computed":"c"},["b",[{"\"],[":"\\\\\""}]]]', $serializer->serialize($data, 'json'));
            self::assertSame(['getComputed', 'json a', 'json JsonLate', 'json b'], JsonDocument::$calls);
        }
    }

    public function testTheExceptionsOfTheCodeOfAValue()
    {
        $serializer = self::serializer();
        foreach ([0, \JSON_THROW_ON_ERROR] as $options) {
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $serializer->serialize([new JsonCustom([new JsonLate(new DomainException('late'))]), new JsonDocument(1)], 'json', ['json_encode_options' => $options]);
                    self::fail('An exception was expected.');
                } catch (DomainException $e) {
                    self::assertSame('late', $e->getMessage());
                }
                try {
                    $serializer->serialize([\NAN, new JsonCustom([new JsonLate(new JsonException('mine', 3))]), new JsonDocument(1)], 'json', ['json_encode_options' => $options]);
                    self::fail('An exception was expected.');
                } catch (NotEncodableValueException $e) {
                    $error = $options ? $e->getPrevious() : $e;
                    self::assertSame($options ? 'Inf and NaN cannot be JSON encoded' : 'mine', $e->getMessage());
                    self::assertSame('mine', $error->getPrevious()->getMessage());
                }
            }
        }
    }

    public function testAGetterCanSerializeAndChangeThePrecision()
    {
        $serializer = self::serializer();
        $precision = ini_get('serialize_precision');
        $inner = null;
        try {
            for ($i = 0; $i < 3; ++$i) {
                ini_set('serialize_precision', '-1');
                $data = [new JsonDocument(0.1), new JsonDocument(static function () use ($serializer, &$inner) {
                    $inner = $serializer->serialize([new JsonDocument(0.1), 0.2], 'json');
                    ini_set('serialize_precision', '17');
                }), new JsonDocument(0.1)];
                self::assertSame('[{"value":0.10000000000000001,"computed":"c"},{"value":"called","computed":"c"},{"value":0.10000000000000001,"computed":"c"}]', $serializer->serialize($data, 'json'));
                self::assertSame('[{"value":0.1,"computed":"c"},0.2]', $inner);
                ini_set('serialize_precision', '0');
                self::assertSame('[4.0e+0,0.1]', $serializer->serialize([4.0, 0.1], 'json'));
            }
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testDatesKeepTheirOffsets()
    {
        $serializer = self::serializer();
        $dates = [];
        foreach (['UTC', 'Europe/Paris', 'America/New_York', 'Africa/Monrovia', '+05:45', '-00:30', 'EST', 'CEST'] as $zone) {
            foreach (['1905-05-05 05:05:05', '2021-03-28 01:59:59', '2021-03-14 02:30:00', '2021-10-31 02:30:00', '2026-07-01', '2050-11-06 01:30:00', '0044-03-15'] as $time) {
                $date = new DateTimeImmutable($time, new DateTimeZone($zone));
                // This keeps an hour that does not exist.
                array_push($dates, $date, $date->setDate(2021, 3, 28)->setTime(2, 30), $date->setTime(2, 30)->setDate(2021, 3, 28), $date->setDate(-5, 1, 1), $date->setDate(12026, 1, 1));
            }
        }
        $expected = array_map(static fn ($date) => $date->format(\DATE_RFC3339), $dates);
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame($expected, json_decode($serializer->serialize($dates, 'json')));
        }
        $dated = new JsonDated($dates[0], $dates[0]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('[{"day":"05\/05\/1905","date":"1905-05-05T05:05:05+00:00"},"1905-05-05T05:05:05+00:00"]', $serializer->serialize([$dated, $dates[0]], 'json'));
            self::assertSame('["1905",{"day":"05\/05\/1905","date":"1905"}]', $serializer->serialize([$dates[0], $dated], 'json', ['datetime_format' => 'Y']));
        }
    }

    public function testNullsCyclesAndEmptyArrays()
    {
        $serializer = self::serializer();
        $cycle = new JsonNode();
        $cycle->next = new JsonNode($cycle);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('[{"next":{"next":null}},{"next":null}]', $serializer->serialize([new JsonNode(new JsonNode()), new JsonNode()], 'json'));
            self::assertSame('[{"next":[]},[]]', $serializer->serialize([new JsonNode(new JsonNode()), new JsonNode()], 'json', ['skip_null_values' => true]));
            self::assertSame('[{},[1,{}]]', $serializer->serialize([[], [1, []]], 'json', ['empty_array_as_object' => true]));
            self::assertSame('[{},{"next":{}}]', $serializer->serialize([new JsonNode(), new JsonNode(new JsonNode())], 'json', ['skip_null_values' => true, 'preserve_empty_objects' => true]));
            try {
                $serializer->serialize([$cycle, 1], 'json');
                self::fail('An exception was expected.');
            } catch (Symfony\Component\Serializer\Exception\CircularReferenceException $e) {
                self::assertStringContainsString('"JsonNode"', $e->getMessage());
            }
        }
    }

    public function testLazyAndUnsetProperties()
    {
        $serializer = self::serializer();
        $class = new ReflectionClass(JsonNode::class);
        for ($i = 0; $i < 3; ++$i) {
            $ghost = $class->newLazyGhost(static function (JsonNode $node) { $node->__construct(new JsonNode()); });
            $proxy = $class->newLazyProxy(static fn () => new JsonNode(new JsonNode()));
            $unset = new JsonNode();
            unset($unset->next);
            self::assertSame('[{"next":null},{"next":{"next":null}},{"next":{"next":null}},[]]', $serializer->serialize([new JsonNode(), $ghost, $proxy, $unset], 'json'));
        }
    }

    public function testAValueIsReleasedAfterItsObject()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 3; ++$i) {
            JsonDocument::$calls = [];
            self::assertSame('[{"first":{"name":"f"},"second":2},1]', $serializer->serialize([new JsonFresh(), 1], 'json'));
            self::assertSame(['getFirst', 'getSecond', 'released'], JsonDocument::$calls);
        }
    }

    private static function serializer(): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $custom = new class implements NormalizerInterface {
            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|ArrayObject|null
            {
                return $data->result instanceof JsonResult ? ($data->result->result)() : $data->result;
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof JsonCustom;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [JsonCustom::class => true];
            }
        };

        return new Serializer([$custom, new BackedEnumNormalizer(), new DateTimeNormalizer(), new ObjectNormalizer($factory, new MetadataAwareNameConverter($factory))], [new JsonEncoder()]);
    }
}

class JsonDocument
{
    public static array $calls = [];

    public function __construct(
        private mixed $value,
    ) {
    }

    public function getValue(): mixed
    {
        if ($this->value instanceof Closure) {
            ($this->value)();

            return 'called';
        }

        return $this->value;
    }

    public function getComputed(): string
    {
        self::$calls[] = 'getComputed';

        return 'c';
    }
}

class JsonNames
{
    #[SerializedName('é"/')]
    public int $first = 1;
    #[SerializedName('@id')]
    public int $second = 2;
}

class JsonPaths
{
    #[SerializedPath('[m][x]')]
    public int $x = 1;
    #[SerializedPath('[m][y]')]
    public int $y = 2;
    public int $z = 3;
}

class JsonEmpty
{
    private int $hidden = 1;
}

class JsonDated
{
    public function __construct(
        #[Context(['datetime_format' => 'd/m/Y'])]
        public DateTimeInterface $day,
        public DateTimeInterface $date,
    ) {
    }
}

class JsonNode
{
    public function __construct(
        public ?self $next = null,
    ) {
    }
}

class JsonCustom
{
    public function __construct(
        public mixed $result,
    ) {
    }
}

class JsonResult
{
    public function __construct(
        public Closure $result,
    ) {
    }
}

class JsonLate implements JsonSerializable
{
    public function __construct(
        private mixed $value,
    ) {
    }

    public function jsonSerialize(): mixed
    {
        JsonDocument::$calls[] = 'json '.(is_string($this->value) ? $this->value : get_debug_type($this->value));

        return $this->value instanceof Throwable ? throw $this->value : $this->value;
    }
}

class JsonFresh
{
    public function getFirst(): object
    {
        JsonDocument::$calls[] = 'getFirst';

        return new class {
            public string $name = 'f';

            public function __destruct()
            {
                JsonDocument::$calls[] = 'released';
            }
        };
    }

    public function getSecond(): int
    {
        JsonDocument::$calls[] = 'getSecond';

        return 2;
    }
}

enum JsonState: string
{
    case On = 'on';
}

enum JsonUnit
{
    case Case;
}
