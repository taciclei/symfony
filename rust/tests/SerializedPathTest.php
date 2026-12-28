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
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class SerializedPathTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $converter = new MetadataAwareNameConverter($factory);
        $box = new class implements NormalizerInterface {
            public function normalize(mixed $data, ?string $format = null, array $context = []): ArrayObject
            {
                return new ArrayObject(['kept' => 1]);
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof PathBox;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [PathBox::class => true];
            }
        };
        $this->serializer = new Serializer([$box, new ArrayDenormalizer(), new ObjectNormalizer($factory, $converter, propertyTypeExtractor: new ReflectionExtractor())]);
    }

    public function testPathsShareTheirKeys()
    {
        $expected = ['meta' => ['views' => 1, 'by' => ['name' => 'Ann']], 'title' => 'T', 'tags' => [1 => 'b'], 'top' => null];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, $this->serializer->normalize(new PathArticle()));
            self::assertSame([$expected, $expected], $this->serializer->normalize([new PathArticle(), new PathArticle()]));
        }
        unset($expected['top']);
        self::assertSame($expected, $this->serializer->normalize(new PathArticle(), null, ['skip_null_values' => true]));
    }

    public function testAPathExtendsTheValueOfAProperty()
    {
        $data = new PathOverlap();
        $values = $data->meta = ['z' => 1, 'v' => null];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['meta' => ['z' => 1, 'v' => 2]], $this->serializer->normalize($data));
        }
        self::assertSame($values, $data->meta);
    }

    public function testAPathExtendsAnObject()
    {
        $data = new PathOverlap();
        $data->meta = new PathBox();
        for ($i = 0; $i < 3; ++$i) {
            $meta = $this->serializer->normalize($data)['meta'];
            self::assertInstanceOf(ArrayObject::class, $meta);
            self::assertSame(['kept' => 1, 'v' => 2], $meta->getArrayCopy());
        }
    }

    public function testAValueInTheWayIsReported()
    {
        $data = new PathOverlap();
        foreach ([[['v' => 0], LogicException::class, 'The element you are trying to set is already populated: "[meta][v]".'], [5, UnexpectedTypeException::class, 'PropertyAccessor requires a graph of objects or arrays to operate on, but it found type "integer" while trying to traverse path "[meta][v]" at property "v".']] as [$meta, $class, $message]) {
            $data->meta = $meta;
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $this->serializer->normalize($data);
                    self::fail('The path is not free.');
                } catch (LogicException|UnexpectedTypeException $e) {
                    self::assertSame([$class, $message], [$e::class, $e->getMessage()]);
                }
            }
        }
    }

    public function testThePathDependsOnTheGroups()
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['short' => ['n' => 1]], $this->serializer->normalize(new PathGroups(), null, ['groups' => ['short']]));
            self::assertSame(['long' => 1], $this->serializer->normalize(new PathGroups(), null, ['groups' => ['long']]));
        }
    }

    public function testValuesAreReadAtTheirPaths()
    {
        $data = ['title' => 'New', 'meta' => ['by' => ['name' => null], 'views' => 5, 'other' => 1], 'tags' => ['a', 'c'], 'top' => 9];
        for ($i = 0; $i < 3; ++$i) {
            $article = $this->serializer->denormalize($data, PathArticle::class);
            self::assertSame(['views' => 5, 'title' => 'New', 'author' => null, 'tag' => 'c', 'first' => 9], (array) $article);
        }
    }

    public function testMissingValuesKeepTheirDefaults()
    {
        foreach ([[], ['meta' => []], ['meta' => ['by' => ['age' => 3]], 'tags' => ['a']]] as $data) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertEquals(new PathArticle(), $this->serializer->denormalize($data, PathArticle::class));
            }
        }
    }

    public function testAPathReplacesAKeyWithTheSameName()
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(5, $this->serializer->denormalize(['views' => 4, 'meta' => ['views' => 5]], PathArticle::class)->views);
            self::assertSame(4, $this->serializer->denormalize(['views' => 4], PathArticle::class)->views);
        }
    }

    public function testAPathThroughAScalarIsRejected()
    {
        for ($i = 0; $i < 3; ++$i) {
            try {
                $this->serializer->denormalize(['meta' => 5], PathArticle::class);
                self::fail('The path goes through an integer.');
            } catch (UnexpectedTypeException $e) {
                self::assertStringContainsString('"integer" while trying to traverse path "[meta][views]" at property "views"', $e->getMessage());
            }
        }
    }

    public function testAReferenceOnAPathGoesToPhp()
    {
        for ($i = 0; $i < 3; ++$i) {
            $by = ['name' => 'Bob', 'age' => 3];
            $meta = ['views' => 5, 'by' => &$by];
            $this->serializer->denormalize(['meta' => $meta], PathArticle::class);
            // PHP removes the value that it reads through the reference.
            self::assertSame(['age' => 3], $by);
        }
    }

    public function testTheOtherKeysOfAPathAreExtra()
    {
        $context = ['allow_extra_attributes' => false];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(5, $this->serializer->denormalize(['meta' => ['views' => 5]], PathArticle::class, null, $context)->views);
            try {
                $this->serializer->denormalize(['meta' => ['views' => 5, 'other' => 1]], PathArticle::class, null, $context);
                self::fail('A key is unknown.');
            } catch (ExtraAttributesException $e) {
                self::assertSame(['meta'], $e->getExtraAttributes());
            }
        }
    }

    public function testConstructorArgumentsAndTheirErrors()
    {
        $context = ['collect_denormalization_errors' => true];
        for ($i = 0; $i < 3; ++$i) {
            $point = $this->serializer->denormalize(['at' => ['x' => 1, 'y' => 2]], PathPoint::class);
            self::assertSame([1, 2], [$point->x, $point->y]);
            try {
                $this->serializer->denormalize(['at' => ['y' => 2]], PathPoint::class);
                self::fail('An argument is missing.');
            } catch (MissingConstructorArgumentsException $e) {
                self::assertSame(['x'], $e->getMissingConstructorArguments());
            }
            try {
                $this->serializer->denormalize([['at' => ['x' => 1, 'y' => 'b']], ['at' => ['y' => 2]]], PathPoint::class.'[]', null, $context);
                self::fail('Two arguments are invalid.');
            } catch (PartialDenormalizationException $e) {
                self::assertSame(['[0].y', '[1].x'], array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors()));
            }
        }
    }

    public function testANameAndAPathOnOnePropertyAreRejected()
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['p' => ['q' => 1]], $this->serializer->normalize(new PathAndName()));
            self::assertSame(1, $this->serializer->denormalize([], PathAndName::class)->value);
            try {
                $this->serializer->denormalize(['p' => ['q' => 2]], PathAndName::class);
                self::fail('The attributes are incompatible.');
            } catch (LogicException $e) {
                self::assertSame('Found SerializedName and SerializedPath attributes on property "value" of class "PathAndName".', $e->getMessage());
            }
        }
    }

    public function testTheConverterErrorComesAfterTheObjectIsUsed()
    {
        // The normalizer itself has no metadata, so only the converter sees the conflict.
        $converter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
        $serializer = new Serializer([new ObjectNormalizer(null, $converter, propertyTypeExtractor: new ReflectionExtractor())]);
        $data = new PathConflict();
        foreach (['read' => static fn () => $serializer->normalize($data), 'created' => static fn () => $serializer->denormalize(['value' => 2], PathConflict::class)] as $event => $operation) {
            for ($i = 0; $i < 4; ++$i) {
                PathConflict::$events = [];
                try {
                    $operation();
                    self::fail('The attributes are incompatible.');
                } catch (LogicException $e) {
                    self::assertSame('Found SerializedName and SerializedPath attributes on property "value" of class "PathConflict".', $e->getMessage());
                }
                self::assertSame([$event], PathConflict::$events);
            }
        }
    }

    public function testTwoPropertiesWithOnePathAreRejected()
    {
        for ($i = 0; $i < 3; ++$i) {
            try {
                $this->serializer->denormalize([], PathTwice::class);
                self::fail('The path is ambiguous.');
            } catch (LogicException $e) {
                self::assertSame('Duplicate serialized path: "p,q" used for properties "first" and "second".', $e->getMessage());
            }
        }
    }
}

