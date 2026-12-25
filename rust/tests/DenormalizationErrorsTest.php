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
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class DenormalizationErrorsTest extends TestCase
{
    private const COLLECT = ['collect_denormalization_errors' => true];

    private Serializer $serializer;

    protected function setUp(): void
    {
        $reflection = new ReflectionExtractor();
        $types = new PropertyInfoExtractor([$reflection], [$reflection], [], [$reflection], [$reflection]);
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $this->serializer = new Serializer([
            new BackedEnumNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer($metadata, propertyTypeExtractor: $types),
        ]);
        // Rust takes over after the first object of each class.
        $this->serializer->denormalize([self::valid(), self::valid()], CollectedOrder::class.'[]', null, self::COLLECT);
        CollectedOrder::$calls = [];
    }

    public function testValidObjectsHaveNoErrors()
    {
        [$order] = $this->serializer->denormalize([self::valid()], CollectedOrder::class.'[]', null, self::COLLECT);

        self::assertSame([7, CollectedState::Paid, 'Ada'], [$order->id, $order->state, $order->buyer->name]);
        self::assertSame(['note a'], CollectedOrder::$calls);
    }

    public function testEveryErrorIsReportedOnceWithItsPath()
    {
        $data = [
            self::valid(),
            ['id' => 'x'] + self::valid(),
            ['state' => 'lost', 'buyer' => ['name' => 3]] + self::valid(),
            array_diff_key(self::valid(), ['id' => 1]),
        ];

        try {
            $this->serializer->denormalize($data, CollectedOrder::class.'[]', null, self::COLLECT);
            self::fail('The data is invalid.');
        } catch (PartialDenormalizationException $e) {
            $paths = array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors());
            self::assertSame(['[1].id', '[2].state', '[2].buyer.name', '[3].id'], $paths);
            self::assertCount(4, $e->getData());
            self::assertSame(7, $e->getData()[0]->id);
        }
        // PHP writes the arguments that a constructor refused as properties.
        self::assertSame(array_fill(0, 4, 'note a'), CollectedOrder::$calls);
    }

    public function testATypeErrorOfTheConstructorIsReported()
    {
        try {
            $this->serializer->denormalize([['id' => 13] + self::valid(), self::valid()], CollectedOrder::class.'[]', null, self::COLLECT);
            self::fail('The constructor throws.');
        } catch (PartialDenormalizationException $e) {
            [$error] = $e->getNotNormalizableValueErrors();
            self::assertSame('[0]', $error->getPath());
            self::assertSame('Failed to create an instance of "CollectedOrder" from constructor: unlucky', $error->getMessage());
            self::assertInstanceOf(TypeError::class, $error->getPrevious());
        }
    }

    public function testOtherExceptionsAreThrown()
    {
        $this->expectExceptionObject(new DomainException('empty note'));

        $this->serializer->denormalize(['note' => ''] + self::valid(), CollectedOrder::class, null, self::COLLECT);
    }

    public function testExtraAttributesFollowTheOptionOfEachCall()
    {
        $data = self::valid() + ['unknown' => 1];
        self::assertSame(7, $this->serializer->denormalize($data, CollectedOrder::class)->id);

        foreach ([1, 2] as $_) {
            try {
                $this->serializer->denormalize($data, CollectedOrder::class, null, ['allow_extra_attributes' => false]);
                self::fail('The attribute is unknown.');
            } catch (ExtraAttributesException $e) {
                self::assertSame(['unknown'], $e->getExtraAttributes());
            }
        }
        self::assertSame(7, $this->serializer->denormalize($data, CollectedOrder::class, null, ['allow_extra_attributes' => true])->id);
    }

    public function testValuesWithoutEnforcedTypesReachTheObject()
    {
        $options = ['disable_type_enforcement' => true];
        $buyer = $this->serializer->denormalize(['name' => 'Ada', 'age' => '36'], CollectedBuyer::class, null, $options);

        self::assertSame(['Ada', '36'], [$buyer->name, $buyer->age]);
    }

    private static function valid(): array
    {
        return ['id' => 7, 'state' => 'paid', 'buyer' => ['name' => 'Ada'], 'note' => 'a'];
    }
}

enum CollectedState: string
{
    case Paid = 'paid';
}

final class CollectedBuyer
{
    public string $name = '';
    /** @var int */
    public $age;
}

final class CollectedOrder
{
    public static array $calls = [];
    private string $note = '';

    public function __construct(
        public int $id,
        public CollectedState $state,
        public CollectedBuyer $buyer,
    ) {
        if (13 === $id) {
            throw new TypeError('unlucky');
        }
    }

    public function setNote(string $note): void
    {
        if ('' === $note) {
            throw new DomainException('empty note');
        }
        self::$calls[] = 'note '.$note;
        $this->note = $note;
    }
}
