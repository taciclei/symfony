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
            self::assertSame($expected, get_object_vars($result) + ['calls' => CopyLog::$calls]);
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

    public function testNativeCopy()
    {
        $source = new CopySource();
        $target = new CopyTarget();
        $native = \function_exists('symfony_rust_object_mapper_write');
        self::assertSame(2, $native ? symfony_rust_object_mapper_write($target, ['id' => 3, 'name' => 'b', 'price' => 1, 'tags' => []]) : 2);
        self::assertSame($native ? ['id' => 3, 'name' => 'b'] : [], get_object_vars($target));
        self::assertNull($native ? symfony_rust_object_mapper_read($source, ['id'], 0, ['id' => ['mappings' => []]], null) : null);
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
