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
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Exception\CircularReferenceException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\SharedClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\UnwrappingDenormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\TypeInfo\Type;

final class NormalizationPlanTest extends TestCase
{
    public function testGroupsNamesAndNestedObjects()
    {
        $data = self::item();
        $data->child = self::item();
        $data->list = ['k' => self::item(), 3 => null];
        $row = ['item_id' => 1, 'label' => 'x', 'child' => null, 'list' => [], 'at' => '2026'];
        $expected = ['child' => $row, 'list' => ['k' => $row, 3 => null]] + $row;
        $context = ['groups' => ['r'], 'datetime_format' => 'Y'];
        for ($i = 0; $i < 3; ++$i) {
            self::assertEquals($expected, self::serializer()->normalize($data, null, $context));
        }
        self::assertArrayNotHasKey('child', self::serializer()->normalize(self::item(), null, $context + ['skip_null_values' => true]));
        self::assertSame(['hidden' => 'h'], self::serializer()->normalize($data, null, ['groups' => 'w']));
    }

    public function testUninitializedPropertiesAreSkipped()
    {
        $data = self::item();
        unset($data->at);
        self::assertArrayNotHasKey('at', self::serializer()->normalize($data, null, ['groups' => ['r']]));
    }

    public function testCircularReferencesAreReported()
    {
        $data = self::item();
        $data->child = self::item();
        $data->child->child = $data;
        $this->expectException(CircularReferenceException::class);
        self::serializer()->normalize($data, null, ['groups' => ['r']]);
    }

    public function testAnotherNormalizerReceivesTheFullContext()
    {
        $spy = new class implements NormalizerInterface {
            public array $contexts = [];

            public function normalize(mixed $data, ?string $format = null, array $context = []): string
            {
                $this->contexts[] = $context;

                return 'spy';
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof ArrayObject;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [ArrayObject::class => true];
            }
        };
        $data = self::item();
        $data->child = self::item();
        $data->child->list = [new ArrayObject()];
        self::assertSame(['spy'], self::serializer($spy)->normalize($data, 'json', ['groups' => ['r']])['child']['list']);
        self::assertSame(['groups', '_read_attributes', 'cache_key', 'circular_reference_limit_counters'], array_keys($spy->contexts[0]));
        self::assertSame([spl_object_id($data) => 1, spl_object_id($data->child) => 1], $spy->contexts[0]['circular_reference_limit_counters']);
        self::assertStringEndsWith('-child-list', $spy->contexts[0]['cache_key']);
    }

    public function testDenormalizationReadsNestedDataAndIgnoresUnknownKeys()
    {
        $serializer = self::serializer();
        $row = ['item_id' => 4, 'list' => ['a', 'b'], 'at' => '2026-03-04', 'unknown' => 1];
        for ($i = 0; $i < 3; ++$i) {
            $item = $serializer->denormalize(['child' => $row, 'label' => 'new'] + $row, PlannedItem::class, 'json', ['groups' => ['r']]);
            self::assertSame([4, 'new', ['a', 'b']], [$item->itemId, $item->getName(), $item->list]);
            self::assertSame([4, 'x', '2026-03-04'], [$item->child->itemId, $item->child->getName(), $item->child->at->format('Y-m-d')]);
            self::assertNull($item->child->child);
        }
    }

    public function testDenormalizationReportsThePathOfAnInvalidValue()
    {
        $serializer = self::serializer();
        foreach ([['child' => ['item_id' => 'x']], ['child' => ['at' => 'not a date']]] as $i => $data) {
            try {
                $serializer->denormalize($data, PlannedItem::class, 'json', ['groups' => ['r']]);
                self::fail('The value must be rejected.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame(['child.itemId', 'child.at'][$i], $e->getPath());
            }
        }
    }

    public function testAnExceptionFromASetterStopsTheObject()
    {
        $this->expectException(DomainException::class);
        self::serializer()->denormalize(['label' => ''], PlannedItem::class, null, ['groups' => ['r']]);
    }

    public function testDenormalizationPassesConstructorArguments()
    {
        $serializer = self::serializer();
        $context = ['groups' => ['r']];
        for ($i = 0; $i < 3; ++$i) {
            $order = $serializer->denormalize(['order_id' => 5, 'parent' => ['order_id' => 6, 'note' => 'n']], PlannedOrder::class, 'json', $context);
            self::assertSame([5, null, ['new']], [$order->orderId, $order->note, $order->tags]);
            self::assertSame([6, 'n'], [$order->parent->orderId, $order->parent->note]);
        }
    }

    public function testDenormalizationReportsMissingConstructorArguments()
    {
        $serializer = self::serializer();
        foreach ([PlannedOrder::class => 'orderId', PlannedUntyped::class => 'value'] as $class => $argument) {
            try {
                $serializer->denormalize([], $class);
                self::fail('The argument must be required.');
            } catch (MissingConstructorArgumentsException $e) {
                self::assertSame([$argument], $e->getMissingConstructorArguments());
            }
        }
        self::assertNull($serializer->denormalize(['value' => null], PlannedUntyped::class)->value);
    }

    public function testTheServicesOfFrameworkBundleUseTheNativePlan()
    {
        $metadata = new SharedClassMetadataFactory(new ClassMetadataFactory(new AttributeLoader()), __METHOD__);
        $normalizer = new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata), null, new ReflectionExtractor());
        $serializer = new Serializer([new UnwrappingDenormalizer(), new BackedEnumNormalizer(), $normalizer]);
        $data = ['child' => ['level' => 2]];
        $expected = $serializer->denormalize($data, PlannedLevel::class);
        self::assertSame([PlannedPriority::Low, PlannedPriority::High], [$expected->level, $expected->child->level]);

