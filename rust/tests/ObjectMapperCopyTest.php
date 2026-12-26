<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\ObjectMapper;
use Symfony\Component\PropertyAccess\PropertyAccess;

final class ObjectMapperCopyTest extends TestCase
{
    #[DataProvider('provideMappings')]
    public function testMap(array $expected, object $source, string|object $target, bool $accessor = false)
    {
        $mapper = new ObjectMapper(propertyAccessor: $accessor ? PropertyAccess::createPropertyAccessor() : null);
        // The first call prepares the metadata, and the next ones can use Rust.
        for ($i = 0; $i < 3; ++$i) {
            CopyLog::$calls = [];
            $result = $mapper->map($source, \is_object($target) ? clone $target : $target);
            $properties = get_object_vars($result) + (method_exists($result, 'read') ? ['read' => $result->read()] : []) + ['calls' => CopyLog::$calls];
            self::assertSame($expected, array_replace($expected, $properties));
        }
    }

    public static function provideMappings(): iterable
    {
        $values = ['id' => 1, 'name' => 'Ada', 'price' => 1.5, 'tags' => ['a']];
        yield 'properties' => [$values + ['calls' => []], new CopySource(), CopyTarget::class];
        yield 'getters' => [['id' => 1, 'name' => 'ADA', 'price' => 1.5, 'tags' => ['a'], 'calls' => ['getName', 'getName']], new CopyGetters(), CopyTarget::class, true];
        yield 'constructor' => [$values + ['calls' => ['constructor']], new CopySource(), CopyRecord::class];
        yield 'constructor with an accessor' => [['id' => 1, 'name' => 'ADA', 'price' => 1.5, 'tags' => ['a'], 'calls' => ['getName', 'getName', 'getName', 'getName', 'constructor']], new CopyGetters(), CopyRecord::class, true];

        $existing = new CopyTarget();
        $existing->tags = ['old'];
        $existing->id = 7;
        yield 'existing object' => [$values + ['calls' => []], new CopySource(), $existing];

        $partial = new CopySource();
        unset($partial->name);
        yield 'uninitialized property' => [['id' => 1, 'price' => 1.5, 'tags' => ['a'], 'calls' => []], $partial, CopyTarget::class];

        $reference = new CopySource();
        $id = &$reference->id;
        yield 'reference' => [$values + ['calls' => []], $reference, CopyTarget::class];

        $date = new \DateTimeImmutable('2026-01-01');
        yield 'object' => [['a' => 1, 'date' => $date, 'b' => 2, 'c' => 3, 'd' => 4, 'calls' => []], new CopyDate(1, $date, 2, 3, 4), CopyDateTarget::class];
        yield 'conversion and hook' => [['id' => '1', 'name' => 'Ada!', 'price' => 1.5, 'tags' => ['a'], 'calls' => ['hook']], new CopySource(), CopyConversion::class];
        yield 'setters' => [['tags' => ['a'], 'read' => [1, 'Ada', 1.5], 'calls' => []], new CopySource(), CopySetters::class, true];
        yield 'setter with other code' => [['id' => 1, 'read' => ['ADA', 1.5], 'tags' => ['a'], 'calls' => ['setName']], new CopySource(), CopyOtherSetter::class, true];
        yield 'renamed' => [['number' => 1, 'title' => 'x', 'price' => 2.5, 'stock' => 3, 'calls' => []], new CopyRenamed(), CopyRenamedTarget::class];
        yield 'renamed with an accessor' => [['number' => 1, 'title' => 'x', 'price' => 2.5, 'stock' => 3, 'calls' => []], new CopyRenamed(), CopyRenamedTarget::class, true];
        yield 'attribute' => [['price' => 1.5, 'title' => 'x', 'id' => 1, 'stock' => 2, 'calls' => []], new CopyAttribute(), CopyAttributeTarget::class];
    }

