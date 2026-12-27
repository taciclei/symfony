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
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\UidNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class SerializerContextTest extends TestCase
{
    public function testDefaultContextSkipsNullValues()
    {
        $serializer = self::serializer(['skip_null_values' => true]);
        $data = new ContextNode();
        $data->next = new ContextNode();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['id' => 1, 'next' => ['id' => 1]], $serializer->normalize($data));
            self::assertSame([['id' => 1], ['id' => 1]], $serializer->normalize([new ContextNode(), new ContextNode()]));
            self::assertSame(['id' => 1, 'next' => null], $serializer->normalize(new ContextNode(), null, ['skip_null_values' => false]));
            self::assertSame(1, $serializer->denormalize(['id' => 1, 'next' => null], ContextNode::class)->id);
        }
    }

    public function testDefaultCircularReferenceHandlerReceivesTheContext()
    {
        $calls = [];
        $serializer = self::serializer(['circular_reference_handler' => static function (object $object, ?string $format, array $context) use (&$calls) {
            $calls[] = [$object->id, $format, array_keys($context), $context['circular_reference_limit_counters']];

            return 'seen';
        }]);
        $data = new ContextNode();
        $data->next = new ContextNode();
        $data->next->id = 2;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['id' => 1, 'next' => ['id' => 2, 'next' => null]], $serializer->normalize($data, 'json'));
        }
        self::assertSame([], $calls);
        $data->next->next = $data;
        self::assertSame(['id' => 1, 'next' => ['id' => 2, 'next' => 'seen']], $serializer->normalize($data, 'json'));
        self::assertSame([[1, 'json', ['_read_attributes', 'cache_key', 'circular_reference_limit_counters'], [spl_object_id($data->next) => 1]]], $calls);
    }

    public function testAttributeContextAppliesToTheWholeAttribute()
    {
        $serializer = self::serializer();
        $data = new ContextDates();
        $data->nested = new ContextDates();
        $row = ['day' => '02/01/2026', 'local' => '2026-01-02 08:00', 'list' => ['2026'], 'plain' => '2026-01-02T03:00:00+00:00', 'nested' => null];
        $nested = ['local' => '2026-01-02 08:00', 'list' => ['2026'], 'plain' => '02-01'] + $row;
        for ($i = 0; $i < 3; ++$i) {
            self::assertEquals(['nested' => $nested] + $row, $serializer->normalize($data));
            self::assertEquals([['nested' => $nested] + $row, $row], $serializer->normalize([$data, new ContextDates()]));
        }
        self::assertSame('2026-01-02', $serializer->normalize($data, null, ['groups' => ['*', 'short'], 'datetime_format' => 'Y'])['day']);
        self::assertSame('2026', $serializer->normalize($data, null, ['datetime_format' => 'Y'])['plain']);
    }

    public function testOtherNormalizersReceiveTheContextOfTheAttribute()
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
        $serializer = self::serializer([], $spy);
        $data = new ContextSpied();
        $data->child = new ContextSpied();
        for ($i = 0; $i < 3; ++$i) {
            $serializer->normalize($data, 'json', ['groups' => ['*']]);
        }
        self::assertCount(6, $spy->contexts);
        foreach ($spy->contexts as $i => $context) {
            $options = $i % 2 ? ['datetime_timezone' => 'UTC'] : ['datetime_format' => 'Y', 'datetime_timezone' => 'UTC'];
            self::assertSame(['groups', '_read_attributes', 'cache_key', 'circular_reference_limit_counters', ...array_keys($options)], array_keys($context));
            self::assertSame($options, array_slice($context, 4));
            self::assertSame($spy->contexts[$i % 2]['cache_key'], $context['cache_key']);
            self::assertMatchesRegularExpression($i % 2 ? '/^\w{32}-\w{32}-value$/' : '/^\w{32}-\w{32}-child-\w{32}-value$/', $context['cache_key']);
        }
    }

    public function testAttributeContextIsUsedToDenormalize()
    {
        $serializer = self::serializer();
        $row = ['day' => '02/01/2026', 'local' => '2026-01-02 08:00', 'plain' => '2026-01-02T03:00:00+00:00'];
        for ($i = 0; $i < 3; ++$i) {
            $dates = $serializer->denormalize($row + ['nested' => ['plain' => '02-01', 'day' => '03/01/2026']], ContextDates::class, 'json');
            self::assertSame('2026-01-02', $dates->day->format('Y-m-d'));
            self::assertSame('2026-01-02T08:00:00+05:00', $dates->local->format('c'));
            self::assertSame('2026-01-02T03:00:00+00:00', $dates->plain->format('c'));
            self::assertSame(['01-02', '2026-01-03'], [$dates->nested->plain->format('m-d'), $dates->nested->day->format('Y-m-d')]);
            self::assertSame('2026-01-02', $serializer->denormalize(['day' => '02/01/2026'], ContextArgument::class, 'json')->day->format('Y-m-d'));
        }
        try {
            $serializer->denormalize(['nested' => ['day' => '2026-01-02']], ContextDates::class, 'json');
            self::fail('The format must be enforced.');
        } catch (NotNormalizableValueException $e) {
            self::assertSame('nested.day', $e->getPath());
            self::assertStringContainsString('using format "d/m/Y"', $e->getMessage());
        }
    }

    public function testIdentifiersAndUnionsAreDenormalized()
    {
        $serializer = self::serializer();
        $row = ['id' => '01890a5d-ac96-774b-bcce-b302099a8057', 'code' => 'x', 'amount' => 3, 'ref' => 7];
        for ($i = 0; $i < 3; ++$i) {
            $data = $serializer->denormalize($row, ContextIdentified::class, 'json');
            self::assertInstanceOf(Uuid::class, $data->id);
            self::assertSame([$row['id'], 'x', 3.0, 7, null], [(string) $data->id, $data->code, $data->amount, $data->ref, $data->parent]);
            $data = $serializer->denormalize(['code' => 5, 'amount' => 'free', 'ref' => null, 'parent' => '01E439TP9XJZ9RPFH3T1PYBCR8'] + $row, ContextIdentified::class, 'json');
            self::assertSame([5, 'free', null, '01E439TP9XJZ9RPFH3T1PYBCR8'], [$data->code, $data->amount, $data->ref, (string) $data->parent]);
            self::assertSame(8, $serializer->denormalize(['ref' => '8'] + $row, ContextIdentified::class, 'json', ['enable_type_conversion' => true])->ref);
        }
    }

    public function testErrorsOfIdentifiersAndUnionsAreCollectedInOrder()
    {
        $serializer = self::serializer();
        for ($i = 0; $i < 3; ++$i) {
            try {
                $serializer->denormalize([['id' => 'bad', 'code' => 1, 'amount' => 1.5, 'ref' => [], 'parent' => 3]], ContextIdentified::class.'[]', 'json', ['collect_denormalization_errors' => true]);
                self::fail('The values must be rejected.');
            } catch (PartialDenormalizationException $e) {
                self::assertSame([
                    '[0].id' => 'The data is not a valid "Symfony\Component\Uid\Uuid" string representation.',
                    '[0].ref' => 'The type of the "ref" attribute for class "ContextIdentified" must be one of "int", "null", "string" ("array" given).',
                    '[0].parent' => 'The data is not a valid "Symfony\Component\Uid\Ulid" string representation.',
                ], array_column(array_map(static fn ($e) => [$e->getPath(), $e->getMessage()], $e->getNotNormalizableValueErrors()), 1, 0));
            }
        }
    }

    private static function serializer(array $defaultContext = [], NormalizerInterface ...$first): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($factory, propertyTypeExtractor: new ReflectionExtractor(), defaultContext: $defaultContext);

        return new Serializer([...$first, new DateTimeNormalizer(), new UidNormalizer(), new ArrayDenormalizer(), $normalizer], [], $defaultContext);
    }
}

