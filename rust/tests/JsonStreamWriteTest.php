<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;
use Symfony\Component\JsonStreamer\Exception\NotEncodableValueException;
use Symfony\Component\JsonStreamer\JsonStreamWriter;
use Symfony\Component\JsonStreamer\Transformer\PropertyValueTransformerInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\Uid\Uuid;

/**
 * Compares the stream writer with the PHP code that the component generates.
 */
final class JsonStreamWriteTest extends TestCase
{
    public static array $calls = [];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symfony_rust_json_stream_write_'.bin2hex(random_bytes(6));
        self::$calls = [];
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('provideData')]
    public function testChunksAndErrors(Type $type, \Closure $data, array $options = [], ?string $error = null)
    {
        $writer = JsonStreamWriter::create([WriteTransformer::class => new WriteTransformer()], $this->directory);
        $written = self::read(static fn () => $writer->write($data(), $type, $options));

        $files = glob($this->directory.'/*.php');
        self::assertCount(1, $files);

        $transformers = (new \ReflectionProperty($writer, 'transformers'))->getValue($writer);
        $expected = self::read(static fn () => (require $files[0])($data(), $transformers, $options));

        self::assertSame($expected, $written);
        self::assertSame($error, $written[1][0] ?? null);
    }

    public static function provideData(): iterable
    {
        $product = Type::object(WriteProduct::class);
        $products = static fn (int $count) => array_map(static fn ($i) => new WriteProduct($i), range(1, $count));

        yield 'one chunk' => [Type::list($product), static fn () => $products(3)];
        yield 'many chunks' => [Type::list($product), static fn () => $products(1500)];
        yield 'strings longer than a chunk' => [Type::dict(Type::string()), static fn () => ['a' => str_repeat('é"', 9000), 'b' => "\u{2028}</a>\0\x7f", 'c' => str_repeat('x', 9000)]];
        yield 'null properties' => [Type::list($product), static fn () => $products(3), ['include_null_properties' => true]];
        yield 'time zone and format' => [$product, static fn () => new WriteProduct(1), ['date_time_timezone' => 'Asia/Tokyo', 'date_time_format' => 'c', 'uid_format' => 'base58']];
        yield 'floats' => [Type::list(Type::float()), static fn () => [0.0, -0.0, 1.0, 0.1, 19.99, 1 / 3, 1e25, -1.5e-9, 123456789012345680.0, \PHP_FLOAT_MAX]];
        yield 'infinite' => [Type::list(Type::float()), static fn () => [1.5, \INF], [], NotEncodableValueException::class];
        yield 'malformed text' => [$product, static fn () => new WriteProduct(1, "\xff"), [], NotEncodableValueException::class];
        yield 'malformed text after a chunk' => [Type::list($product), static fn () => [...$products(300), new WriteProduct(0, "\xff")], [], NotEncodableValueException::class];
        yield 'recursion' => [$product, static function () {
            $product = new WriteProduct(1);

            return $product->related = $product;
        }, [], NotEncodableValueException::class];
        yield 'arrays' => [$product, static fn () => new WriteProduct(1, attributes: [1 => ['a' => [], 'b' => [1, null, true, 2.5]], 'é' => ['x', 'y']])];
        yield 'arrays with objects' => [Type::list($product), static fn () => [new WriteProduct(1, attributes: ['a' => new WriteSerializable('a'), 'b' => 1]), new WriteProduct(2, attributes: [[new WriteSerializable('b')]])]];
        yield 'arrays with an error' => [$product, static fn () => new WriteProduct(1, attributes: ['a' => new WriteSerializable('a'), "\xff" => 1, 'b' => new WriteSerializable('b')]), [], NotEncodableValueException::class];
        $nested = static function (int $depth, mixed $value = []) {
            for (; $depth > 0; --$depth) {
                $value = [$value];
            }

            return $value;
        };
        $rows = array_fill(0, 400, ['id' => 12345678901, 'name' => 'Product "é"', 'short' => 'a', 'price' => 19.9, 'ratio' => 1 / 3, 'n' => -7]);
        $linked = [[1]];
        $linked[] = &$linked;
        yield 'array at the depth limit' => [$product, static fn () => new WriteProduct(1, attributes: $nested(510))];
        foreach (['empty array' => [$nested(511)], 'array' => [$nested(512, 1)], 'text' => [$nested(512, "\xff")], 'number' => [$nested(512, \INF)]] as $name => [$value]) {
            yield $name.' below the depth limit' => [$product, static fn () => new WriteProduct(1, attributes: $value), [], NotEncodableValueException::class];
        }
        foreach (['text' => ["\xff"], 'number' => [\INF], 'key' => ["\xff" => 1], 'number, then text' => [\NAN, "\xff"], 'text, then number' => ["\xff" => \INF], 'depth' => $nested(511), 'number, then object' => [\INF, new WriteSerializable('a')], 'recursion' => $linked] as $name => $end) {
            yield 'large array that ends with a wrong '.$name => [$product, static fn () => new WriteProduct(1, attributes: [...$rows, ...array_values($end), $end]), [], NotEncodableValueException::class];
        }
        yield 'arrays by reference' => [$product, static function () use ($rows) {
            foreach ($rows as &$row) {
                $row['id'] = 1;
            }

            return new WriteProduct(1, attributes: $rows);
        }];
        yield 'nested objects between chunks' => [$product, static function () {
            $product = new WriteProduct(0);
            for ($i = 1; $i < 200; ++$i) {
                $parent = new WriteProduct($i, str_repeat('x', $i % 50 ? 10 : 9000));
                $parent->related = $product;
                $product = $parent;
            }

            return $product;
        }];
        yield 'time zones' => [Type::list(Type::object(\DateTimeZone::class)), static fn () => [new \DateTimeZone('UTC'), new \DateTimeZone('Asia/Tokyo')]];
        yield 'empty list' => [Type::list($product), static fn () => []];
        yield 'null' => [Type::nullable($product), static fn () => null];
        yield 'uninitialized property' => [$product, static function () {
            $product = new WriteProduct(1);
            unset($product->name);

            return $product;
        }, [], \Error::class];
        yield 'hooks and transformers' => [Type::list(Type::object(WriteHooks::class)), static fn () => [new WriteHooks(1), new WriteHooks(2)], ['suffix' => '!']];
        yield 'error in a transformer' => [Type::list(Type::object(WriteHooks::class)), static fn () => [new WriteHooks(1), new WriteHooks(0)], [], \LogicException::class];
        yield 'generator' => [Type::iterable($product, Type::int()), static function () use ($products) {
            foreach ($products(400) as $product) {
                self::$calls[] = 'generator '.$product->id;
                yield $product;
            }
        }];
    }

    public function testDataIsReadWhenAChunkIsAskedFor()
    {
        $data = (static function () {
            for ($i = 0; $i < 3; ++$i) {
                self::$calls[] = $i;
                yield str_repeat((string) $i, 9000);
            }
        })();

        $writer = JsonStreamWriter::create([], $this->directory);
        $chunks = $writer->write($data, Type::iterable(Type::string(), Type::int()))->getIterator();
        self::assertSame([], self::$calls);

        $chunks->current();
        self::assertLessThan(3, \count(self::$calls));

        self::assertSame(\strlen('[,,]') + 3 * 9002, \strlen(implode('', iterator_to_array($chunks, false))));
        self::assertSame([0, 1, 2], self::$calls);
    }

    public function testExactText()
    {
        $writer = JsonStreamWriter::create([], $this->directory);
        $product = new WriteProduct(7, 'Chaise "é" /', 19.9, ['a' => [], 'b' => [1.0]]);
        $product->related = new WriteProduct(8);

        self::assertSame(
            '[{"uid":"0193b7b4-5b1c-7000-8000-000000000007","date":"2026-01-02T03:04:05+00:00","related":{"uid":"0193b7b4-5b1c-7000-8000-000000000008","date":"2026-01-02T03:04:05+00:00","id":8,"name":"Product","price":1.5,"attributes":[],"active":true},"id":7,"name":"Chaise \"é\" /","price":19.9,"attributes":{"a":[],"b":[1.0]},"active":true}]',
            (string) $writer->write([$product], Type::list(Type::object(WriteProduct::class)), ['date_time_format' => \DATE_ATOM]),
        );
    }

    private static function read(\Closure $write): array
    {
        self::$calls = [];
        $chunks = [];
        $error = null;
        try {
            foreach ($write() as $key => $chunk) {
                $chunks[] = [$key, $chunk];
                self::$calls[] = 'chunk';
            }
        } catch (\Throwable $e) {
            for ($error = []; $e; $e = $e->getPrevious()) {
                array_push($error, $e::class, $e->getMessage(), $e->getCode());
            }
        }

        return [$chunks, $error, self::$calls];
    }
}

