<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\RustTests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class NormalizerLookupTest extends TestCase
{
    #[TestWith(['json'])]
    #[TestWith(['1'])]
    #[TestWith(['-5'])]
    #[TestWith([''])]
    #[TestWith([null])]
    public function testFormatsAndNamedNormalizers(?string $format)
    {
        $date = new \DateTimeImmutable('2026-01-02T03:04:05Z');
        $value = new Node([2 => new Node($date), 'x' => [new Node(1), null]]);
        $expected = ['value' => [2 => ['value' => '2026-01-02T03:04:05+00:00'], 'x' => [['value' => 1], null]]];

        foreach ([self::serializer(), self::serializer('date', 'object')] as $serializer) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame($expected, $serializer->normalize($value, $format));
            }
        }
    }

    public function testTheLastOfTwoEqualNamesWins()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['name' => ['value' => 2], 'other' => 3], $serializer->normalize(new SameNames(new Node(1), new Node(2), 3)));
        }
    }

    public function testDeepArrays()
    {
        $serializer = self::serializer();
        $serializer->normalize(new Node([1]));
        $value = 1;
        for ($i = 0; $i < 1000; ++$i) {
            $value = [$value];
        }

        $result = $serializer->normalize(new Node($value))['value'];
        for ($i = 0; \is_array($result); ++$i) {
            $result = $result[0];
        }
        self::assertSame([1000, 1], [$i, $result]);
    }

    public function testClassNamesInAnotherEncoding()
    {
        eval('namespace '.__NAMESPACE__."; class Caf\xE9 { #[\\".SerializedName::class."('renamed')] public \$name = 1; }");
        $class = __NAMESPACE__."\\Caf\xE9";
        $serializer = self::serializer();

        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['renamed' => 1], $serializer->normalize(new $class()));
            self::assertSame(5, $serializer->denormalize(['renamed' => 5], $class)->name);
        }
    }

    private static function serializer(string|int $date = 0, string|int $object = 1): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([$date => new DateTimeNormalizer(), $object => new ObjectNormalizer($factory, new MetadataAwareNameConverter($factory))]);
    }
}

class Node
{
    public function __construct(public readonly mixed $value)
    {
    }
}

class SameNames
{
    public function __construct(
        #[SerializedName('name')]
        public readonly mixed $first,
        #[SerializedName('name')]
        public readonly mixed $second,
        public readonly mixed $other,
    ) {
    }
}