    public function testWrongTypeStopsAtTheSameProperty()
    {
        $source = new CopySource();
        $source->tags = ['b'];
        $mapper = new ObjectMapper();
        for ($i = 0; $i < 3; ++$i) {
            $target = new CopyWrongType();
            try {
                $mapper->map($source, $target);
                self::fail('The type is wrong.');
            } catch (\TypeError $e) {
                self::assertStringContainsString('CopyWrongType::$name of type int', $e->getMessage());
            }
            self::assertSame(['id' => 1], get_object_vars($target));
        }
    }

    public function testPairThatChanges()
    {
        $mapper = new ObjectMapper();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('Ada', $mapper->map(new CopySource(), CopyTarget::class)->name);
        }

        // An uninitialized property needs PHP, and the next calls still work.
        $partial = new CopySource();
        unset($partial->name);
        self::assertSame(['id' => 1, 'price' => 1.5, 'tags' => ['a']], get_object_vars($mapper->map($partial, CopyTarget::class)));
        $first = $mapper->map(new CopySource(), CopyTarget::class);
        $second = $mapper->map(new CopySource(), CopyTarget::class);
        self::assertNotSame($first, $second);
        self::assertEquals($first, $second);
    }

    public function testDatesAndNull()
    {
        $mapper = new ObjectMapper();
        $dates = [null, new \DateTimeImmutable('2026-01-01'), new \DateTime('2026-01-02'), new class('2026-01-03') extends \DateTimeImmutable {}, null];
        for ($i = 0; $i < 4; ++$i) {
            foreach ($dates as $date) {
                self::assertSame(['id' => 1, 'at' => $date, 'name' => 'Ada'], get_object_vars($mapper->map(new CopyNullableDate($date), CopyNullableDateTarget::class)));
            }
        }
    }

    public function testConstructors()
    {
        $mapper = new ObjectMapper();
        $date = new \DateTimeImmutable('2026-01-01');
        for ($i = 0; $i < 6; ++$i) {
            foreach ([null, $date] as $at) {
                $result = $mapper->map(new CopyArguments('5', $at), CopyValidated::class);
                self::assertSame([5, 'x', $at], [$result->number, $result->title, $result->at]);
            }

            try {
                $mapper->map(new CopyArguments('-1', $date), CopyValidated::class);
                self::fail('The constructor must refuse the number.');
            } catch (\DomainException $e) {
                self::assertSame('Negative number.', $e->getMessage());
            }

            try {
                $mapper->map(new CopyArguments('five', $date), CopyValidated::class);
                self::fail('The type is wrong.');
            } catch (\TypeError $e) {
                self::assertStringContainsString('Argument #2 ($number) must be of type int, string given, called in ', $e->getMessage());
            }
        }
    }

    public function testNativeArguments()
    {
        $native = \function_exists('symfony_rust_object_mapper_construct');
        self::assertSame([], $native ? symfony_rust_object_mapper_construct(new CopySource(), [], [], [], null, []) : []);
        self::assertNull($native ? symfony_rust_object_mapper_construct(new CopySource(), ['id' => []], [], [], null, []) : null);
        self::assertNull($native ? symfony_rust_object_mapper_construct(new CopySource(), ['id' => []], ['id'], [], null, []) : null);
    }

    public function testNativeObject()
    {
        $native = \function_exists('symfony_rust_object_mapper_copy');
        $source = new CopySource();
        self::assertNull($native ? symfony_rust_object_mapper_copy($source, CopyTarget::class, ['id'], [], null, []) : null);
        self::assertNull($native ? symfony_rust_object_mapper_copy($source, \Countable::class, [], [], null, []) : null);
        self::assertNull($native ? symfony_rust_object_mapper_copy($source, 'Missing', [], [], null, []) : null);
        self::assertEquals(new CopyTarget(), $native ? symfony_rust_object_mapper_copy($source, CopyTarget::class, [], [], null, []) : new CopyTarget());
    }

    public function testNativeCopy()
    {
        $source = new CopySource();
        $target = new CopyTarget();
        $native = \function_exists('symfony_rust_object_mapper_write');
        self::assertSame(2, $native ? symfony_rust_object_mapper_write($target, ['id' => 3, 'name' => 'b', 'price' => 1, 'tags' => []]) : 2);
        self::assertSame($native ? ['id' => 3, 'name' => 'b'] : [], get_object_vars($target));
        self::assertNull($native ? symfony_rust_object_mapper_read($source, ['id'], 0, ['id' => ['mappings' => []]], null) : null);
        self::assertSame(0, \function_exists('symfony_rust_object_mapper_set') ? symfony_rust_object_mapper_set($target, ['id' => 4], ['id' => true], [], null) : 0);
        self::assertSame([], $native ? symfony_rust_object_mapper_arguments($source, ['id' => []], [], null) : []);
    }
}

