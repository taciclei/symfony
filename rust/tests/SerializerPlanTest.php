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
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyInfo\Attribute\WithAccessors;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyReadInfo;
use Symfony\Component\PropertyInfo\PropertyReadInfoExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;
use Symfony\Component\PropertyInfo\PropertyWriteInfoExtractorInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * What a serializer must not do with the plans that it reuses. Each test repeats
 * its calls, because only the next ones use a plan.
 */
final class SerializerPlanTest extends TestCase
{
    public function testAnExtractorChoosesTheMethods()
    {
        $extractor = new class implements PropertyReadInfoExtractorInterface, PropertyWriteInfoExtractorInterface {
            public function getReadInfo(string $class, string $property, array $context = []): ?PropertyReadInfo
            {
                return new PropertyReadInfo(PropertyReadInfo::TYPE_METHOD, 'asEuros', PropertyReadInfo::VISIBILITY_PUBLIC, false, false);
            }

            public function getWriteInfo(string $class, string $property, array $context = []): ?PropertyWriteInfo
            {
                return new PropertyWriteInfo(PropertyWriteInfo::TYPE_METHOD, 'fromEuros', PropertyWriteInfo::VISIBILITY_PUBLIC, false);
            }
        };
        $this->assertEuros(SerializerPlanPrice::class, new PropertyAccessor(readInfoExtractor: $extractor, writeInfoExtractor: $extractor));
    }

    public function testAnAttributeChoosesTheMethods()
    {
        $this->assertEuros(SerializerPlanAttributePrice::class, null);
    }

    public function testOtherPrefixesChooseTheMethods()
    {
        $extractor = new ReflectionExtractor(['store'], ['fetch'], ['attach', 'detach']);
        $accessor = new PropertyAccessor(readInfoExtractor: $extractor, writeInfoExtractor: $extractor);
        $serializer = new Serializer([new ObjectNormalizer(null, null, $accessor)]);
        for ($i = 0; $i < 4; ++$i) {
            $box = $serializer->denormalize(['tags' => ['a', 'b'], 'name' => 'x'], SerializerPlanBox::class);
            self::assertSame(['attached a', 'attached b'], $box->tags);
            self::assertSame('stored x', $box->name);
            self::assertSame(['tags' => ['attached a', 'attached b'], 'name' => 'fetched stored x'], $serializer->normalize($box));
        }
    }

