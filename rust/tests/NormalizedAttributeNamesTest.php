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
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;

final class NormalizedAttributeNamesTest extends TestCase
{
    public function testNamesThatAreIntegersStayText()
    {
        $converter = new class implements NameConverterInterface {
            public array $names = [];

            public function normalize($propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                $this->names[] = $propertyName;

                return '1'.$propertyName;
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return $propertyName;
            }
        };
        $serializer = new Serializer([$normalizer = new UntypedNamesNormalizer(null, $converter)]);
        for ($i = 0; $i < 2; ++$i) {
            $normalizer->names = $converter->names = [];
            self::assertSame([15 => 'five', '1-0' => 'zero'], $serializer->normalize((object) ['5' => 'five', '-0' => 'zero']));
            self::assertSame(['5', '-0'], $normalizer->names);
            self::assertSame(['5', '-0'], $converter->names);
        }
    }

    public function testATypePropertyCanBeAnInteger()
    {
        $resolver = $this->createStub(ClassDiscriminatorResolverInterface::class);
        $resolver->method('getMappingForMappedObject')->willReturn(new ClassDiscriminatorMapping('5', ['item' => stdClass::class]));
        $resolver->method('getTypeForMappedObject')->willReturn('item');
        $serializer = new Serializer([$normalizer = new UntypedNamesNormalizer(null, null, null, $resolver)]);
        for ($i = 0; $i < 2; ++$i) {
            $normalizer->names = [];
            self::assertSame([5 => 'item', 'a' => 1], $serializer->normalize((object) ['a' => 1]));
            self::assertSame(['a'], $normalizer->names);
        }
    }

    public function testAnErrorKeepsEachByteOfTheName()
    {
        $normalizer = new UntypedNamesNormalizer();
        $normalizer->setSerializer($this->createStub(SerializerInterface::class));
        foreach (["a\0b", "\xff", '5'] as $name) {
            try {
                $normalizer->normalize((object) [$name => [1]]);
                self::fail();
            } catch (LogicException $e) {
                self::assertSame('Cannot normalize attribute "'.$name.'" because the injected serializer is not a normalizer.', $e->getMessage());
            }
        }
    }

    public function testAContextThatPhpCreatedIsNotUsedAgain()
    {
        $normalizer = new UntypedNamesNormalizer();
        $contexts = [];
        $asking = new class(static function ($value, $context) use ($normalizer, &$contexts) {
            if (\is_int($value)) {
                $contexts[] = $context['attributes'] ?? null;
                $normalizer->select(null);
            }
        }) implements NormalizerInterface {
            public function __construct(private Closure $asked)
            {
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                ($this->asked)($data, $context);

                return false;
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): string
            {
                return '';
            }
        };
        $serializer = new Serializer([$asking, $normalizer]);
        for ($i = 0; $i < 2; ++$i) {
            $contexts = [];
            $normalizer->select(['a' => ['x'], 'b' => ['y']]);
            self::assertSame(['a' => 1, 'b' => 2], $serializer->normalize((object) ['a' => 1, 'b' => 2]));
            self::assertSame([['x'], null], $contexts);
        }
    }

    public function testAnUnsetSerializer()
    {
        $serializer = new Serializer([$normalizer = new UntypedNamesNormalizer()]);
        $serializer->normalize((object) ['a' => 1]);
        $normalizer->forget();
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$serializer must not be accessed before initialization');
        $serializer->normalize((object) ['a' => 1]);
    }
}

class UntypedNamesNormalizer extends AbstractObjectNormalizer
{
    public array $names = [];

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    public function select(?array $attributes): void
    {
        $this->defaultContext['attributes'] = $attributes;
    }

    public function forget(): void
    {
        unset($this->serializer);
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return array_map(strval(...), array_keys(get_object_vars($object)));
    }

    protected function getAttributeValue(object $object, $attribute, ?string $format = null, array $context = []): mixed
    {
        $this->names[] = $attribute;

        return $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
    {
    }
}
