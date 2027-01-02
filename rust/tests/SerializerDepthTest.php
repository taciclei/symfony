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
use Symfony\Component\Serializer\Attribute\MaxDepth;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The options that follow nested objects: a maximum depth, or existing objects
 * that receive the values.
 */
final class SerializerDepthTest extends TestCase
{
    #[DataProvider('depths')]
    public function testEachAttributeHasItsDepth(array $context, string $expected)
    {
        $serializer = self::serializer();
        $root = new SerializerLevel(1);
        $root->next = new SerializerLevel(2);
        $root->next->next = new SerializerSubLevel(3);
        $root->next->next->next = new SerializerLevel(4);
        $root->items = [new SerializerLevel(5)];
        $root->items[0]->items = [new SerializerLevel(6)];
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame($expected, $serializer->serialize($root, 'json', $context));
            self::assertSame($expected, json_encode($serializer->normalize($root, 'json', $context)));
            self::assertSame("[$expected,$expected]", $serializer->serialize([$root, $root], 'json', $context));
        }
    }

    public static function depths(): iterable
    {
        // The child class shares the counter of its parent.
        yield 'limited' => [['enable_max_depth' => true], '{"id":1,"next":{"id":2,"next":{"id":3}},"items":[{"id":5,"next":null}]}'];
        yield 'a level is already counted' => [['enable_max_depth' => true, 'depth_SerializerLevel::next' => 1], '{"id":1,"next":{"id":2},"items":[{"id":5}]}'];
        yield 'not enabled' => [['enable_max_depth' => false], '{"id":1,"next":{"id":2,"next":{"id":3,"next":{"id":4,"next":null,"items":[]},"items":[]},"items":[]},"items":[{"id":5,"next":null,"items":[{"id":6,"next":null,"items":[]}]}]}'];
    }

    public function testAGetterThatIsTooDeepIsNotCalled()
    {
        $serializer = self::serializer();
        $object = new SerializerCounted($next = new SerializerCounted(new SerializerCounted()));
        for ($i = 1; $i < 5; ++$i) {
            self::assertSame(['next' => []], $serializer->normalize($object, null, ['enable_max_depth' => true, 'ignored_attributes' => ['calls']]));
            self::assertSame([$i, 0], [$object->calls, $next->calls]);
        }
    }

    public function testExistingObjectsReceiveTheValues()
    {
        $serializer = self::serializer();
        $context = ['deep_object_to_populate' => true];
        for ($i = 0; $i < 4; ++$i) {
            $root = new SerializerLevel(1);
            $root->next = $next = new SerializerLevel(2);
            $next->next = $last = new SerializerSubLevel(3);
            $data = ['next' => ['id' => 20, 'next' => ['id' => 30, 'next' => ['id' => 40]]]];
            self::assertSame($root, $serializer->denormalize($data, SerializerLevel::class, null, $context + ['object_to_populate' => $root]));
            self::assertSame([1, 20, 30, 40], [$root->id, $next->id, $last->id, $last->next->id]);
            self::assertSame([$next, $last], [$root->next, $next->next]);

            $serializer->denormalize($data, SerializerLevel::class, null, ['object_to_populate' => $root]);
            self::assertNotSame($next, $root->next);
        }
    }

    public function testListsAreReplaced()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $root = new SerializerLevel(1);
            $root->items = [$item = new SerializerLevel(2)];
            $serializer->denormalize(['items' => [['id' => 3]]], SerializerLevel::class, null, ['object_to_populate' => $root, 'deep_object_to_populate' => true]);
            self::assertSame(2, $item->id);
            self::assertCount(1, $root->items);
        }
    }

    public function testEveryArgumentIsRequired()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            self::assertNull($serializer->denormalize(['id' => 1], SerializerRequired::class)->name);
            self::assertSame('a', $serializer->denormalize(['id' => 1, 'name' => 'a'], SerializerRequired::class, null, ['require_all_properties' => true])->name);
            try {
                $serializer->denormalize(['id' => 1], SerializerRequired::class, null, ['require_all_properties' => true]);
                self::fail('The name is missing.');
            } catch (MissingConstructorArgumentsException $e) {
                self::assertSame(['name'], $e->getMissingConstructorArguments());
            }
        }
    }

    private static function serializer(): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([new ObjectNormalizer($factory, null, null, new ReflectionExtractor())], [new JsonEncoder()]);
    }
}

class SerializerLevel
{
    public int $id;
    #[MaxDepth(2)]
    public ?self $next = null;
    #[MaxDepth(1)]
    public array $items = [];

    public function __construct(int $id = 0)
    {
        $this->id = $id;
    }
}

final class SerializerSubLevel extends SerializerLevel
{
}

final class SerializerCounted
{
    public int $calls = 0;

    public function __construct(private ?self $next = null)
    {
    }

    #[MaxDepth(1)]
    public function getNext(): ?self
    {
        ++$this->calls;

        return $this->next;
    }
}

final class SerializerRequired
{
    public function __construct(public int $id, public ?string $name, public string $unit = 'kg')
    {
    }
}