    private function assertEuros(string $class, ?PropertyAccessor $accessor): void
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, $accessor)]);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['amount' => 12.5], $serializer->normalize(new $class()));
            self::assertSame(1200, $serializer->denormalize(['amount' => 12], $class)->amount);
        }
        self::assertSame([['amount' => 12.5], ['amount' => 12.5]], $serializer->normalize([new $class(), new $class()]));
    }

    public function testADefaultValueIsOnlyEvaluatedWhenTheArgumentIsMissing()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        for ($i = 0; $i < 4; ++$i) {
            self::assertNull($serializer->denormalize(['stamp' => null], SerializerPlanLetter::class)->stamp);
            self::assertSame($i, SerializerPlanStamp::$created);
            self::assertInstanceOf(SerializerPlanStamp::class, $first = $serializer->denormalize([], SerializerPlanLetter::class)->stamp);
            self::assertSame($i + 1, SerializerPlanStamp::$created);
            self::assertNotSame($first, $last ?? null);
            $last = $first;
        }
        SerializerPlanStamp::$created = 0;
    }

    public function testADefaultValueCanFail()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(3, $serializer->denormalize(['size' => 3], SerializerPlanUnknown::class)->size);
            try {
                $serializer->denormalize([], SerializerPlanUnknown::class);
                self::fail('The constant does not exist.');
            } catch (Error $e) {
                self::assertSame('Undefined constant "SERIALIZER_PLAN_UNKNOWN"', $e->getMessage());
            }
        }
    }

    public function testADeprecatedDefaultValueIsReportedEachTime()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $messages = [];
        set_error_handler(static function (int $type, string $message) use (&$messages) {
            $messages[] = $message;

            return true;
        });
        try {
            for ($i = 0; $i < 4; ++$i) {
                self::assertSame(1, $serializer->denormalize(['price' => 1], SerializerPlanOrder::class)->price);
            }
            self::assertSame([], $messages);
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame(4, $serializer->denormalize([], SerializerPlanOrder::class)->price);
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame(array_fill(0, 3, 'Constant SerializerPlanOrder::OLD is deprecated'), $messages);
    }

    public function testAnUnusedDefaultValueDoesNotLoadItsClass()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $asked = [];
        spl_autoload_register($load = static function (string $class) use (&$asked) { $asked[] = $class; });
        try {
            for ($i = 0; $i < 4; ++$i) {
                self::assertSame(1, $serializer->denormalize(['price' => 1], SerializerPlanLazy::class)->price);
            }
        } finally {
            spl_autoload_unregister($load);
        }
        self::assertNotContains('SerializerPlanMissing', $asked);
    }

    public function testTheCacheOfTheAccessorChoosesTheMethods()
    {
        $extractor = $this->createStub(PropertyReadInfoExtractorInterface::class);
        $extractor->method('getReadInfo')->willReturn(new PropertyReadInfo(PropertyReadInfo::TYPE_METHOD, 'asEuros', PropertyReadInfo::VISIBILITY_PUBLIC, false, false));
        $writer = $this->createStub(PropertyWriteInfoExtractorInterface::class);
        $writer->method('getWriteInfo')->willReturn(new PropertyWriteInfo(PropertyWriteInfo::TYPE_METHOD, 'fromEuros', PropertyWriteInfo::VISIBILITY_PUBLIC, false));
        $price = new SerializerPlanPrice();
        $pool = new ArrayAdapter();
        $first = new PropertyAccessor(cacheItemPool: $pool, readInfoExtractor: $extractor, writeInfoExtractor: $writer);
        $first->setValue($price, 'amount', $first->getValue($price, 'amount'));
        $this->assertEuros(SerializerPlanPrice::class, new PropertyAccessor(cacheItemPool: $pool));

        $accessor = new PropertyAccessor(cacheItemPool: new ArrayAdapter());
        $serializer = new Serializer([new ObjectNormalizer(null, null, $accessor)]);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['amount' => 12], $serializer->normalize($serializer->denormalize(['amount' => 12], SerializerPlanPrice::class)));
        }
    }

    public function testTheConstructorChoosesTheTypesWithoutAnExtractor()
    {
        $serializer = new Serializer([new DateTimeNormalizer(), new BackedEnumNormalizer(), new ObjectNormalizer()]);
        $data = ['size' => '3', 'label' => 4, 'state' => 'on', 'date' => '2026-01-02T00:00:00+00:00', 'parcel' => ['weight' => 2], 'free' => ['a' => 1]];
        for ($i = 0; $i < 4; ++$i) {
            $box = $serializer->denormalize($data, SerializerPlanUntyped::class);
            self::assertSame([3, '4', SerializerPlanState::On, ['a' => 1]], [$box->size, $box->label, $box->state, $box->free]);
            self::assertSame('2026-01-02', $box->date->format('Y-m-d'));
            self::assertSame(2, $box->parcel->weight);
            // The object that misses an argument is optional here.
            self::assertNull($serializer->denormalize(['parcel' => []] + $data, SerializerPlanUntyped::class)->parcel);
            try {
                $serializer->denormalize(['size' => 'x'] + $data, SerializerPlanUntyped::class);
                self::fail('The size is not a number.');
            } catch (TypeError $e) {
                self::assertStringContainsString('must be of type int, string given', $e->getMessage());
            }
            try {
                $serializer->denormalize(['call' => []], SerializerPlanClosure::class);
                self::fail('Nothing can create a closure.');
            } catch (RuntimeException $e) {
                self::assertSame('Could not determine the class of the parameter "call".', $e->getMessage());
                self::assertInstanceOf(ReflectionException::class, $e->getPrevious());
            }
        }
        SerializerPlanStamp::$created = 0;
    }

    public function testAWrongMappingIsReportedAfterTheConstructor()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize(['a' => 'x', 'b' => 1], SerializerPlanWrong::class);
                self::fail('The value of "a" has a wrong type.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame('a', $e->getPath());
            }
            self::assertSame($i + 1, SerializerPlanWrong::$created);
        }
        SerializerPlanWrong::$created = 0;
    }

    #[DataProvider('inputs')]
    public function testOtherDefaultValues(array $data, array $expected)
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame($expected, get_object_vars($serializer->denormalize($data, SerializerPlanDefaults::class)));
        }
    }

    public static function inputs(): iterable
    {
        $default = ['name' => 'new name', 'flags' => 5, 'list' => [1, 'a'], 'suit' => SerializerPlanSuit::Hearts];
        yield 'missing' => [[], $default];
        yield 'partial' => [['flags' => 1], array_replace($default, ['flags' => 1])];
        yield 'given' => [['name' => 'a', 'flags' => 2, 'list' => []], array_replace($default, ['name' => 'a', 'flags' => 2, 'list' => []])];
    }

    public function testErrorsAreCollectedWithADefaultValue()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $context = ['collect_denormalization_errors' => true];
        for ($i = 0; $i < 4; ++$i) {
            try {
                $serializer->denormalize([], SerializerPlanParcel::class, null, $context);
                self::fail('The weight is missing.');
            } catch (PartialDenormalizationException $e) {
                self::assertCount(1, $e->getErrors());
            }
            try {
                $serializer->denormalize([], SerializerPlanParcel::class);
                self::fail('The weight is missing.');
            } catch (MissingConstructorArgumentsException $e) {
                self::assertSame(['weight'], $e->getMissingConstructorArguments());
            }
        }
        SerializerPlanStamp::$created = 0;
    }

    public function testManyGroupsDoNotFillTheMemory()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));
        $serializer = new Serializer([$normalizer]);
        $plans = new ReflectionProperty(Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer::class, 'normalizationPlans');
        for ($i = 0; $i < 2600; ++$i) {
            $context = ['groups' => ['other', 'group'.$i % 1300]];
            $expected = $i % 1300 ? [] : ['name' => 'a'];
            self::assertSame($expected, $serializer->normalize(new SerializerPlanGroup(), null, $context));
            self::assertSame(['both' => 'b'], $serializer->normalize(new SerializerPlanGroup(), null, ['groups' => ['both']]));
            self::assertSame($i % 1300 ? 'a' : 'c', $serializer->denormalize(['name' => 'c'], SerializerPlanGroup::class, null, $context)->name);
            self::assertLessThanOrEqual(1001, count($plans->getValue($normalizer)));
        }
    }
}

