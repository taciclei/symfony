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
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The options of a call that choose the attributes, or change how some objects
 * are written.
 */
final class SerializerOptionsTest extends TestCase
{
    #[DataProvider('selections')]
    public function testAttributesAreChosenAtEachLevel(array $context, string $expected)
    {
        $serializer = self::serializer();
        $root = new SerializerOptions('root');
        $root->child = new SerializerOptions('child');
        $root->child->child = new SerializerOptions('last');
        $root->others = [new SerializerOptions('other')];
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame($expected, $serializer->serialize($root, 'json', $context));
            self::assertSame($expected, json_encode($serializer->normalize($root, 'json', $context)));
            self::assertSame("[$expected,$expected]", $serializer->serialize([$root, $root], 'json', $context));
        }
    }

    public static function selections(): iterable
    {
        yield 'names' => [['attributes' => ['name', 'size']], '{"name":"root","size":1}'];
        yield 'a child' => [['attributes' => ['name', 'child' => ['size']]], '{"name":"root","child":{"size":1}}'];
        yield 'two levels of a class' => [['attributes' => ['child' => ['name', 'child' => ['size']]]], '{"child":{"name":"child","child":{"size":1}}}'];
        yield 'the whole child' => [['attributes' => ['others'], 'ignored_attributes' => ['child']], '{"others":[{"name":"other","size":1,"others":[]}]}'];
        yield 'a list' => [['attributes' => ['others' => ['name']]], '{"others":[{"name":"other"}]}'];
        yield 'nothing' => [['attributes' => []], '[]'];
        yield 'an empty object' => [['attributes' => ['child' => []], 'preserve_empty_objects' => true], '{"child":{}}'];
        yield 'an empty array' => [['attributes' => ['child' => []]], '{"child":[]}'];
        yield 'ignored at each level' => [['ignored_attributes' => ['size', 'others']], '{"name":"root","child":{"name":"child","child":{"name":"last","child":null}}}'];
        yield 'several options' => [['attributes' => ['name'], 'enable_max_depth' => true, 'circular_reference_handler' => static fn () => 'cycle'], '{"name":"root"}'];
    }

    public function testCallsDoNotShareTheirChoice()
    {
        $serializer = self::serializer();
        $object = new SerializerOptions('a');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['name' => 'a'], $serializer->normalize($object, null, ['attributes' => ['name']]));
            self::assertSame(['size' => 1], $serializer->normalize($object, null, ['attributes' => ['size']]));
            self::assertSame(['size' => 1, 'child' => null, 'others' => []], $serializer->normalize($object, null, ['ignored_attributes' => ['name']]));
            self::assertCount(4, $serializer->normalize($object));
        }
    }

    public function testCyclesAreGivenToTheHandler()
    {
        $serializer = self::serializer();
        $object = new SerializerOptions('a');
        $object->child = new SerializerOptions('b');
        $object->child->child = $object;
        $context = ['circular_reference_handler' => static fn (object $object) => 'cycle '.$object->name, 'ignored_attributes' => ['others', 'size']];
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('{"name":"a","child":{"name":"b","child":"cycle a"}}', $serializer->serialize($object, 'json', $context));
        }
        $object->child->child = null;
    }

    public function testTheDepthIsLimited()
    {
        $serializer = self::serializer();
        $object = new SerializerDepth(new SerializerDepth(new SerializerDepth(new SerializerDepth())));
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame('[{"next":{"next":[]}}]', $serializer->serialize([$object], 'json', ['enable_max_depth' => true]));
            self::assertSame('[{"next":{"next":{"next":{"next":null}}}}]', $serializer->serialize([$object], 'json', ['enable_max_depth' => false]));
        }
    }

    public function testOnlyTheChosenAttributesAreWritten()
    {
        $serializer = self::serializer();
        $data = ['name' => 'a', 'size' => 2, 'child' => ['name' => 'b', 'size' => 3, 'child' => ['name' => 'c', 'size' => 4]]];
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize($data, SerializerOptions::class, null, ['attributes' => ['name', 'child' => ['name', 'size', 'child' => ['name']]]]);
            self::assertSame(['a', 1, 'b', 3, 'c', 1], [$object->name, $object->size, $object->child->name, $object->child->size, $object->child->child->name, $object->child->child->size]);

            $object = $serializer->denormalize($data, SerializerOptions::class, null, ['ignored_attributes' => ['size']]);
            self::assertSame([1, 1], [$object->size, $object->child->child->size]);
        }
    }

    private static function serializer(): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([new ObjectNormalizer($factory, null, null, new ReflectionExtractor())], [new JsonEncoder()]);
    }
}

final class SerializerOptions
{
    public string $name;
    public int $size = 1;
    public ?self $child = null;
    /** @var self[] */
    public array $others = [];

    public function __construct(string $name)
    {
        $this->name = $name;
    }
}

final class SerializerDepth
{
    public function __construct(#[MaxDepth(2)] public ?self $next = null)
    {
    }
}
