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
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The errors of the values that do not have the scalar type of their attribute.
 */
final class SerializerTypeErrorTest extends TestCase
{
    #[DataProvider('values')]
    public function testTheErrorDescribesTheValue(string $attribute, mixed $value, array $types, string $given)
    {
        $serializer = self::serializer();
        $message = sprintf('The type of the "%s" attribute for class "SerializerTypeErrors" must be one of "%s" ("%s" given).', $attribute, implode('", "', $types), $given);
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize([$attribute => $value], SerializerTypeErrors::class);
                self::fail('The value has a wrong type.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame([$message, $attribute, $types, $given, false], [$e->getMessage(), $e->getPath(), $e->getExpectedTypes(), $e->getCurrentType(), $e->canUseMessageForUser()]);
            }
        }
    }

    public static function values(): iterable
    {
        yield ['name', 1, ['string'], 'int'];
        yield ['name', null, ['string'], 'null'];
        yield ['label', [], ['null', 'string'], 'array'];
        yield ['size', '1', ['int'], 'string'];
        yield ['count', true, ['int', 'null'], 'bool'];
        yield ['price', 1, ['float'], 'int'];
        yield ['open', 1.5, ['bool'], 'float'];
    }

    public function testErrorsAreCollectedInOrder()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize(['child' => ['size' => 'a', 'name' => 1], 'open' => 'b'], SerializerTypeErrors::class, null, ['collect_denormalization_errors' => true]);
                self::fail('Three values have a wrong type.');
            } catch (PartialDenormalizationException $e) {
                self::assertSame(['child.size', 'child.name', 'open'], array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors()));
                self::assertSame('', $e->getData()->child->name);
            }
        }
    }

    public function testTypesAreNotAlwaysEnforced()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('1', $serializer->denormalize(['name' => 1], SerializerTypeErrors::class, null, ['disable_type_enforcement' => true])->name);
        }
    }

    private static function serializer(): Serializer
    {
        return new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
    }
}

final class SerializerTypeErrors
{
    public string $name = '';
    public ?string $label = null;
    public float $price = 0.0;
    public bool $open = false;
    public ?self $child = null;

    public function __construct(public int $size = 0, public ?int $count = null)
    {
    }
}