class SerializerPlanPrice
{
    public $amount = 1250;

    public function asEuros(): float
    {
        return $this->amount / 100;
    }

    public function fromEuros($value): void
    {
        $this->amount = (int) ($value * 100);
    }
}

final class SerializerPlanAttributePrice extends SerializerPlanPrice
{
    #[WithAccessors(getter: 'asEuros', setter: 'fromEuros')]
    public $amount = 1250;
}

final class SerializerPlanBox
{
    public array $tags = [];
    public string $name = '';

    public function attachTag(string $tag): void
    {
        $this->tags[] = 'attached '.$tag;
    }

    public function detachTag(string $tag): void
    {
    }

    public function fetchName(): string
    {
        return 'fetched '.$this->name;
    }

    public function storeName(string $name): void
    {
        $this->name = 'stored '.$name;
    }
}

final class SerializerPlanStamp
{
    public static int $created = 0;

    public function __construct()
    {
        ++self::$created;
    }
}

final class SerializerPlanLetter
{
    public function __construct(public ?SerializerPlanStamp $stamp = new SerializerPlanStamp())
    {
    }
}

final class SerializerPlanParcel
{
    public function __construct(public int $weight, public ?SerializerPlanStamp $stamp = new SerializerPlanStamp())
    {
    }
}

final class SerializerPlanUnknown
{
    public function __construct(public int $size = \SERIALIZER_PLAN_UNKNOWN)
    {
    }
}

final class SerializerPlanOrder
{
    #[Deprecated]
    public const OLD = 4;

    public function __construct(public int $price = self::OLD)
    {
    }
}

enum SerializerPlanState: string
{
    case On = 'on';
}

final class SerializerPlanUntyped
{
    public function __construct(
        public int $size,
        public string $label,
        public SerializerPlanState $state,
        public DateTimeImmutable $date,
        public ?SerializerPlanParcel $parcel,
        public $free = null,
    ) {
    }
}

final class SerializerPlanClosure
{
    public function __construct(public Closure $call)
    {
    }
}

final class SerializerPlanLazy
{
    public function __construct(public int $price = SerializerPlanMissing::PRICE)
    {
    }
}

final class SerializerPlanWrong
{
    public static int $created = 0;
    public int $a = 0;
    #[WithAccessors(setter: 'absent')]
    public int $b = 0;

    public function __construct()
    {
        ++self::$created;
    }
}

enum SerializerPlanSuit
{
    case Hearts;
}

final class SerializerPlanDefaults
{
    private const ONE = 1;
    private const FOUR = 4;

    public function __construct(
        public string $name = 'new name',
        public int $flags = self::ONE | self::FOUR,
        public array $list = [self::ONE, 'a'],
        public SerializerPlanSuit $suit = SerializerPlanSuit::Hearts,
    ) {
    }
}

final class SerializerPlanGroup
{
    #[Groups(['group0'])]
    public string $name = 'a';
    #[Groups(['both'])]
    public string $both = 'b';
}
