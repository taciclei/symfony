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
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\TypeInfo\Type;

final class TextDenormalizationTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $reflection = new ReflectionExtractor();
        // The test runtime has no parser for PHPDoc types.
        $arrays = new class implements PropertyTypeExtractorInterface {
            public function getType(string $class, string $property, array $context = []): ?Type
            {
                return match ($property) {
                    'counts' => Type::array(Type::int()),
                    'lines' => Type::list(Type::object(TextLine::class)),
                    default => null,
                };
            }
        };
        $types = new PropertyInfoExtractor([$reflection], [$arrays, $reflection], [], [$reflection], [$reflection]);
        $this->serializer = new Serializer([
            new DateTimeNormalizer(),
            new BackedEnumNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), propertyTypeExtractor: $types),
        ]);
    }

    #[DataProvider('provideValues')]
    public function testTextIsConverted(string $format, string $name, mixed $value, mixed $expected, array $context = [])
    {
        // Rust takes over after the first object of each class.
        for ($i = 0; $i < 3; ++$i) {
            $form = $this->serializer->denormalize([$name => $value], TextForm::class, $format, $context);
            self::assertSame($expected, $form->$name);
        }
    }

    public static function provideValues(): iterable
    {
        $filter = ['filter_bool' => true];

        foreach (['csv', 'xml'] as $format) {
            yield [$format, 'count', '007', 7];
            yield [$format, 'count', '-5', -5];
            yield [$format, 'count', '', null];
            yield [$format, 'price', '1.50', 1.5];
            yield [$format, 'price', ' 3', 3.0];
            yield [$format, 'price', '1e3', 1000.0];
            yield [$format, 'price', 'INF', \INF];
            yield [$format, 'accepted', 'true', true];
            yield [$format, 'accepted', '', null];
            yield [$format, 'accepted', '', false, $filter];
            yield [$format, 'accepted', 'ON', true, $filter];
            yield [$format, 'accepted', ' off ', false, $filter];
            yield [$format, 'accepted', 'maybe', null, $filter];
            yield [$format, 'note', '', ''];
            yield [$format, 'date', '', null];
            yield [$format, 'level', '', null];
            yield [$format, 'counts', ['1', '2'], [1, 2]];
        }
        yield ['csv', 'counts', '', []];
        yield ['csv', 'counts', ['a' => '1'], ['a' => 1]];
        yield ['xml', 'counts', '4', [4]];
        yield ['xml', 'note', 12, '12'];
        yield ['xml', 'price', 2, 2.0];
        yield ['form', 'accepted', 'yes', true, $filter];
        yield ['json', 'price', 2, 2.0];
    }

    public function testXmlAcceptsOneElementAsAList()
    {
        $line = ['name' => 'a', 'count' => '2'];
        for ($i = 0; $i < 3; ++$i) {
            $one = $this->serializer->denormalize(['lines' => $line], TextForm::class, 'xml');
            $two = $this->serializer->denormalize(['lines' => [$line, $line]], TextForm::class, 'xml');
            self::assertSame([2], array_map(static fn ($line) => $line->count, $one->lines));
            self::assertCount(2, $two->lines);
        }
    }

    #[DataProvider('provideInvalidValues')]
    public function testInvalidTextKeepsTheErrorOfPhp(string $name, string $value, string $message)
    {
        $this->serializer->denormalize([[], []], TextLine::class.'[]', 'csv');
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage($message);

        $this->serializer->denormalize([$name => $value], TextLine::class, 'csv');
    }

    public static function provideInvalidValues(): iterable
    {
        yield ['count', '1.5', 'The type of the "count" attribute for class "TextLine" must be int ("1.5" given).'];
        yield ['count', '', 'The type of the "count" attribute for class "TextLine" must be int ("" given).'];
        yield ['ready', 'on', 'The type of the "ready" attribute for class "TextLine" must be bool ("on" given).'];
    }

    public function testConversionCanBeDisabled()
    {
        $this->serializer->denormalize([[], []], TextLine::class.'[]', 'csv');
        $this->expectException(NotNormalizableValueException::class);

        $this->serializer->denormalize(['count' => '1'], TextLine::class, 'csv', ['enable_type_conversion' => false]);
    }
}

enum TextLevel: int
{
    case High = 1;
}

final class TextLine
{
    public string $name = '';
    public int $count = 0;
    public bool $ready = false;
}

final class TextForm
{
    public ?int $count = 1;
    public ?float $price = 1.0;
    public ?bool $accepted = true;
    public ?string $note = 'note';
    public ?DateTimeImmutable $date = null;
    public ?TextLevel $level = TextLevel::High;
    public array $counts = [];
    public array $lines = [];
}
