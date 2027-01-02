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
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Attributes that are written by setters, and by methods that add one item.
 */
final class SerializerMethodsTest extends TestCase
{
    public function testSettersReceiveTheValues()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize(['name' => 'a', 'size' => null, 'date' => '2027-01-02T00:00:00+00:00'], SerializerMethods::class);
            self::assertSame(['setName a', 'setSize NULL', 'setDate 2027'], $object->calls);
        }
    }

    public function testItemsAreAddedAndRemoved()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            $object = $serializer->denormalize(['tags' => ['a', 'b']], SerializerMethods::class);
            self::assertSame(['add a', 'add b'], $object->calls);

            $serializer->denormalize(['tags' => ['b', 'c']], SerializerMethods::class, null, ['object_to_populate' => $object]);
            self::assertSame(['add a', 'add b', 'remove a', 'add c'], $object->calls);

            $serializer->denormalize(['tags' => []], SerializerMethods::class, null, ['object_to_populate' => $object]);
            self::assertSame([], array_values($object->getTags()));
        }
    }

    public function testTheTypeErrorOfASetterIsReported()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize(['untyped' => 'text'], SerializerMethods::class);
                self::fail('The property is an integer.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame('Failed to denormalize attribute "untyped" value for class "SerializerMethods": Expected argument of type "int", "string" given at property path "untyped".', $e->getMessage());
                self::assertSame(['untyped', ['int'], 'string'], [$e->getPath(), $e->getExpectedTypes(), $e->getCurrentType()]);
            }
        }
    }

    public function testOtherErrorsAreNotChanged()
    {
        $serializer = self::serializer();
        foreach (['error' => DomainException::class, 'typeError' => TypeError::class] as $attribute => $class) {
            for ($i = 0; $i < 4; ++$i) {
                try {
                    $serializer->denormalize([$attribute => 'text'], SerializerMethods::class);
                    self::fail('The setter throws.');
                } catch (Throwable $e) {
                    self::assertSame([$class, 'own'], [$e::class, $e->getMessage()]);
                }
            }
        }
    }

    private static function serializer(): Serializer
    {
        return new Serializer([new DateTimeNormalizer(), new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
    }
}

final class SerializerMethods
{
    public array $calls = [];
    private array $tags = [];
    private int $number = 0;

    public function setName(string $name): void
    {
        $this->calls[] = 'setName '.$name;
    }

    public function setSize(?int $size): self
    {
        $this->calls[] = 'setSize '.var_export($size, true);

        return $this;
    }

    public function setDate(DateTimeImmutable $date): void
    {
        $this->calls[] = 'setDate '.$date->format('Y');
    }

    public function getTags(): array
    {
        return $this->tags;
    }

    public function addTag(string $tag): void
    {
        $this->calls[] = 'add '.$tag;
        $this->tags[] = $tag;
    }

    public function removeTag(string $tag): void
    {
        $this->calls[] = 'remove '.$tag;
        unset($this->tags[array_search($tag, $this->tags, true)]);
    }

    public function setUntyped($value): void
    {
        $this->number = $value;
    }

    public function setError($value): void
    {
        throw new DomainException('own');
    }

    public function setTypeError($value): void
    {
        throw new TypeError('own');
    }
}
