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
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class DiscriminatorMapTest extends TestCase
{
    private Serializer $serializer;
    private ObjectNormalizer $normalizer;

    protected function setUp(): void
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($factory, new MetadataAwareNameConverter($factory), propertyTypeExtractor: new ReflectionExtractor());
        $this->serializer = new Serializer([new ArrayDenormalizer(), $this->normalizer]);
    }

    public function testTheTypeComesFirst()
    {
        $card = new MappedCard();
        $card->next = new MappedTransfer();
        $transfer = ['kind' => 'transfer', 'iban' => 'FR76', 'amount' => 1, 'next' => null];
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['kind' => 'card', 'digits' => '4242', 'amount' => 1, 'next' => $transfer], $this->serializer->normalize($card));
            self::assertSame([$transfer, ['kind' => 'card', 'digits' => '4242', 'amount' => 1, 'next' => null]], $this->serializer->normalize([new MappedTransfer(), new MappedCard()]));
        }
    }

    public function testTheTypeComesLastWithGroups()
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['amount' => 1, 'kind' => 'card'], $this->serializer->normalize(new MappedCard(), null, ['groups' => ['short']]));
        }
    }

    public function testThePropertyChoosesBetweenTheTypesOfAClass()
    {
        $second = new MappedAnimal();
        $second->type = 'wolf';
        $unknown = new MappedAnimal();
        $unknown->type = 'cat';
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([['t' => 'dog', 'age' => 2], ['t' => 'wolf', 'age' => 2], ['t' => 'dog', 'age' => 2]], $this->serializer->normalize([new MappedAnimal(), $second, $unknown]));
        }
    }

    public function testADynamicPropertyChoosesTheType()
    {
        $data = new MappedDynamic();
        $data->type = 'b';
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([['type' => 'a', 'id' => 1], ['type' => 'b', 'id' => 1]], $this->serializer->normalize([new MappedDynamic(), $data]));
        }
    }

    public function testTheMapChoosesTheClass()
    {
        $rows = [['kind' => 'card', 'digits' => '1', 'next' => ['iban' => 'X', 'kind' => 'transfer']], ['kind' => 'transfer', 'amount' => 3]];
        for ($i = 0; $i < 3; ++$i) {
            [$card, $transfer] = $this->serializer->denormalize($rows, MappedPayment::class.'[]');
            self::assertInstanceOf(MappedCard::class, $card);
            self::assertInstanceOf(MappedTransfer::class, $card->next);
            self::assertInstanceOf(MappedTransfer::class, $transfer);
            self::assertSame(['1', 1, 'X', 3], [$card->digits, $card->amount, $card->next->iban, $transfer->amount]);
        }
    }

    public function testTheFirstObjectOfAClassHasItsConstantDefaults()
    {
        [, $reversal] = $this->serializer->denormalize([['type' => 'refund'], ['type' => 'reversal']], MappedReturn::class.'[]');
        self::assertSame(MappedNetwork::Sepa, $reversal->network);
        try {
            $this->serializer->denormalize([['amount' => 'x'], []], MappedCredit::class.'[]', null, ['collect_denormalization_errors' => true]);
            self::fail('The data is invalid.');
        } catch (PartialDenormalizationException $e) {
            self::assertSame([MappedNetwork::Sepa, MappedNetwork::Sepa], array_column($e->getData(), 'network'));
        }
    }

    public function testTheDefaultTypeAndTheSerializedName()
    {
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['dog', 5], array_values((array) $this->serializer->denormalize(['age' => 5], MappedLiving::class)));
            self::assertSame(['wolf', 2], array_values((array) $this->serializer->denormalize(['t' => 'wolf'], MappedLiving::class)));
        }
    }

    public function testGroupsProtectTheTypeProperty()
    {
        for ($i = 0; $i < 3; ++$i) {
            $animal = $this->serializer->denormalize(['type' => 'wolf', 'age' => 3], MappedLiving::class, null, ['groups' => ['age'], 'allow_extra_attributes' => false]);
            self::assertSame(['dog', 3], [$animal->type, $animal->age]);
        }
    }

    public function testNestedMapsAreFollowed()
    {
        for ($i = 0; $i < 3; ++$i) {
            $data = $this->serializer->denormalize(['type' => 'node', 'kind' => 'leaf', 'id' => 4], MappedTree::class);
            self::assertInstanceOf(MappedLeaf::class, $data);
            self::assertSame(4, $data->id);
            self::assertSame(['kind' => 'leaf', 'id' => 4], $this->serializer->normalize($data));
        }
    }

    public function testMissingAndUnknownTypes()
    {
        $this->serializer->denormalize(array_fill(0, 3, ['kind' => 'card']), MappedPayment::class.'[]');
        $errors = [];
        foreach ([[], ['kind' => null], ['kind' => 5], ['kind' => 'cash']] as $row) {
            try {
                $this->serializer->denormalize(['kind' => 'card', 'next' => $row], MappedPayment::class);
            } catch (NotNormalizableValueException $e) {
                $errors[] = [$e->getMessage(), $e->getPath(), $e->getCurrentType(), $e->getExpectedTypes(), $e->canUseMessageForUser()];
            }
        }
        self::assertSame([
            ['Type property "kind" not found for the abstract object "MappedPayment".', 'next.kind', 'null', ['string'], false],
            ['Type property "kind" not found for the abstract object "MappedPayment".', 'next.kind', 'null', ['string'], false],
            ['The type property "kind" for the abstract object "MappedPayment" must be a string or a stringable object.', 'next.kind', 'int', ['string'], false],
            ['The type "cash" is not a valid value.', 'next.kind', 'string', ['string'], true],
        ], $errors);

        try {
            $this->serializer->denormalize(['kind' => 'card', 'amount' => 'x', 'next' => ['kind' => 'cash']], MappedPayment::class, null, ['collect_denormalization_errors' => true]);
            self::fail('The data is invalid.');
        } catch (PartialDenormalizationException $e) {
            self::assertSame(['amount', 'next.kind'], array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testTheExtensionPreparesTheMappedClasses()
    {
        for ($i = 0; $i < 3; ++$i) {
            $data = $this->serializer->denormalize(['kind' => 'card'], MappedPayment::class);
            $this->serializer->normalize($data);
        }
        $plans = (new ReflectionProperty(AbstractObjectNormalizer::class, 'normalizationPlans'))->getValue($this->normalizer);
        self::assertCount(\defined('SYMFONY_RUST_ABI_1') ? 3 : 0, array_filter($plans, is_array(...)));
    }
}

#[DiscriminatorMap('kind', ['card' => MappedCard::class, 'transfer' => MappedTransfer::class])]
abstract class MappedPayment
{
    #[Groups(['short'])]
    public int $amount = 1;
    public ?self $next = null;
}

class MappedCard extends MappedPayment
{
    public string $digits = '4242';
}

class MappedTransfer extends MappedPayment
{
    public string $iban = 'FR76';
}

#[DiscriminatorMap('type', ['refund' => MappedRefund::class, 'reversal' => MappedReversal::class])]
interface MappedReturn
{
}

class MappedRefund implements MappedReturn
{
}

class MappedReversal implements MappedReturn
{
    public MappedNetwork $network = MappedNetwork::Sepa;
}

class MappedCredit
{
    public MappedNetwork $network = MappedNetwork::Sepa;

    public function __construct(
        public int $amount = 1,
    ) {
    }
}

enum MappedNetwork: string
{
    case Sepa = 'sepa';
}

#[DiscriminatorMap('type', ['dog' => MappedAnimal::class, 'wolf' => MappedAnimal::class], 'dog')]
interface MappedLiving
{
}

class MappedAnimal implements MappedLiving
{
    #[SerializedName('t')]
    #[Groups(['type'])]
    public string $type = 'dog';
    #[Groups(['age'])]
    public int $age = 2;
}

#[AllowDynamicProperties]
#[DiscriminatorMap('type', ['a' => self::class, 'b' => self::class])]
class MappedDynamic
{
    public int $id = 1;
}

#[DiscriminatorMap('type', ['node' => MappedNode::class])]
abstract class MappedTree
{
    public int $id = 1;
}

#[DiscriminatorMap('kind', ['leaf' => MappedLeaf::class])]
class MappedNode extends MappedTree
{
}

class MappedLeaf extends MappedNode
{
}
