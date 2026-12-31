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
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final class NormalizedAttributesTest extends TestCase
{
    public function testAKeptContextDoesNotChange()
    {
        $kept = [];
        $serializer = self::serializer(new ReadingNormalizer(), self::asking(static function ($value, $context) use (&$kept) {
            $kept[] = static fn () => [$value, $context['cache_key'], $context['mark']];
            $context['mark'] = 'changed';

            return false;
        }));
        for ($i = 0; $i < 2; ++$i) {
            $kept = [];
            self::assertSame(['a' => 1, 'b' => 'x', 'c' => null], $serializer->normalize((object) ['a' => 1, 'b' => 'x', 'c' => null], null, ['cache_key' => 'root', 'mark' => 'own']));
            self::assertSame([[1, 'root-a', 'own'], ['x', 'root-b', 'own'], [null, 'root-c', 'own']], array_map(static fn ($read) => $read(), \array_slice($kept, 1)));
        }
    }

    public function testASharedCacheKeyFollowsTheAttributes()
    {
        $keys = [];
        $serializer = self::serializer(new ReadingNormalizer(), self::asking(static function ($value, $context) use (&$keys) {
            $keys[] = $context['cache_key'];

            return false;
        }));
        $key = 'root';
        $serializer->normalize((object) ['a' => 1, 'b' => 2], null, ['cache_key' => &$key]);
        self::assertSame(['root', 'root-a', 'root-a-b'], $keys);
        self::assertSame('root-a-b', $key);
    }

    public function testNumericAndRepeatedNames()
    {
        $normalizer = new ReadingNormalizer();
        $serializer = self::serializer($normalizer);
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame([5 => 'five', '05' => 'text', -1 => [1]], $serializer->normalize((object) ['5' => 'five', '05' => 'text', '-1' => [1]]));
        }
        $normalizer->names = ['b', 'a', 'b'];
        self::assertSame(['b' => 2, 'a' => 1], $serializer->normalize((object) ['a' => 1, 'b' => 2], 'other'));
        self::assertSame(['read b', 'read a', 'read b'], \array_slice($normalizer->calls, -3));
    }

    public function testConvertedNamesCanBeNumericOrTheSame()
    {
        foreach ([[static fn ($name) => (string) \strlen($name), [1 => 2, 2 => 3]], [static fn () => 'same', ['same' => 3]]] as [$convert, $expected]) {
            $converter = $this->createStub(NameConverterInterface::class);
            $converter->method('normalize')->willReturnCallback($convert);
            $serializer = self::serializer(new ReadingNormalizer(null, $converter));
            for ($i = 0; $i < 2; ++$i) {
                self::assertSame($expected, $serializer->normalize((object) ['a' => 1, 'b' => 2, 'cc' => 3]));
            }
        }
    }

    public function testUninitializedAttributes()
    {
        $serializer = self::serializer($normalizer = new ReadingNormalizer());
        $item = (object) ['a' => 1, 'missing' => null, 'b' => 2];
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['a' => 1, 'b' => 2], $serializer->normalize($item));
        }
        $normalizer->calls = [];
        try {
            $serializer->normalize($item, null, ['skip_uninitialized_values' => false]);
            self::fail();
        } catch (UninitializedPropertyException $e) {
            self::assertSame('missing', $e->getMessage());
        }
        self::assertSame(['read a', 'read missing'], $normalizer->calls);
    }

    public function testAnErrorStopsTheLoopOnce()
    {
        $asked = [];
        $serializer = self::serializer($normalizer = new ReadingNormalizer(), self::asking(static function ($value) use (&$asked) {
            $asked[] = $value;

            return 2 === $value ? throw new DomainException('two') : false;
        }));
        $item = (object) ['a' => 1, 'b' => 2, 'c' => 3];
        for ($i = 0; $i < 2; ++$i) {
            $asked = $normalizer->calls = [];
            try {
                $serializer->normalize($item);
                self::fail();
            } catch (DomainException) {
            }
            self::assertSame([$item, 1, 2], $asked);
            self::assertSame(['read a', 'read b', 'read c'], $normalizer->calls);
        }
    }

    public function testTheSerializerCanChangeDuringTheLoop()
    {
        $other = new Serializer([self::asking(static fn () => true)]);
        $normalizer = new WatchedNormalizer();
        $serializer = self::serializer($normalizer);
        $serializer->normalize($item = (object) ['a' => 1, 'b' => 2]);
        $normalizer->onChild = static fn ($attribute) => 'a' === $attribute ? null : $normalizer->setSerializer($other);
        self::assertSame(['a' => 1, 'b' => 'asked'], $serializer->normalize($item));
    }

    public function testASerializerThatIsNotANormalizer()
    {
        $normalizer = new ReadingNormalizer();
        $normalizer->setSerializer($this->createStub(SerializerInterface::class));
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['a' => 1, 'b' => null], $normalizer->normalize((object) ['a' => 1, 'b' => null]));
        }
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot normalize attribute "b" because the injected serializer is not a normalizer.');
        $normalizer->normalize((object) ['a' => 1, 'b' => [1]]);
    }

    public function testTheTypeOfADiscriminatorMap()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $serializer = self::serializer(new ReadingNormalizer($factory, new MetadataAwareNameConverter($factory)));
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['kind' => 'cat', 'name' => 'Tom'], $serializer->normalize(new AttributesCat()));
            self::assertSame(['name' => 'Tom', 'kind' => 'cat'], $serializer->normalize(new AttributesCat(), null, ['groups' => ['named']]));
        }
    }

    public function testEmptyResults()
    {
        $serializer = self::serializer(new ReadingNormalizer());
        $item = (object) ['a' => null];
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame([], $serializer->normalize($item, null, ['skip_null_values' => true]));
            self::assertEquals(new ArrayObject(), $serializer->normalize($item, null, ['skip_null_values' => true, 'preserve_empty_objects' => true]));
        }
    }

    public function testDeepObjects()
    {
        $item = (object) ['level' => 0];
        for ($i = 1; $i < 200; ++$i) {
            $item = (object) ['level' => $i, 'next' => $item];
        }
        $value = self::serializer(new ReadingNormalizer())->normalize($item);
        for ($i = 199; $i > 0; --$i) {
            if ($i !== $value['level']) {
                break;
            }
            $value = $value['next'];
        }
        self::assertSame(['level' => 0], $value);
    }

    public function testFibersCanPauseTheLoop()
    {
        $serializer = self::serializer(new ReadingNormalizer(), self::asking(static function ($value) {
            Fiber::suspend($value);

            return false;
        }));
        $fibers = [];
        foreach ([1, 2] as $id) {
            $fibers[$id] = new Fiber(static fn () => $serializer->normalize((object) ['id' => $id, 'next' => (object) ['id' => -$id]]));
            $fibers[$id]->start();
        }
        while (!$fibers[1]->isTerminated() || !$fibers[2]->isTerminated()) {
            foreach ($fibers as $fiber) {
                $fiber->isTerminated() || $fiber->resume();
            }
        }
        self::assertSame(['id' => 1, 'next' => ['id' => -1]], $fibers[1]->getReturn());
        self::assertSame(['id' => 2, 'next' => ['id' => -2]], $fibers[2]->getReturn());
    }

    private static function serializer(ReadingNormalizer $normalizer, NormalizerInterface ...$others): Serializer
    {
        return new Serializer([...$others, $normalizer]);
    }

    private static function asking(Closure $supports): NormalizerInterface
    {
        return new class($supports) implements NormalizerInterface {
            public function __construct(private Closure $supports)
            {
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return ($this->supports)($data, $context);
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): string
            {
                return 'asked';
            }
        };
    }
}

#[DiscriminatorMap('kind', ['cat' => AttributesCat::class])]
interface AttributesAnimal
{
}

class AttributesCat implements AttributesAnimal
{
    #[Groups('named')]
    public string $name = 'Tom';
}

class ReadingNormalizer extends AbstractObjectNormalizer
{
    public array $calls = [];
    public ?array $names = null;

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return $this->names ?? array_map(strval(...), array_keys(get_object_vars($object)));
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        $this->calls[] = 'read '.$attribute;

        return 'missing' === $attribute ? throw new UninitializedPropertyException($attribute) : $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
    {
    }
}

class WatchedNormalizer extends ReadingNormalizer
{
    public ?Closure $onChild = null;

    protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
    {
        $this->onChild && ($this->onChild)($attribute);

        return parent::createChildContext($parentContext, $attribute, $format);
    }
}
