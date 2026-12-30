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
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\Serializer\Encoder\ChainEncoder;
use Symfony\Component\Serializer\Encoder\ContextAwareEncoderInterface;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\NormalizationAwareInterface;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Encoder\YamlEncoder;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class KnownAnswerTest extends TestCase
{
    public function testLazyPathsAreInitializedBeforeTheyAreRead()
    {
        $data = (object) ['a.b' => 1, 'a' => (object) ['b' => 2]];
        $class = new ReflectionClass(PropertyPath::class);
        $child = new ReflectionClass(ChildPath::class);
        foreach ([new PropertyAccessor(), new PropertyAccessor(wildcardReads: true)] as $accessor) {
            self::assertSame(1, $accessor->getValue($data, 'a.b'));
            self::assertSame(1, $accessor->getValue($data, $class->newLazyGhost(static fn ($path) => $path->__construct('a.b'))));
            self::assertSame(1, $accessor->getValue($data, $class->newLazyProxy(static fn () => new PropertyPath('a.b'))));
            self::assertSame(1, $accessor->getValue($data, $child->newLazyGhost(static fn ($path) => $path->__construct('a.b'))));
            self::assertSame(2, $accessor->getValue(['k' => $data], $class->newLazyGhost(static fn ($path) => $path->__construct('[k].a.b'))));
        }
    }

    public function testAPathWithoutTextKeepsItsError()
    {
        $path = (new ReflectionClass(ChildPath::class))->newInstanceWithoutConstructor();
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$pathAsString must not be accessed before initialization');
        (new PropertyAccessor())->getValue(new KnownValues(), $path);
    }

    public function testValuesThatHaveAMeaningForTheAccessor()
    {
        $accessor = new PropertyAccessor();
        $data = new KnownValues();
        $data->number = \PHP_INT_MIN;
        $data->accessor = $accessor;
        $data->self = $data;
        for ($i = 0; $i < 3; ++$i) {
            foreach (['number' => \PHP_INT_MIN, 'accessor' => $accessor, 'self' => $data] as $name => $expected) {
                self::assertSame($expected, $accessor->getValue($data, $name));
                self::assertSame($expected, $accessor->getValue($data, 'self.'.$name));
                self::assertSame($expected, $accessor->getValue(['k' => $data], "[k].$name"));
                self::assertSame($expected, $accessor->getValue((object) ['a' => $expected], 'a'));
            }
            self::assertSame($i + 1, $accessor->getValue($data, 'self.count'));
            foreach (['missing', 'missing.a', '[a]'] as $path) {
                $error = null;
                try {
                    $accessor->getValue($accessor, $path);
                } catch (NoSuchPropertyException|NoSuchIndexException $error) {
                }
                self::assertNotNull($error);
            }
        }
    }

    public function testLongNamesAndLazyObjects()
    {
        $accessor = new PropertyAccessor();
        $data = new KnownValues();
        $lazy = (new ReflectionClass(KnownValues::class))->newLazyProxy(static fn () => new KnownValues());
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame($i, $accessor->getValue($data, 'theNumberOfCallsOfAMethodWithAVeryLongName'));
            self::assertSame($i, $accessor->getValue($lazy, 'count'));
            self::assertSame(5, $accessor->getValue($lazy, 'number'));
        }
    }

    #[DataProvider('provideEncoders')]
    public function testEncodersOfJson(Closure $encoders, ?string $expected, bool $normalizes = true)
    {
        $encoders = $encoders();
        for ($i = 0; $i < 3; ++$i) {
            $serializer = new Serializer([new ObjectNormalizer()], $encoders);
            if ($i > 1) {
                $serializer->normalize(new KnownItem(), 'json');
            }
            foreach ([[new KnownItem(), '{"value":1}'], [[new KnownItem()], '[{"value":1}]'], [\NAN, null], [5, '5'], [null, 'null'], [[], '[]']] as [$data, $json]) {
                try {
                    $result = $serializer->serialize($data, 'json');
                } catch (UnsupportedFormatException) {
                    $result = 'unsupported';
                } catch (Throwable $e) {
                    $result = $e::class;
                }
                if (null === $expected) {
                    self::assertSame('unsupported', $result);
                } elseif (null === $json) {
                    self::assertStringContainsString('Exception', $result);
                } else {
                    self::assertSame($normalizes ? $expected.$json : 'raw '.get_debug_type($data), $result);
                }
            }
        }
    }

    public static function provideEncoders(): iterable
    {
        yield 'first' => [static fn () => [new JsonEncoder()], ''];
        yield 'after those of other formats' => [static fn () => [new XmlEncoder(), new CsvEncoder(), 'json' => new JsonEncoder()], ''];
        yield 'child' => [static fn () => [new XmlEncoder(), new ChildEncoder()], 'child '];
        yield 'child before' => [static fn () => [new ChildEncoder(), new JsonEncoder()], 'child '];
        yield 'depends on the context' => [static fn () => [new ContextEncoder(), new JsonEncoder()], ''];
        yield 'raw' => [static fn () => [new RawChildEncoder(), new JsonEncoder()], '', false];
        yield 'nested' => [static fn () => [new ChainEncoder([new ChildEncoder()])], 'child '];
        yield 'lazy' => [static fn () => [(new ReflectionClass(JsonEncoder::class))->newLazyGhost(static fn ($encoder) => $encoder->__construct())], ''];
        yield 'none' => [static fn () => [new XmlEncoder(), new CsvEncoder()], null];
        yield 'empty' => [static fn () => [], null];
    }

    public function testYamlEncodersDoNotHideTheEncoderOfJson()
    {
        $serializer = new Serializer([], [(new ReflectionClass(YamlEncoder::class))->newInstanceWithoutConstructor(), new JsonEncoder()]);
        self::assertSame('[1]', $serializer->serialize([1], 'json'));
        self::assertSame('[1]', $serializer->serialize([1], 'json'));
    }

    public function testNewNamesUseTheKeysOfPhp()
    {
        $converter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
        foreach ([[], ['groups' => ['a', 1.5]], ['groups' => 'a', 'enable_default_groups' => true], ['enable_default_groups' => 0]] as $context) {
            foreach (['value', 'other', 'value'] as $name) {
                self::assertSame($name, $converter->normalize($name, KnownItem::class, 'json', $context));
            }
            $key = KnownItem::class.hash('xxh128', serialize($context['groups'] ?? []).serialize($context['enable_default_groups'] ?? false));
            self::assertSame(['value' => false, 'other' => false], (new ReflectionProperty($converter, 'normalizeCache'))->getValue($converter)[$key]);
        }
    }
}

class ChildPath extends PropertyPath
{
}

class KnownItem
{
    public $value = 1;
}

class KnownValues
{
    public $number = 5;
    public $accessor;
    public $self;
    private int $calls = 0;

    public function getCount(): int
    {
        return ++$this->calls;
    }

    public function getTheNumberOfCallsOfAMethodWithAVeryLongName(): int
    {
        return ++$this->calls;
    }
}

class ChildEncoder extends JsonEncoder
{
    public function encode(mixed $data, string $format, array $context = []): string
    {
        return 'child '.parent::encode($data, $format, $context);
    }
}

class RawChildEncoder extends JsonEncoder implements NormalizationAwareInterface
{
    public function encode(mixed $data, string $format, array $context = []): string
    {
        return is_float($data) ? throw new DomainException('A number.') : 'raw '.get_debug_type($data);
    }
}

class ContextEncoder implements ContextAwareEncoderInterface
{
    public function supportsEncoding(string $format, array $context = []): bool
    {
        return false;
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        return '';
    }
}