final class CopyLog
{
    public static array $calls = [];
}

class CopySource
{
    public int $id = 1;
    public string $name = 'Ada';
    public float $price = 1.5;
    public array $tags = ['a'];
}

class CopyGetters
{
    private int $id = 1;
    private string $name = 'Ada';
    protected float $price = 1.5;
    public array $tags = ['a'];

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        CopyLog::$calls[] = 'getName';

        return strtoupper($this->name);
    }

    public function getPrice(): float
    {
        return $this->price;
    }
}

class CopyTarget
{
    public int $id;
    public string $name;
    public float $price;
    public array $tags;
}

class CopyRecord
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly float $price,
        public readonly array $tags,
    ) {
        CopyLog::$calls[] = 'constructor';
    }
}

class CopyDate
{
    public function __construct(
        public int $a,
        public \DateTimeImmutable $date,
        public int $b,
        public int $c,
        public int $d,
    ) {
    }
}

class CopyNullableDate
{
    public int $id = 1;
    public string $name = 'Ada';

    public function __construct(
        public ?\DateTimeInterface $at,
    ) {
    }
}

class CopyNullableDateTarget
{
    public int $id;
    public ?\DateTimeInterface $at;
    public string $name;
}

class CopyArguments
{
    public string $title = 'x';

    public function __construct(
        #[Map(target: 'number')]
        public string $id,
        public ?\DateTimeImmutable $at,
    ) {
    }
}

final readonly class CopyValidated
{
    public function __construct(
        public string $title,
        public int $number,
        public ?\DateTimeInterface $at = null,
    ) {
        if (0 > $number) {
            throw new \DomainException('Negative number.');
        }
    }
}

class CopyDateTarget
{
    public int $a;
    public ?\DateTimeInterface $date;
    public int $b;
    public int $c;
    public int $d;
}

class CopyConversion
{
    public string $id;
    public string $name {
        set {
            CopyLog::$calls[] = 'hook';
            $this->name = $value.'!';
        }
    }
    public float $price;
    public $tags;
}

class CopyWrongType
{
    public int $id;
    public int $name;
    public float $price;
    public array $tags;
}

class CopyAttribute
{
    public int $id = 1;
    #[Map(target: 'title')]
    public string $name = 'x';
    #[Map(if: false)]
    public string $secret = 's';
    public float $price = 1.5;
    public int $stock = 2;
}

class CopyAttributeTarget
{
    public float $price;
    public string $title;
    public int $id;
    public int $stock;
}

class CopySetters
{
    private int $id;
    private string $name;
    protected ?float $price = null;
    public array $tags;

    public function setId(int $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function setPrice(?float $price): self
    {
        $this->price = $price;

        return $this;
    }

    public function read(): array
    {
        return [$this->id, $this->name, $this->price];
    }
}

class CopyOtherSetter
{
    public int $id;
    private string $name;
    private float $price;
    public array $tags;

    public function setName(string $name): void
    {
        CopyLog::$calls[] = 'setName';
        $this->name = strtoupper($name);
    }

    public function setPrice(float $price): void
    {
        $this->price = $price;
    }

    public function read(): array
    {
        return [$this->name, $this->price];
    }
}

class CopyRenamed
{
    #[Map(target: 'number')]
    public int $id = 1;
    #[Map(target: 'title')]
    public string $name = 'x';
    // The attribute wins over the property with the same name.
    public string $title = 'y';
    public float $price = 2.5;
    public int $stock = 3;
}

class CopyRenamedTarget
{
    public int $number;
    public string $title;
    public float $price;
    public int $stock;
}