class PathArticle
{
    #[SerializedPath('[meta][views]')]
    public int $views = 1;
    public string $title = 'T';
    #[SerializedPath('[meta][by][name]')]
    public ?string $author = 'Ann';
    #[SerializedPath('[tags][1]')]
    public string $tag = 'b';
    #[SerializedPath('[top]')]
    public ?int $first = null;
}

class PathOverlap
{
    public mixed $meta = null;
    #[SerializedPath('[meta][v]')]
    public int $value = 2;
}

class PathBox
{
}

class PathGroups
{
    #[Groups(['short', 'long'])]
    #[SerializedPath('[short][n]', groups: ['short'])]
    #[SerializedPath('[long]', groups: ['long'])]
    public int $number = 1;
}

class PathPoint
{
    public function __construct(
        #[SerializedPath('[at][x]')]
        public readonly int $x,
        #[SerializedPath('[at][y]')]
        public readonly int $y,
    ) {
    }
}

class PathAndName
{
    #[SerializedName('named')]
    #[SerializedPath('[p][q]')]
    public int $value = 1;
}

class PathConflict
{
    public static array $events = [];

    #[SerializedName('named')]
    #[SerializedPath('[p][q]')]
    private int $value = 1;

    public function __construct()
    {
        self::$events[] = 'created';
    }

    public function getValue(): int
    {
        self::$events[] = 'read';

        return $this->value;
    }

    public function setValue(int $value): void
    {
        self::$events[] = 'written';
        $this->value = $value;
    }
}

class PathTwice
{
    #[SerializedPath('[p][q]')]
    public int $first = 1;
    #[SerializedPath('[p][q]')]
    public int $second = 1;
}