class ContextDates
{
    #[Context(['datetime_format' => 'd/m/Y'])]
    #[Context(['datetime_format' => 'Y-m-d'], groups: ['short'])]
    public ?DateTimeImmutable $day;
    #[Context(['datetime_format' => 'Y-m-d H:i', 'datetime_timezone' => '+05:00'])]
    public ?DateTimeImmutable $local;
    #[Context(['datetime_format' => 'Y'])]
    public array $list;
    public ?DateTimeInterface $plain;
    #[Context(['datetime_format' => 'd-m'])]
    public ?self $nested = null;

    public function __construct()
    {
        $this->day = $this->local = $this->plain = new DateTimeImmutable('2026-01-02 03:00:00 UTC');
        $this->list = [$this->day];
    }
}

class ContextArgument
{
    public function __construct(
        #[Context(['datetime_format' => 'd/m/Y'])]
        public readonly DateTimeImmutable $day,
    ) {
    }
}

class ContextIdentified
{
    public int|string|null $ref = null;
    public ?Ulid $parent = null;

    public function __construct(
        public readonly Uuid $id,
        public readonly string|int $code,
        public readonly float|string $amount,
    ) {
    }
}

class ContextSpied
{
    #[Context(['datetime_format' => 'Y'], groups: ['*'])]
    public ?self $child = null;
    #[Context(['datetime_timezone' => 'UTC'])]
    public ArrayObject $value;

    public function __construct()
    {
        $this->value = new ArrayObject();
    }
}

class ContextNode
{
    public int $id = 1;
    public ?self $next = null;
}
