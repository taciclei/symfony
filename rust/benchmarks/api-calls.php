<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\JsonPath\JsonCrawler;
use Symfony\Component\JsonStreamer\JsonStreamReader;
use Symfony\Component\JsonStreamer\JsonStreamWriter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer as MessengerSerializer;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Metadata\EnumMappingMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\PropertyTypeMappingMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionClassMetadataFactory as MapperClassMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionPropertyMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionPropertyNameCollectionFactory;
use Symfony\Component\ObjectMapper\ObjectMapper;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\MaxDepth;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $group, $iterations] = $argv;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}
if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix) && is_file($file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php')) {
            require $file;
        }
    }, true, true);
}

final class ApiPrice
{
    public function __construct(public readonly int $amount, public readonly string $currency)
    {
    }
}

final class ApiAddress
{
    public string $city = '';
    public ?self $billing = null;
    private string $street = '';

    public function setStreet(string $street): void
    {
        $this->street = $street;
    }

    public function getStreet(): string
    {
        return $this->street;
    }
}

final class ApiProduct
{
    /** @param string[] $tags */
    public function __construct(public readonly int $id, public readonly string $name, public readonly ApiPrice $price, public readonly DateTimeImmutable $created, public readonly array $tags)
    {
    }
}

#[DiscriminatorMap('type', ['card' => ApiCard::class, 'transfer' => ApiTransfer::class])]
abstract class ApiPayment
{
    public int $amount = 0;
}

final class ApiCard extends ApiPayment
{
    public string $number = '';
}

final class ApiTransfer extends ApiPayment
{
    public string $iban = '';
}

final class ApiPost
{
    public int $id = 0;
    public string $title = '';
    #[SerializedPath('[meta][views]')]
    public int $views = 0;
}

final class ApiStock
{
    public int $id;
    public string $name;
    public ApiCity $city;
    /** @var list<string> */
    public array $tags;
}

final class ApiCity
{
    public string $name;
    public int $quantity;
}

final class ApiCustomer
{
    private bool $active = true;

    public function __construct(private int $id, private string $name, private ?DateTimeImmutable $created)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreated(): ?DateTimeImmutable
    {
        return $this->created;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}

final class ApiEntry
{
    private string $title = '';
    private ?int $views = null;
    /** @var string[] */
    private array $tags = [];

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function setViews(?int $views): void
    {
        $this->views = $views;
    }

    public function getTags(): array
    {
        return $this->tags;
    }

    public function addTag(string $tag): void
    {
        $this->tags[] = $tag;
    }

    public function removeTag(string $tag): void
    {
        $this->tags = array_values(array_diff($this->tags, [$tag]));
    }
}

final class ApiBankAccount
{
    public function __construct(
        #[Assert\Country]
        public string $country = 'FR',
        #[Assert\Iban]
        public string $iban = 'FR7630006000011234567890189',
        #[Assert\DateTime]
        public string $date = '2027-01-02 03:04:05',
        #[Assert\Timezone]
        public string $timezone = 'Europe/Paris',
    ) {
    }
}

enum ApiStatus: string
{
    case Paid = 'paid';
    case Sent = 'sent';
}

final class ApiEvent
{
    public function __construct(public readonly ApiStatus $status, public readonly DateTimeImmutable $date)
    {
    }
}

final class ApiLine
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 20)]
        public readonly string $sku,
        #[Assert\Positive]
        public readonly int $quantity,
    ) {
    }
}

final class ApiOrder
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        public readonly string $email,
        #[Assert\Valid]
        public readonly ApiLine $line,
    ) {
    }
}

final class ApiBasket
{
    /** @param list<ApiLine> $lines */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        public string $email,
        #[Assert\Valid]
        public array $lines,
    ) {
    }

    // Rust does not know this constraint, so PHP keeps a part of this object.
    #[Assert\Callback]
    public function validateLines(ExecutionContextInterface $context): void
    {
        if (50 < count($this->lines)) {
            $context->addViolation('Too many lines.');
        }
    }
}

final class ApiCategory
{
    #[MaxDepth(2)]
    public ?self $parent = null;

    public function __construct(public int $id, public string $name)
    {
    }
}