        // Null would mean that the extension leaves these objects to PHP.
        $rust = \defined('SYMFONY_RUST_ABI_1');
        $native = $rust ? symfony_rust_denormalize_object($normalizer, $data, PlannedLevel::class, null, []) : $expected;
        self::assertEquals($expected, $native);
        self::assertSame(['level' => 1, 'child' => ['level' => 2, 'child' => null]], $rust ? symfony_rust_normalize_object($normalizer, $native, null, []) : $serializer->normalize($native));
        self::assertEquals($expected, $serializer->denormalize(['in' => $data], PlannedLevel::class, null, ['unwrap_path' => '[in]']));
    }

    public function testDenormalizationBuildsCollectionsOfObjects()
    {
        $serializer = self::serializer();
        $data = ['levels' => [['level' => 2], ['level' => 1, 'child' => ['level' => 2]]], 'dates' => ['k' => '2026-03-04']];
        for ($i = 0; $i < 3; ++$i) {
            $list = $serializer->denormalize($data, PlannedList::class);
            self::assertSame([0, 1], array_keys($list->levels));
            self::assertSame(PlannedPriority::High, $list->levels[1]->child->level);
            self::assertSame('2026-03-04', $list->dates['k']->format('Y-m-d'));
        }

        foreach ([['levels' => [[], ['level' => 7]]], ['dates' => ['k' => 'not a date']], ['dates' => [4 => '2026-03-04']]] as $i => $invalid) {
            try {
                $serializer->denormalize($invalid, PlannedList::class);
                self::fail('The value must be rejected.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame(['levels[1].level', 'dates[k]', 'dates[4]'][$i], $e->getPath());
            }
        }
    }

    private static function item(): PlannedItem
    {
        $item = new PlannedItem();
        $item->at = new DateTimeImmutable('2026-01-02');

        return $item;
    }

    private static function serializer(NormalizerInterface ...$first): Serializer
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $names = new MetadataAwareNameConverter($metadata, new CamelCaseToSnakeCaseNameConverter());

        // The test runtime has no parser for the types in doc comments.
        $lists = new class implements PropertyTypeExtractorInterface {
            public function getType(string $class, string $property, array $context = []): ?Type
            {
                return match ([$class, $property]) {
                    [PlannedList::class, 'levels'] => Type::list(Type::object(PlannedLevel::class)),
                    [PlannedList::class, 'dates'] => Type::dict(Type::object(DateTimeImmutable::class)),
                    default => null,
                };
            }
        };
        $types = new PropertyInfoExtractor([], [$lists, new ReflectionExtractor()]);

        return new Serializer([...$first, new DateTimeNormalizer(), new BackedEnumNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer($metadata, $names, null, $types)]);
    }
}

final class PlannedItem
{
    #[Groups(['r'])]
    public int $itemId = 1;
    #[Groups(['r'])]
    #[SerializedName('label')]
    private string $name = 'x';
    #[Groups(['r'])]
    public ?self $child = null;
    #[Groups(['r'])]
    public array $list = [];
    #[Groups(['r'])]
    public DateTimeImmutable $at;
    #[Groups(['w'])]
    public string $hidden = 'h';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = '' !== $name ? $name : throw new DomainException('Empty name.');
    }
}

final class PlannedOrder
{
    public function __construct(
        #[Groups(['r'])]
        public readonly int $orderId,
        #[Groups(['r'])]
        public readonly ?string $note,
        #[Groups(['r'])]
        public readonly ?self $parent = null,
        #[Groups(['r'])]
        public readonly array $tags = ['new'],
    ) {
    }
}

final class PlannedUntyped
{
    public $value;

    public function __construct($value)
    {
        $this->value = $value;
    }
}

enum PlannedPriority: int
{
    case Low = 1;
    case High = 2;
}

final class PlannedLevel
{
    public function __construct(
        public readonly PlannedPriority $level = PlannedPriority::Low,
        public readonly ?self $child = null,
    ) {
    }
}

final class PlannedList
{
    /** @var list<PlannedLevel> */
    public array $levels = [];

    /** @var array<string, DateTimeImmutable> */
    public array $dates = [];
}
