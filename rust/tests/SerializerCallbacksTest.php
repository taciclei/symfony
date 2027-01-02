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
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The "callbacks" and "default_constructor_arguments" options.
 */
final class SerializerCallbacksTest extends TestCase
{
    public function testACallbackReplacesAValueAtEachLevel()
    {
        $serializer = self::serializer();
        $data = new SerializerCallbacks('a', 1, new SerializerCallbacks('b'));
        $context = ['callbacks' => ['name' => static fn (string $name) => strtoupper($name)]];
        for ($i = 0; $i < 4; ++$i) {
            $expected = ['name' => 'A', 'size' => 1, 'child' => ['name' => 'B', 'size' => null, 'child' => null]];
            self::assertSame($expected, $serializer->normalize($data, null, $context));
            self::assertSame(json_encode([$expected]), $serializer->serialize([$data], 'json', $context));
        }
    }

    public function testTheArgumentsOfACallback()
    {
        $serializer = self::serializer();
        $calls = [];
        $context = ['callbacks' => ['name' => static function (...$arguments) use (&$calls) {
            $calls[] = $arguments;

            return $arguments[0];
        }]];
        $data = new SerializerCallbacks('a');
        for ($i = 0; $i < 4; ++$i) {
            $calls = [];
            $serializer->normalize($data, 'json', $context);
            [[$value, $object, $attribute, $format, $received]] = $calls;
            self::assertSame(['a', $data, 'name', 'json'], [$value, $object, $attribute, $format]);
            self::assertSame(['callbacks', '_read_attributes', 'cache_key', 'circular_reference_limit_counters'], array_keys($received));
            self::assertFalse($received['cache_key']);

            $calls = [];
            $serializer->denormalize(['name' => 'b', 'child' => ['name' => 'c']], SerializerCallbacks::class, 'json', $context);
            self::assertSame([['b', 'name'], ['c', 'child.name']], array_map(static fn (array $call) => [$call[0], $call[4]['deserialization_path']], $calls));
            self::assertSame([SerializerCallbacks::class, 'name', 'json'], array_slice($calls[0], 1, 3));
        }
    }

    public function testACallbackCanReturnAnotherType()
    {
        $serializer = self::serializer();
        $context = ['callbacks' => ['child' => static fn () => new SerializerCallbacks('new'), 'note' => static fn () => 12]];
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize(['name' => 'a', 'child' => ['name' => 'b'], 'note' => 'text'], SerializerCallbacks::class, null, $context);
            self::assertSame(['new', '12'], [$object->child->name, $object->note]);

            $object = $serializer->denormalize(['name' => 'a', 'child' => null], SerializerCallbacks::class, null, $context);
            self::assertNull($object->child);
        }
    }

    public function testTheErrorsOfACallback()
    {
        $serializer = self::serializer();
        $fail = static fn () => throw new NotNormalizableValueException('refused');
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize(['name' => 'a'], SerializerCallbacks::class, null, ['callbacks' => ['name' => $fail], 'collect_denormalization_errors' => true]);
                self::fail('The error of an argument is collected.');
            } catch (PartialDenormalizationException $e) {
                self::assertSame('refused', $e->getNotNormalizableValueErrors()[0]->getMessage());
            }
            try {
                $serializer->denormalize(['name' => 'a', 'note' => 'b'], SerializerCallbacks::class, null, ['callbacks' => ['note' => $fail], 'collect_denormalization_errors' => true]);
                self::fail('The error of a property is thrown.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame('refused', $e->getMessage());
            }
            try {
                $serializer->normalize(new SerializerCallbacks('a'), null, ['callbacks' => ['name' => 'unknown function']]);
                self::fail('The callback does not exist.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('Invalid callback found for attribute "name" in the "callbacks" context option.', $e->getMessage());
            }
        }
    }

    public function testAnotherSpellingOfTheAttribute()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize(['name' => 'a', 'note' => 'b'], SerializerCallbacks::class, null, ['callbacks' => ['no_te' => static fn () => 'c']]);
            self::assertSame('c', $object->note);
        }
    }

    public function testDefaultConstructorArguments()
    {
        $serializer = self::serializer();
        $context = ['default_constructor_arguments' => [SerializerCallbacks::class => ['name' => 'default', 'size' => 5]]];
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize(['child' => ['size' => 6]], SerializerCallbacks::class, null, $context);
            self::assertSame(['default', 5, 'default', 6], [$object->name, $object->size, $object->child->name, $object->child->size]);

            try {
                $serializer->denormalize(['size' => 1], SerializerCallbacks::class, null, ['default_constructor_arguments' => [self::class => ['name' => 'a']]]);
                self::fail('The name is missing.');
            } catch (MissingConstructorArgumentsException $e) {
                self::assertSame(['name'], $e->getMissingConstructorArguments());
            }
        }
    }

    private static function serializer(): Serializer
    {
        return new Serializer([new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())], [new JsonEncoder()]);
    }
}

final class SerializerCallbacks
{
    public string $note;

    public function __construct(
        public readonly string $name,
        public readonly ?int $size = null,
        public readonly ?self $child = null,
    ) {
    }
}
