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
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\TypeInfo\Type;

final class InvalidValuesTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $reflection = new ReflectionExtractor();
        $lists = new class implements PropertyTypeExtractorInterface {
            public function getType(string $class, string $property, array $context = []): ?Type
            {
                return match ([$class, $property]) {
                    [InvalidOrder::class, 'tags'] => Type::array(Type::string()),
                    [InvalidOrder::class, 'lines'] => Type::array(Type::object(InvalidLine::class)),
                    default => null,
                };
            }
        };
        $types = new PropertyInfoExtractor([$reflection], [$lists, $reflection], [], [$reflection], [$reflection]);
        $this->serializer = new Serializer([new DateTimeNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer(propertyTypeExtractor: $types)]);
        $line = ['sku' => 'a', 'quantity' => 1];
        // Rust takes over after the first object of each class.
        $this->serializer->denormalize([['lines' => [$line, $line]], ['lines' => []]], InvalidOrder::class.'[]');
        InvalidOrder::$calls = [];
    }

    public function testPropertiesReportTheirErrorsInOrder()
    {
        $order = $this->reject(['id' => 'x', 'note' => 5, 'day' => 'never', 'total' => 3.0, 'tags' => ['a', 1, 'b', null], 'lines' => 'none', 'code' => 1.5], InvalidOrder::class, [
            ['id', 'The type of the "id" attribute for class "InvalidOrder" must be one of "int" ("string" given).', 'string', ['int']],
            ['note', 'The type of the "note" attribute for class "InvalidOrder" must be one of "null", "string" ("int" given).', 'int', ['null', 'string']],
            ['day', 'Failed to parse time string (never) at position 0 (n): The timezone could not be found in the database', 'string', ['string']],
            ['tags[1]', 'The type of the "tags" attribute for class "InvalidOrder" must be one of "string" ("int" given).', 'int', ['string']],
            ['tags[3]', 'The type of the "tags" attribute for class "InvalidOrder" must be one of "string" ("null" given).', 'null', ['string']],
            ['lines', 'The type of the "lines" attribute for class "InvalidOrder" must be one of "InvalidLine[]" ("string" given).', 'string', ['InvalidLine[]']],
            ['code', 'The type of the "code" attribute for class "InvalidOrder" must be one of "int", "string" ("float" given).', 'float', ['int', 'string']],
        ]);
        self::assertSame([0, 3.0, [0 => 'a', 2 => 'b'], [], 0], [$order->id, $order->total, $order->tags, $order->lines, $order->code]);
        self::assertSame([], InvalidOrder::$calls);
    }

    public function testInvalidArguments()
    {
        [$first, $second, $third] = $this->reject(['lines' => [['sku' => 'a', 'quantity' => 'z'], ['sku' => null, 'quantity' => 2], ['quantity' => 3]]], InvalidOrder::class, [
            ['lines[0].quantity', 'The type of the "quantity" attribute for class "InvalidLine" must be one of "int" ("string" given).', 'string', ['int']],
            ['lines[1].sku', 'The type of the "sku" attribute for class "InvalidLine" must be one of "string" ("null" given).', 'null', ['string']],
            ['lines[2].sku', 'Failed to create object because the class misses the "sku" property.', 'null', ['string']],
        ])->lines;
        foreach ([$first, $second, $third] as $line) {
            self::assertSame([], (array) $line);
        }
    }

    public function testValidValuesAreWrittenAroundTheInvalidOnes()
    {
        $this->reject(['note' => 'first', 'id' => [], 'day' => '2026-01-02'], InvalidOrder::class, [
            ['id', 'The type of the "id" attribute for class "InvalidOrder" must be one of "int" ("array" given).', 'array', ['int']],
        ]);
        self::assertSame(['note first', 'day 2026'], InvalidOrder::$calls);
    }

    public function testTheFirstErrorIsThrownWithoutCollection()
    {
        try {
            $this->serializer->denormalize(['note' => 'first', 'lines' => [['sku' => 'a', 'quantity' => 1.5]], 'day' => '2026-01-02'], InvalidOrder::class);
            self::fail('The data is invalid.');
        } catch (NotNormalizableValueException $e) {
            self::assertSame(['lines[0].quantity', 'float'], [$e->getPath(), $e->getCurrentType()]);
        }
        self::assertSame(['note first'], InvalidOrder::$calls);

        try {
            $this->serializer->denormalize(['lines' => [['quantity' => 1]]], InvalidOrder::class);
            self::fail('An argument is missing.');
        } catch (MissingConstructorArgumentsException $e) {
            self::assertSame(['sku'], $e->getMissingConstructorArguments());
        }
    }

    public function testTheConstructorReadsItsArgumentsBeforeTheMissingOne()
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations) {
            $deprecations[] = $message;

            return true;
        }, \E_DEPRECATED);
        try {
            $this->serializer->denormalize([['first' => 1, 'second' => 1], ['first' => 1, 'second' => 1]], InvalidPair::class.'[]');
            $this->reject(['first' => 1.5], InvalidPair::class, [
                ['first', 'The type of the "first" attribute for class "InvalidPair" must be one of "int" ("float" given).', 'float', ['int']],
                ['second', 'Failed to create object because the class misses the "second" property.', 'null', ['string', 'int']],
            ]);
        } finally {
            restore_error_handler();
        }
        self::assertSame(['Implicit conversion from float 1.5 to int loses precision'], $deprecations);
    }

    public function testUnusualTextIsConverted()
    {
        for ($i = 0; $i < 3; ++$i) {
            $order = $this->serializer->denormalize(['total' => ' 1e1', 'id' => '-7', 'code' => '7'], InvalidOrder::class, null, ['enable_type_conversion' => true]);
            self::assertSame([10.0, -7, 7], [$order->total, $order->id, $order->code]);
        }
    }

    private function reject(array $data, string $class, array $expected): object
    {
        try {
            $this->serializer->denormalize($data, $class, null, ['collect_denormalization_errors' => true]);
        } catch (PartialDenormalizationException $e) {
            self::assertSame($expected, array_map(static fn ($error) => [$error->getPath(), $error->getMessage(), $error->getCurrentType(), $error->getExpectedTypes()], $e->getNotNormalizableValueErrors()));

            return $e->getData();
        }
        self::fail('The data is invalid.');
    }
}

class InvalidOrder
{
    public static array $calls = [];

    public int $id = 0;
    public float $total = 0.0;
    public array $tags = [];
    public array $lines = [];
    public int|string $code = 0;
    private ?string $note = null;
    private ?DateTimeImmutable $day = null;

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        self::$calls[] = 'note '.$note;
        $this->note = $note;
    }

    public function getDay(): ?DateTimeImmutable
    {
        return $this->day;
    }

    public function setDay(?DateTimeImmutable $day): void
    {
        self::$calls[] = 'day '.$day?->format('Y');
        $this->day = $day;
    }
}

class InvalidLine
{
    public function __construct(
        public readonly string $sku,
        public readonly int $quantity,
    ) {
    }
}

class InvalidPair
{
    public function __construct(
        int $first,
        public int|string $second,
    ) {
    }
}