$cases = [];
if ('serializer' === $group) {
    $serializer = new Serializer([
        new DateTimeNormalizer(),
        new ArrayDenormalizer(),
        new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, new ReflectionExtractor()),
    ], [new JsonEncoder(), new CsvEncoder(), new XmlEncoder()]);
    // Nothing but the constructors gives the types.
    $untyped = new Serializer([new DateTimeNormalizer(), new BackedEnumNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer()]);
    $products = [];
    for ($i = 0; $i < 20; ++$i) {
        $products[] = new ApiProduct($i, 'Product '.$i, new ApiPrice($i * 100, 'EUR'), new DateTimeImmutable('@'.(1767225600 + $i)), ['new', 'tag'.$i]);
    }
    $stock = new ApiStock();
    $order = '{"email":"ada@example.com","line":{"sku":"A-1","quantity":2}}';
    $lines = json_encode(array_fill(0, 20, ['sku' => 'A-1', 'quantity' => 2]));
    $messenger = new MessengerSerializer($serializer);
    $envelope = new Envelope(new ApiLine('A-1', 2));
    $stamped = $envelope->with(new BusNameStamp('messages'), new DelayStamp(100));
    $encoded = $messenger->encode($envelope);
    $encodedStamps = $messenger->encode($stamped);
    $rows = [];
    for ($i = 0; $i < 100; ++$i) {
        $rows[] = ['id' => $i, 'name' => 'Product '.$i, 'price' => $i * 1.25, 'active' => 0 === $i % 2, 'stock' => ['paris' => $i, 'lyon' => 100 - $i]];
    }
    $csv = $serializer->encode($rows, 'csv');
    $xml = $serializer->encode($rows, 'xml');
    $categories = [];
    for ($i = 0; $i < 20; ++$i) {
        $categories[] = $category = new ApiCategory($i, 'Category '.$i);
        for ($level = 0; $level < 3; ++$level) {
            $category = $category->parent = new ApiCategory($level, 'Level '.$level);
        }
    }
    $category = unserialize(serialize($categories[0]));
    $customers = [];
    for ($i = 0; $i < 20; ++$i) {
        $customers[] = new ApiCustomer($i, 'Customer '.$i, new DateTimeImmutable('@'.(1767225600 + $i)));
    }
    $payments = $articles = [];
    for ($i = 0; $i < 20; ++$i) {
        $payments[] = $i % 2 ? ['type' => 'card', 'amount' => $i, 'number' => '4242'] : ['type' => 'transfer', 'amount' => $i, 'iban' => 'FR76'];
        $articles[] = ['id' => $i, 'title' => 'Article '.$i, 'meta' => ['views' => $i * 10]];
    }
    $paymentObjects = $serializer->denormalize($payments, ApiPayment::class.'[]');
    $articleObjects = $serializer->denormalize($articles, ApiPost::class.'[]');
    $invalid = ['id' => 'one', 'title' => 2, 'meta' => ['views' => 'many']];
    $cases = [
        'csvEncode100' => [10, static fn () => $serializer->encode($rows, 'csv')],
        'csvDecode100' => [10, static fn () => $serializer->decode($csv, 'csv')],
        'xmlEncode100' => [10, static fn () => $serializer->encode($rows, 'xml')],
        'xmlDecode100' => [10, static fn () => $serializer->decode($xml, 'xml')],
        'serializeObject' => [1, static fn () => $serializer->serialize($products[0], 'json')],
        'serializeList20' => [10, static fn () => $serializer->serialize($products, 'json')],
        'normalizeGetters20' => [10, static fn () => $serializer->normalize($customers, 'json')],
        'normalizeValues100' => [10, static fn () => $serializer->normalize($rows, 'json')],
        'serializeArrays20' => [10, static fn () => $serializer->serialize(array_fill(0, 20, ['a' => 1, 'b' => ['c' => 'd']]), 'json')],
        'deserializeObject' => [1, static fn () => $serializer->deserialize($order, ApiOrder::class, 'json')],
        'deserializeList20' => [10, static fn () => $serializer->deserialize($lines, ApiLine::class.'[]', 'json')],
        'normalizeTypes20' => [10, static fn () => $serializer->normalize($paymentObjects)],
        'denormalizeTypes20' => [10, static fn () => $serializer->denormalize($payments, ApiPayment::class.'[]')],
        'denormalizeUntyped20' => [10, static fn () => $untyped->denormalize(array_fill(0, 20, ['sku' => 'A-1', 'quantity' => 2]), ApiLine::class.'[]')],
        'denormalizeValues20' => [10, static fn () => $untyped->denormalize(array_fill(0, 20, ['status' => 'paid', 'date' => '2026-01-02T03:04:05+00:00']), ApiEvent::class.'[]')],
        'chosenAttributes20' => [10, static fn () => $serializer->serialize($products, 'json', ['attributes' => ['id', 'name', 'price' => ['amount']]])],
        'normalizeCallbacks20' => [10, static fn () => $serializer->normalize($products, 'json', ['callbacks' => ['price' => static fn (ApiPrice $price) => $price->amount]])],
        'denormalizeArguments20' => [10, static fn () => $serializer->denormalize(array_fill(0, 20, ['sku' => 'A-1']), ApiLine::class.'[]', null, ['default_constructor_arguments' => [ApiLine::class => ['quantity' => 1]]])],
        'denormalizeMethods20' => [10, static fn () => $serializer->denormalize(array_fill(0, 20, ['title' => 'Rust', 'views' => 12, 'tags' => ['php', 'api']]), ApiEntry::class.'[]')],
        'populateObject' => [1, static fn () => $serializer->denormalize(['id' => 3, 'name' => 'Lamp', 'city' => ['name' => 'Lyon', 'quantity' => 4]], ApiStock::class, null, ['object_to_populate' => $stock])],
        'populateNested' => [1, static fn () => $serializer->denormalize(['name' => 'Lamp', 'parent' => ['name' => 'Home', 'parent' => ['id' => 5]]], ApiCategory::class, null, ['object_to_populate' => $category, 'deep_object_to_populate' => true])],
        'requireAll' => [1, static fn () => $serializer->denormalize(['sku' => 'A-1', 'quantity' => 2], ApiLine::class, null, ['require_all_properties' => true])],
        'serializeDepth20' => [10, static fn () => $serializer->serialize($categories, 'json', ['enable_max_depth' => true])],
        'normalizePaths20' => [10, static fn () => $serializer->normalize($articleObjects)],
        'denormalizePaths20' => [10, static fn () => $serializer->denormalize($articles, ApiPost::class.'[]')],
        'denormalizeErrors3' => [4, static function () use ($serializer, $invalid): array {
            try {
                $serializer->denormalize($invalid, ApiPost::class, null, ['collect_denormalization_errors' => true]);
            } catch (PartialDenormalizationException $e) {
                return array_map(static fn ($error) => [$error->getPath(), $error->getMessage()], $e->getNotNormalizableValueErrors());
            }

            return [];
        }],
        'messageEncode' => [1, static fn () => $messenger->encode($envelope)],
        'messageDecode' => [1, static fn () => $messenger->decode($encoded)],
        'messageStampsEncode' => [1, static fn () => $messenger->encode($stamped)],
        'messageStampsDecode' => [1, static fn () => $messenger->decode($encodedStamps)],
    ];
} elseif ('validator' === $group) {
    $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    $valid = new ApiOrder('ada@example.com', new ApiLine('A-1', 2));
    $invalid = new ApiOrder('ada', new ApiLine('', -1));
    $list = array_map(static fn (int $i) => new ApiOrder('ada@example.com', new ApiLine('A-'.$i, $i)), range(1, 20));
    $field = new ApiOrder('ada', new ApiLine('A-1', 2));
    $lines = [...$list, $invalid];
    $constraints = [new Assert\NotBlank(), new Assert\Email()];
    $payments = array_map(static fn () => new ApiBankAccount(), range(1, 20));
    $basket = static fn (int $count) => new ApiBasket('ada@example.com', array_map(static fn (int $i) => new ApiLine('A-'.$i, $i), range(1, $count)));
    [$basket3, $basket50] = [$basket(3), $basket(50)];
    $payload = ['email' => 'ada@example.com', 'lines' => [['sku' => 'A-1', 'quantity' => 2], ['sku' => 'A-2', 'quantity' => 1]]];
    $shape = new Assert\Collection([
        'email' => [new Assert\NotBlank(), new Assert\Email()],
        'lines' => new Assert\All([new Assert\Collection(['sku' => new Assert\NotBlank(), 'quantity' => new Assert\Positive()])]),
    ]);
    $cases = [
        'validObject' => [1, static fn () => $validator->validate($valid)],
        'validList20' => [10, static fn () => $validator->validate($list)],
        'validListConstraint20' => [10, static fn () => $validator->validate($list, new Assert\Valid())],
        'validGroups' => [1, static fn () => $validator->validate($valid, null, ['Default', 'create'])],
        'invalidObject' => [1, static fn () => $validator->validate($invalid)],
        'invalidField' => [1, static fn () => $validator->validate($field)],
        'invalidList20' => [10, static fn () => $validator->validate($lines)],
        'validValue' => [1, static fn () => $validator->validate('ada@example.com', $constraints)],
        'validCallback3' => [2, static fn () => $validator->validate($basket3)],
        'validCallback50' => [20, static fn () => $validator->validate($basket50)],
        'validCodes20' => [20, static fn () => $validator->validate($payments)],
        'validCollection' => [2, static fn () => $validator->validate($payload, $shape)],
    ];
} elseif ('yaml' === $group) {
    $services = "services:\n    _defaults:\n        autowire: true\n        autoconfigure: true\n";
    for ($i = 0; $i < 20; ++$i) {
        $services .= "    App\\Service\\Handler$i:\n        arguments: ['@logger', '%kernel.project_dir%/var', { debug: true, level: $i }]\n        tags: [{ name: app.handler, priority: $i }]\n";
    }
    $named = $services."    App\\Clock \$clock: '@app.clock'\n";
    $quoted = "title: \"Caf\\u00e9\"\ntext: |\n    first line\n    second line\nitems:\n    - 'one'\n    - \"two\"\n    - 3.5\n";
    $data = Yaml::parse($services);
    $cases = [
        'parseServices20' => [20, static fn () => Yaml::parse($services)],
        'parseNamedServices20' => [20, static fn () => Yaml::parse($named)],
        'parseText' => [2, static fn () => Yaml::parse($quoted)],
        'parseInline' => [1, static fn () => Yaml::parse('{ name: app, priority: 10, tags: [a, b] }')],
        'dumpServices20' => [20, static fn () => Yaml::dump($data, 4)],
    ];
} elseif ('property' === $group) {
    $accessor = PropertyAccess::createPropertyAccessor();
    $product = new ApiProduct(1, 'Product', new ApiPrice(100, 'EUR'), new DateTimeImmutable('@0'), ['new', 'sale']);
    $nested = ['items' => [['name' => 'first'], ['name' => 'second']]];
    $address = new ApiAddress();
    $address->billing = new ApiAddress();
    $cases = [
        'readProperty' => [1, static fn () => $accessor->getValue($product, 'name')],
        'readNested' => [1, static fn () => $accessor->getValue($product, 'price.currency')],
        'readIndex' => [1, static fn () => $accessor->getValue($nested, '[items][1][name]')],
        'readable' => [1, static fn () => $accessor->isReadable($product, 'price.currency')],
        'writeProperty' => [1, static fn () => $accessor->setValue($address, 'city', 'Paris')],
        'writeSetter' => [1, static fn () => $accessor->setValue($address, 'street', 'Main street')],
        'writeNested' => [1, static fn () => $accessor->setValue($address, 'billing.city', 'Lyon')],
        'writeKey' => [1, static fn () => $accessor->setValue($nested, '[items][new]', 'third')],
        'parsePath' => [1, static fn () => new PropertyPath('items[1].price.amount')],
    ];
} elseif ('json-path' === $group) {
    $user = '{"data":{"user":{"email":"ada@example.com","roles":["admin","editor"]}}}';
    $items = [];
    for ($i = 0; $i < 100; ++$i) {
        $items[] = ['id' => $i, 'name' => 'Product '.$i, 'price' => $i * 1.5, 'tags' => ['new', 'tag'.$i], 'stock' => ['paris' => $i, 'lyon' => 100 - $i]];
    }
    $catalog = json_encode(['items' => $items]);
    $find = static fn (string $json, string $query) => static fn () => (new JsonCrawler($json))->find($query);
    $cases = [
        'smallPath' => [1, $find($user, '$.data.user.email')],
        'smallDescendant' => [1, $find($user, '$..email')],
        'itemOf100' => [20, $find($catalog, '$.items[42].name')],
        'names100' => [20, $find($catalog, '$.items[*].name')],
        'filter100' => [40, $find($catalog, '$.items[?@.price > 100].id')],
        'filterTwice100' => [40, $find($catalog, '$.items[?@.price > 100 && @.stock.paris < 90].name')],
        'descendant100' => [40, $find($catalog, '$..paris')],
        'filterMatch100' => [40, $find($catalog, '$.items[?match(@.name, "Product 1.*")].id')],
    ];
} elseif ('json-streamer' === $group) {
    // The generated files depend on the sources, so that each process writes its own.
    $readers = sys_get_temp_dir().'/sf-json-readers-'.getmypid();
    $writers = sys_get_temp_dir().'/sf-json-writers-'.getmypid();
    register_shutdown_function(static function () use ($readers, $writers): void {
        foreach ([$readers, $writers] as $files) {
            array_map(unlink(...), glob($files.'/*'));
            rmdir($files);
        }
    });
    $writer = JsonStreamWriter::create(streamWritersDir: $writers);
    $stocks = static function (int $count): array {
        $stocks = [];
        for ($i = 0; $i < $count; ++$i) {
            $stocks[] = $stock = new ApiStock();
            [$stock->id, $stock->name, $stock->tags] = [$i, 'Product '.$i, ['new', 'tag'.$i]];
            $stock->city = new ApiCity();
            [$stock->city->name, $stock->city->quantity] = ['Paris', $i];
        }

        return $stocks;
    };
    $reader = JsonStreamReader::create(streamReadersDir: $readers);
    $stream = static function (int $count, int $flags = 0) {
        $items = [];
        for ($i = 0; $i < $count; ++$i) {
            $items[] = ['id' => $i, 'name' => 'Product '.$i, 'city' => ['name' => 'Paris', 'quantity' => $i], 'tags' => ['new', 'tag'.$i]];
        }
        fwrite($stream = fopen('php://memory', 'w+'), json_encode($items, $flags));

        return $stream;
    };
    $list = Type::list(Type::object(ApiStock::class));
    $cities = array_map(static fn (int $i) => ['name' => 'City '.$i, 'quantity' => $i], range(1, 1000));
    fwrite($object = fopen('php://memory', 'w+'), json_encode(array_combine(array_map(static fn (int $i) => 'city'.$i, range(1, 1000)), $cities)));
    $iterable = Type::iterable(Type::object(ApiStock::class), Type::int(), true);
    $read = static function (mixed $input, Type $type) use ($reader): Closure {
        return static function () use ($reader, $input, $type): array {
            $names = [];
            foreach ($reader->read($input, $type) as $item) {
                $names[] = $item->name;
            }

            return $names;
        };
    };
    $write = static fn (array $data): Closure => static fn (): string => (string) $writer->write($data, $list);
    $cases = [
        'writeListOf1' => [1, $write($stocks(1))],
        'writeListOf20' => [10, $write($stocks(20))],
        'writeListOf1000' => [200, $write($stocks(1000))],
        'listOf1' => [1, $read($stream(1), $list)],
        'listOf20' => [10, $read($stream(20), $list)],
        'listOf1000' => [200, $read($stream(1000), $list)],
        'indentedList1000' => [200, $read($stream(1000, \JSON_PRETTY_PRINT), $list)],
        'iterable1000' => [200, $read($stream(1000), $iterable)],
        'object1000' => [200, $read($object, Type::dict(Type::object(ApiCity::class)))],
    ];
} elseif ('mime' === $group) {
    $date = new DateTimeImmutable('@1767225600');
    // Addresses need a package that this runtime does not have.
    $headers = static function (string $subject) use ($date): string {
        $headers = (new Headers())->addTextHeader('Subject', $subject)->addTextHeader('MIME-Version', '1.0')->addDateHeader('Date', $date);

        return $headers->toString().(new TextPart('Your order is ready.'))->toString();
    };
    $references = new UnstructuredHeader('X-References', implode(' ', array_map(static fn (int $i) => 'order-'.$i.'@example.com', range(1, 20))));
    // The boundary of a form is random, so that only the parts are compared.
    $parts = static fn (FormDataPart $form) => implode("\n", array_map(static fn (TextPart $part) => $part->toString(), $form->getParts()));
    $fields = array_combine(array_map(static fn (int $i) => 'field'.$i, range(1, 20)), array_fill(0, 20, 'value'));
    $cases = [
        'headers' => [1, static fn () => $headers('Order 12')],
        'headersAccents' => [1, static fn () => $headers('Votre commande a été expédiée à Montréal')],
        'longHeader' => [1, static fn () => $references->toString()],
        'form20' => [10, static fn () => $parts(new FormDataPart($fields))],
        'formFile' => [1, static fn () => $parts(new FormDataPart(['name' => 'Ada', 'file' => new DataPart('content', 'résumé.txt', 'text/plain')]))],
    ];
} elseif ('error' === $group) {
    $frame = ['file' => '/app/src/Controller/OrderController.php', 'line' => 12, 'function' => 'create', 'class' => 'App\\Controller\\OrderController', 'type' => '->'];
    $trace = static fn (int $count) => static fn () => (new FlattenException())->setTrace(array_fill(0, $count, $frame), '/app/public/index.php', 9)->getTrace();
    $kernel = new class implements HttpKernelInterface {
        public function handle(Symfony\Component\HttpFoundation\Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Symfony\Component\HttpFoundation\Response
        {
            return new Symfony\Component\HttpFoundation\Response();
        }
    };
    $listener = new ErrorListener(null);
    $event = new ExceptionEvent($kernel, new Symfony\Component\HttpFoundation\Request(), HttpKernelInterface::MAIN_REQUEST, new NotFoundHttpException('Not found.'));
    $cases = [
        'trace5' => [1, $trace(5)],
        'trace50' => [5, $trace(50)],
        'logException' => [1, static function () use ($listener, $event): string {
            $listener->logKernelException($event);

            return $event->getThrowable()->getMessage();
        }],
    ];
} elseif ('object-mapper' === $group) {
    final class ApiArticle
    {
        private int $id = 12;
        private string $title = 'Article';
        private string $summary = 'A short summary.';
        private float $price = 9.9;
        private int $stock = 3;
        private bool $active = true;
        private ?string $code = 'A-12';
        private array $tags = ['new', 'sale'];
        private DateTimeImmutable $createdAt;

        public function __construct()
        {
            $this->createdAt = new DateTimeImmutable('2026-01-01');
        }

        public function getCreatedAt(): DateTimeImmutable
        {
            return $this->createdAt;
        }

        public function getId(): int
        {
            return $this->id;
        }

        public function getTitle(): string
        {
            return $this->title;
        }

        public function getSummary(): string
        {
            return $this->summary;
        }

        public function getPrice(): float
        {
            return $this->price;
        }

        public function getStock(): int
        {
            return $this->stock;
        }

        public function isActive(): bool
        {
            return $this->active;
        }

        public function getCode(): ?string
        {
            return $this->code;
        }

        public function getTags(): array
        {
            return $this->tags;
        }
    }

    final class ApiArticleOutput
    {
        public int $id;
        public string $title;
        public string $summary;
        public float $price;
        public int $stock;
        public bool $active;
        public ?string $code;
        public array $tags;
        public DateTimeImmutable $createdAt;
    }

    final class ApiArticleRecord
    {
        public function __construct(
            public readonly int $id = 12,
            public readonly string $title = 'Article',
            public readonly string $summary = 'A short summary.',
            public readonly float $price = 9.9,
            public readonly int $stock = 3,
            public readonly bool $active = true,
            public readonly ?string $code = 'A-12',
            public readonly array $tags = ['new', 'sale'],
            public readonly DateTimeImmutable $createdAt = new DateTimeImmutable('2026-01-01'),
        ) {
        }
    }

    final class ApiArticleInput
    {
        public string $title = 'Article';
        public string $summary = 'A short summary.';
        public float $price = 9.9;
        public int $stock = 3;
        public bool $active = true;
    }

    final class ApiArticleEntity
    {
        private string $title;
        private string $summary;
        private float $price;
        private int $stock;
        private bool $active;

        public function setTitle(string $title): static
        {
            $this->title = $title;

            return $this;
        }

        public function setSummary(string $summary): static
        {
            $this->summary = $summary;

            return $this;
        }

        public function setPrice(float $price): static
        {
            $this->price = $price;

            return $this;
        }

        public function setStock(int $stock): static
        {
            $this->stock = $stock;

            return $this;
        }

        public function setActive(bool $active): static
        {
            $this->active = $active;

            return $this;
        }
    }

    final class ApiRenamedArticle
    {
        #[Map(target: 'title')]
        public string $name = 'Article';
        #[Map(target: 'summary')]
        public string $description = 'A short summary.';
        public float $price = 9.9;
        public int $stock = 3;
        public bool $active = true;
    }

    // The services of FrameworkBundle, without their cache.
    $metadata = new PropertyTypeMappingMetadataFactory(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory()));
    $classes = new MapperClassMetadataFactory($metadata);
    $extractor = new ReflectionExtractor();
    $accessor = PropertyAccess::createPropertyAccessor();
    $mapper = new ObjectMapper($metadata, $accessor, classMetadataFactory: $classes, propertyNameCollectionFactory: new ReflectionPropertyNameCollectionFactory(), propertyMetadataFactory: new ReflectionPropertyMetadataFactory($metadata, $classes, $accessor, $extractor, $extractor));
    $article = new ApiArticle();
    $record = new ApiArticleRecord();
    $output = new ApiArticleOutput();
    $input = new ApiArticleInput();
    $renamed = new ApiRenamedArticle();
    $cases = [
        'getters' => [1, static fn () => $mapper->map($article, ApiArticleOutput::class)],
        'gettersToConstructor' => [1, static fn () => $mapper->map($article, ApiArticleRecord::class)],
        'properties' => [1, static fn () => $mapper->map($record, ApiArticleOutput::class)],
        'existingObject' => [1, static fn () => $mapper->map($record, $output)],
        'setters' => [1, static fn () => $mapper->map($input, ApiArticleEntity::class)],
        'renamed' => [1, static fn () => $mapper->map($renamed, ApiArticleOutput::class)],
        'list100' => [100, static fn () => array_map(static fn () => $mapper->map($article, ApiArticleOutput::class), range(1, 100))],
    ];
} elseif ('uid' === $group) {
    $uuid = Uuid::fromString('01890a5d-ac96-774b-bcce-b302099a8057');
    $ulid = Ulid::fromString('01H45T3B4PEX5VSKNK084SN02Q');
    $base58 = $uuid->toBase58();
    $binary = $uuid->toBinary();
    $rows = array_map(static fn (int $i): string => hash('xxh128', (string) $i, true), range(1, 100));
    $cases = [
        'uuidToBase58' => [1, static fn () => $uuid->toBase58()],
        'uuidFromBase58' => [1, static fn () => Uuid::fromBase58($base58)],
        'uuidToBase32' => [1, static fn () => $uuid->toBase32()],
        'uuidFromBinary' => [1, static fn () => Uuid::fromBinary($binary)],
        'ulidToBinary' => [1, static fn () => $ulid->toBinary()],
        'ulidToRfc4122' => [1, static fn () => $ulid->toRfc4122()],
        'ulidFromBinary' => [1, static fn () => Ulid::fromBinary($binary)],
        'list100' => [100, static fn () => array_map(static fn (string $row) => Ulid::fromBinary($row)->toBase58(), $rows)],
    ];
} elseif ('http' === $group) {
    $accept = 'application/ld+json, application/json;q=0.9, text/html;level=1;q=0.8, */*;q=0.1';
    $header = AcceptHeader::fromString($accept);
    $cookie = Cookie::create('session', 'value', 1900000000);
    $deleted = Cookie::create('session', null, 1);
    // The results do not contain the current time.
    $cases = [
        'acceptItems' => [1, static fn () => AcceptHeader::fromString($accept)->all()],
        'acceptGet' => [1, static fn () => $header->get('application/json')],
        'acceptWildcard' => [2, static fn () => $header->get('image/png')],
        'cookieWithDate' => [1, static fn () => strstr((string) $cookie, '; Max-Age', true)],
        'cookieDeleted' => [1, static fn () => strlen((string) $deleted)],
    ];
}

$probe = ['serializer' => Serializer::class, 'validator' => Validation::class, 'yaml' => Yaml::class, 'property' => PropertyPath::class, 'json-path' => JsonCrawler::class, 'json-streamer' => JsonStreamReader::class, 'mime' => Headers::class, 'error' => FlattenException::class, 'object-mapper' => ObjectMapper::class, 'uid' => Uuid::class, 'http' => AcceptHeader::class][$group];
if (!str_starts_with((new ReflectionClass($probe))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected source of '.$probe.'.');
}

$results = $outputs = [];
foreach ($cases as $name => [$scale, $call]) {
    $count = max(1, intdiv((int) $iterations, $scale));
    $expected = $call();
    for ($i = -100; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $call();
    }
    $results[$name] = (hrtime(true) - $start) / $count;
    if ($result != $expected) {
        throw new LogicException('Unstable result of '.$name.'.');
    }
    // The violations are compared as text: their objects refer to the whole validation.
    $outputs[$name] = hash('xxh128', $result instanceof Stringable ? (string) $result : serialize($result));
}
echo json_encode(['timings' => $results, 'outputs' => $outputs], JSON_THROW_ON_ERROR);
