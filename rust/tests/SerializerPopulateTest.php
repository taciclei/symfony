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
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The option that updates an existing object, as a PUT or a PATCH request does.
 */
final class SerializerPopulateTest extends TestCase
{
    public function testAnExistingObjectIsUpdated()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = new SerializerPopulated('old', 1);
            $object->child = $child = new SerializerPopulated('child', 2);
            $calls = SerializerPopulated::$calls;
            $result = $serializer->denormalize(['name' => 'new', 'note' => 'n'], SerializerPopulated::class, null, ['object_to_populate' => $object]);

            self::assertSame($object, $result);
            self::assertSame($calls, SerializerPopulated::$calls, 'The constructor must not run.');
            self::assertSame(['new', 1, 'set n', $child], [$object->name, $object->size, $object->getNote(), $object->child]);
        }
    }

    public function testTheChildrenAreNewObjects()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = new SerializerPopulated('old', 1);
            $object->child = $child = new SerializerPopulated('child', 2);
            $serializer->denormalize(['child' => ['name' => 'other', 'size' => 3]], SerializerPopulated::class, null, ['object_to_populate' => $object]);

            self::assertNotSame($child, $object->child);
            self::assertSame(['child', 'other', 3], [$child->name, $object->child->name, $object->child->size]);
        }
    }

    public function testTheValuesBeforeAnErrorAreWritten()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = new SerializerPopulated('old', 1);
            try {
                $serializer->denormalize(['name' => 'new', 'size' => 'wrong', 'note' => 'n'], SerializerPopulated::class, null, ['object_to_populate' => $object]);
                self::fail('The size has a wrong type.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame('size', $e->getPath());
            }
            self::assertSame(['new', 1, ''], [$object->name, $object->size, $object->getNote()]);

            try {
                $serializer->denormalize(['size' => 'wrong', 'note' => 'n'], SerializerPopulated::class, null, ['object_to_populate' => $object, 'collect_denormalization_errors' => true]);
                self::fail('The size has a wrong type.');
            } catch (PartialDenormalizationException $e) {
                self::assertSame($object, $e->getData());
            }
            self::assertSame('set n', $object->getNote());
        }
    }

    public function testReferencesToThePropertiesAreKept()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = new SerializerPopulated('old', 1);
            $name = &$object->name;
            $serializer->denormalize(['name' => 'new'], SerializerPopulated::class, null, ['object_to_populate' => $object]);

            self::assertSame('new', $name);
            unset($name);
        }
    }

    public function testASubclassAndALazyObjectAreUpdated()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = new SerializerPopulatedChild('old', 1);
            self::assertSame($object, $serializer->denormalize(['name' => 'new', 'more' => 2], SerializerPopulated::class, null, ['object_to_populate' => $object]));
            self::assertSame(['new', 2], [$object->name, $object->more]);

            $lazy = (new ReflectionClass(SerializerPopulated::class))->newLazyGhost(static fn ($object) => $object->__construct('lazy', 5));
            $serializer->denormalize(['name' => 'new'], SerializerPopulated::class, null, ['object_to_populate' => $lazy]);
            self::assertSame(['new', 5], [$lazy->name, $lazy->size]);
        }
    }

    public function testAnotherValueIsNotPopulated()
    {
        $serializer = self::serializer();
        foreach ([null, new stdClass(), 'text', null, new stdClass()] as $value) {
            $object = $serializer->denormalize(['name' => 'new', 'size' => 1], SerializerPopulated::class, null, ['object_to_populate' => $value]);

            self::assertInstanceOf(SerializerPopulated::class, $object);
            self::assertSame('new', $object->name);
        }
    }

    private static function serializer(): Serializer
    {
        return new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
    }
}

class SerializerPopulated
{
    public static int $calls = 0;
    public ?self $child = null;
    private string $note = '';

    public function __construct(public string $name, public int $size)
    {
        ++self::$calls;
    }

    public function getNote(): string
    {
        return $this->note;
    }

    public function setNote(string $note): void
    {
        $this->note = 'set '.$note;
    }
}

final class SerializerPopulatedChild extends SerializerPopulated
{
    public int $more = 0;
}
