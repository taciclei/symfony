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
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Exception\LogicException;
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