class WriteProduct
{
    public Uuid $uid;
    public \DateTimeImmutable $date;
    public ?self $related = null;

    public function __construct(
        public int $id,
        public string $name = 'Product',
        public float $price = 1.5,
        public array $attributes = [],
        public bool $active = true,
    ) {
        $this->uid = Uuid::fromString(\sprintf('0193b7b4-5b1c-7000-8000-%012d', $id));
        $this->date = new \DateTimeImmutable('2026-01-02 03:04:05 UTC');
    }
}

class WriteHooks
{
    public string $label {
        get {
            JsonStreamWriteTest::$calls[] = 'label '.$this->id;

            return 'Label '.$this->id;
        }
    }

    #[ValueTransformer(nativeToStream: WriteTransformer::class)]
    public int $quantity = 5;

    public string $first = 'a';
    public string $second = 'b';
    public string $third = 'c';
    public string $fourth = 'd';

    public function __construct(
        public int $id,
    ) {
    }
}

class WriteTransformer implements PropertyValueTransformerInterface
{
    public function transform(mixed $value, array $options = []): string
    {
        $id = $options['_current_object']->id;
        JsonStreamWriteTest::$calls[] = 'transform '.$id;

        return $id ? $value.($options['suffix'] ?? '') : throw new \LogicException('No identifier.');
    }

    public static function getStreamValueType(): Type
    {
        return Type::string();
    }
}

class WriteSerializable implements \JsonSerializable
{
    public function __construct(
        private string $name,
    ) {
    }

    public function jsonSerialize(): array
    {
        JsonStreamWriteTest::$calls[] = 'serialize '.$this->name;

        return ['name' => $this->name];
    }
}
