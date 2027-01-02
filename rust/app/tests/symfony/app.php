<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// The application of tests/shop.rs, written with Symfony.

namespace Shop;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Kernel as Base;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Cache\CacheInterface;

final class Money
{
    public function __construct(public readonly int $amount, public readonly string $currency)
    {
    }
}
final class Product
{
    /** @param string[] $tags */
    public function __construct(public readonly int $id, public readonly string $name, public readonly Money $price, public readonly \DateTimeImmutable $createdAt, public readonly array $tags, private readonly bool $active = true)
    {
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
final class Line
{
    public function __construct(#[Assert\NotBlank, Assert\Length(max: 20)] public readonly string $sku, #[Assert\Positive] public readonly int $quantity)
    {
    }
}
final class Order
{
    /** @param Line[] $lines */
    public function __construct(#[Assert\NotBlank, Assert\Email] public readonly string $email, #[Assert\Valid, Assert\Count(min: 1)] public readonly array $lines, #[Assert\Length(max: 200)] public readonly ?string $note = null)
    {
    }
}
final class Filter
{
    public function __construct(#[Assert\Positive] public readonly int $page = 1, #[Assert\Range(min: 1, max: 100)] public readonly int $limit = 30, #[Assert\Choice(choices: ['name', 'price'])] public readonly string $sort = 'name')
    {
    }
}
final class Products
{
    private array $all = [];

    public function __construct(private CacheInterface $cache)
    {
    }

    public function get(int $id): ?Product
    {
        return $id > 1000 ? null : $this->cache->get('product_'.$id, static fn () => self::make($id));
    }

    /** @return Product[] */
    public function page(Filter $f): array
    {
        return array_map(fn (int $id) => $this->all[$id] ??= self::make($id), range(($f->page - 1) * $f->limit + 1, $f->page * $f->limit));
    }

    private static function make(int $id): Product
    {
        return new Product($id, "Produit $id", new Money($id * 100, 'EUR'), new \DateTimeImmutable('2026-01-01T00:00:00Z'), ['neuf', 'promo']);
    }
}
class TokenHandler implements AccessTokenHandlerInterface
{
    public function getUserBadgeFrom(#[\SensitiveParameter] string $t): UserBadge
    {
        if ('jeton-lecteur' === $t) {
            return new UserBadge('bob');
        }
        if (!hash_equals('jeton-essai', $t)) {
            throw new BadCredentialsException();
        }

        return new UserBadge('ada');
    }
}
#[Route('/api', name: 'api_', format: 'json')]
class Api extends AbstractController
{
    public function __construct(private Products $products)
    {
    }

    #[Route('/products', name: 'products', methods: 'GET')]
    public function list(#[MapQueryString] Filter $filter = new Filter()): JsonResponse
    {
        return $this->json(['items' => $this->products->page($filter), 'next' => $this->generateUrl('api_products', ['page' => $filter->page + 1, 'sort' => $filter->sort])]);
    }

    #[Route('/products/{id}', name: 'product', requirements: ['id' => '\d+'], methods: 'GET')]
    public function show(int $id): JsonResponse
    {
        return $this->json($this->products->get($id) ?? throw $this->createNotFoundException());
    }

    #[Route('/orders', name: 'order', methods: 'POST')]
    public function order(#[MapRequestPayload] Order $order): JsonResponse
    {
        return $this->json(['id' => 7, 'lines' => \count($order->lines)], 201, ['Location' => $this->generateUrl('api_product', ['id' => 7])]);
    }
}
/** Not part of the shop: more types and constraints than it uses. */
final class Sample
{
    /**
     * @param string[]   $tags
     * @param int[]|null $pair
     */
    public function __construct(
        #[Assert\Length(exactly: 3)] public readonly string $code,
        #[Assert\Length(min: 2)] public readonly string $name,
        #[Assert\Range(min: 0, max: 1.5)] public readonly float $ratio,
        public readonly bool $active,
        #[Assert\Count(min: 1, max: 2)] public readonly array $tags,
        #[Assert\NotBlank] public readonly ?string $title = 'none',
        #[Assert\Positive] public readonly ?int $rank = null,
        #[Assert\Length(min: 2, max: 5), Assert\Email] public readonly string $short = 'a@b.c',
        #[Assert\Valid] public readonly ?Money $price = null,
        #[Assert\Count(exactly: 2)] public readonly ?array $pair = null,
        #[Assert\Length(max: 1)] public readonly string $one = '',
        #[Assert\Choice(choices: [1, 2])] public readonly int $level = 1,
    ) {
    }
}
enum Status: string
{
    case Draft = 'draft';
    case Live = 'live';
}
enum Level: int
{
    case Low = 1;
    case Zero = 0;
    case Below = -2;
}
/** The types that JSON does not have. */
final class Event
{
    /**
     * @param Status[]             $states
     * @param \DateTimeImmutable[] $days
     * @param Uuid[]|null          $links
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly \DateTimeImmutable $at,
        public readonly Status $status,
        #[Assert\NotNull] public readonly ?\DateTimeImmutable $end = new \DateTimeImmutable('2026-01-01T00:00:00Z'),
        public readonly ?Uuid $parent = null,
        public readonly ?Level $level = null,
        public readonly array $states = [],
        public readonly array $days = [],
        public readonly ?array $links = null,
        #[Assert\NotBlank] public readonly Level $other = Level::Low,
    ) {
    }
}
/** The constraints that Sample does not have. */
final class Rules
{
    public function __construct(
        #[Assert\NotNull] public readonly ?string $set = 'a',
        #[Assert\Regex('/^[a-z&&]+$/')] public readonly string $word = 'a',
        #[Assert\Regex('/^\w[^\W\d]\/?$/iu')] public readonly string $wide = 'ab',
        #[Assert\Regex('#<script|\$#i', match: false)] public readonly ?string $clean = null,
        #[Assert\Url] public readonly string $url = '',
        #[Assert\Url(protocols: ['ftp', 'https'], relativeProtocol: true, requireTld: false)] public readonly ?string $link = null,
        #[Assert\Uuid] public readonly string $uuid = '',
        #[Assert\Uuid(versions: [4, 8])] public readonly string $random = '',
        #[Assert\Uuid(versions: Assert\Uuid::TIME_BASED_VERSIONS)] public readonly string $dated = '',
        #[Assert\Uuid(strict: false)] public readonly ?string $loose = null,
        #[Assert\GreaterThan(0), Assert\LessThan(10)] public readonly int $count = 1,
        #[Assert\GreaterThanOrEqual(0.5), Assert\LessThanOrEqual(2)] public readonly float $ratio = 1.0,
        #[Assert\GreaterThanOrEqual(-3), Assert\LessThanOrEqual(3.5)] public readonly ?int $offset = null,
    ) {
    }
}
/** The comparisons, and the texts with a date or an address. */
final class Bounds
{
    public function __construct(
        #[Assert\GreaterThan('2026-01-01')] public readonly ?\DateTimeImmutable $after = null,
        #[Assert\GreaterThanOrEqual('2026-01-01T12:00:00+02:00'), Assert\LessThanOrEqual('2026-12-31 23:59:59.5')] public readonly ?\DateTimeImmutable $within = null,
        #[Assert\LessThan('today')] public readonly ?\DateTimeImmutable $past = null,
        #[Assert\GreaterThan('now')] public readonly ?\DateTimeImmutable $future = null,
        #[Assert\EqualTo('2026-05-01 09:30'), Assert\NotEqualTo('2026-05-01')] public readonly ?\DateTimeImmutable $exact = null,
        #[Assert\NotEqualTo('2026-05-01')] public readonly ?\DateTimeImmutable $other = null,
        #[Assert\Range(min: '1500-02-01', max: '2026-06-30')] public readonly ?\DateTimeImmutable $period = null,
        #[Assert\GreaterThan('b')] public readonly ?string $word = null,
        #[Assert\LessThanOrEqual('10')] public readonly ?string $version = null,
        #[Assert\EqualTo('1.0')] public readonly ?string $same = null,
        #[Assert\NotEqualTo('1e1'), Assert\GreaterThanOrEqual(''), Assert\LessThan('~')] public readonly ?string $different = null,
        #[Assert\EqualTo(3)] public readonly ?int $three = null,
        #[Assert\NotEqualTo(5), Assert\PositiveOrZero] public readonly ?int $notFive = null,
        #[Assert\DivisibleBy(4), Assert\NegativeOrZero] public readonly ?int $fourth = null,
        #[Assert\DivisibleBy(0.1)] public readonly ?int $step = null,
        #[Assert\DivisibleBy(0.1), Assert\NotEqualTo(0.5)] public readonly ?float $tenth = null,
        #[Assert\DivisibleBy(3), Assert\EqualTo(6), Assert\Negative] public readonly ?float $third = null,
        #[Assert\IsTrue] public readonly ?bool $accepted = null,
        #[Assert\IsFalse] public readonly ?bool $refused = null,
        #[Assert\Date] public readonly string $date = '',
        #[Assert\Time] public readonly string $time = '',
        #[Assert\Time(withSeconds: false)] public readonly ?string $minutes = null,
        #[Assert\DateTime] public readonly string $moment = '',
        #[Assert\DateTime('j/n/Y \\a\t G:i')] public readonly ?string $written = null,
        #[Assert\Ip] public readonly string $ip = '',
        #[Assert\Ip(version: Assert\Ip::V6)] public readonly ?string $ipv6 = null,
        #[Assert\Ip(version: Assert\Ip::ALL)] public readonly ?string $anyIp = null,
        #[Assert\Ip(version: Assert\Ip::ALL_ONLY_PUBLIC)] public readonly ?string $publicIp = null,
    ) {
    }
}
/** The constraints of the values of a list. */
final class Lists
{
    /**
     * @param string[]             $texts
     * @param int[]                $integers
     * @param float[]              $floats
     * @param bool[]               $booleans
     * @param Status[]             $states
     * @param \DateTimeImmutable[] $days
     * @param Uuid[]               $links
     * @param string[][]           $groups
     * @param Money[]              $prices
     * @param string[]|null        $emails
     */
    public function __construct(
        #[Assert\Unique, Assert\All([new Assert\NotBlank(), new Assert\Length(max: 3)])] public readonly array $texts = [],
        #[Assert\All(new Assert\Positive()), Assert\Unique] public readonly array $integers = [],
        #[Assert\Unique, Assert\All([new Assert\DivisibleBy(0.5)])] public readonly array $floats = [],
        #[Assert\Unique] public readonly array $booleans = [],
        #[Assert\Unique] public readonly array $states = [],
        #[Assert\Unique, Assert\All([new Assert\GreaterThan('2026-01-01'), new Assert\LessThan('2027-01-01')])] public readonly array $days = [],
        #[Assert\Unique] public readonly array $links = [],
        #[Assert\Unique, Assert\All([new Assert\Count(min: 1), new Assert\All([new Assert\Choice(choices: ['a', 'b'])])])] public readonly array $groups = [],
        #[Assert\Unique, Assert\Valid] public readonly array $prices = [],
        #[Assert\All(new Assert\Email())] public readonly ?array $emails = null,
    ) {
    }
}
final class Part
{
    public function __construct(
        #[Assert\NotBlank] public readonly string $name = 'a',
        #[Assert\Positive(groups: ['create'])] public readonly int $size = 1,
        #[Assert\Length(max: 2, groups: ['Default', 'update', 'create'])] public readonly string $code = '',
        #[Assert\NotBlank(groups: ['Part'])] public readonly string $own = '',
    ) {
    }
}
/** The validation groups. */
final class Grouped
{
    /**
     * @param string[]             $tags
     * @param \DateTimeImmutable[] $days
     * @param Part[]               $parts
     */
    public function __construct(
        #[Assert\Length(max: 3), Assert\NotBlank(groups: ['create'])] public readonly string $title = '',
        #[Assert\Positive(groups: ['create', 'update']), Assert\LessThan(5)] public readonly int $count = 1,
        #[Assert\All([new Assert\NotBlank(), new Assert\Length(max: 2)], groups: ['create', 'update']), Assert\Count(min: 1, groups: ['Default', 'update'])] public readonly array $tags = ['a'],
        #[Assert\All([new Assert\GreaterThan('2026-01-01')], groups: ['create', 'update'])] public readonly array $days = [],
        #[Assert\Valid, Assert\Unique(groups: ['create'])] public readonly array $parts = [],
        #[Assert\Valid(groups: ['update', 'create']), Assert\NotNull(groups: ['update'])] public readonly ?Part $main = new Part(),
        #[Assert\Valid(groups: ['Default']), Assert\NotNull] public readonly ?Part $spare = new Part(),
        #[Assert\NotBlank(groups: ['Grouped'])] public readonly ?string $own = 'a',
    ) {
    }
}
final class Target
{
    /**
     * @param string[] $names
     * @param string[] $values
     */
    public function __construct(public readonly string $route, public readonly array $names = [], public readonly array $values = [])
    {
    }
}
final class Holder
{
    public function __construct(public readonly Money $price)
    {
    }
}
class Check extends AbstractController
{
    #[Route('/check', name: 'check', methods: ['POST', 'PUT'])]
    public function check(#[MapRequestPayload] Sample $sample): JsonResponse
    {
        return $this->json($sample);
    }

    #[Route('/check/holder', name: 'holder', methods: 'POST')]
    public function holder(#[MapRequestPayload] Holder $holder): JsonResponse
    {
        return $this->json($holder);
    }

    #[Route('/check/query', name: 'check_query', methods: 'GET')]
    public function query(#[MapQueryString] Sample $sample): JsonResponse
    {
        return $this->json($sample);
    }

    #[Route('/check/event', name: 'event', methods: 'POST')]
    public function event(#[MapRequestPayload] Event $event): JsonResponse
    {
        return $this->json($event);
    }

    #[Route('/check/event', name: 'event_query', methods: 'GET')]
    public function eventQuery(#[MapQueryString] Event $event): JsonResponse
    {
        return $this->json($event);
    }

    #[Route('/check/rules', name: 'rules', methods: 'POST')]
    public function rules(#[MapRequestPayload] Rules $rules): JsonResponse
    {
        return $this->json($rules);
    }

    #[Route('/check/rules', name: 'rules_query', methods: 'GET')]
    public function rulesQuery(#[MapQueryString] Rules $rules): JsonResponse
    {
        return $this->json($rules);
    }

    #[Route('/check/bounds', name: 'bounds', methods: 'POST')]
    public function bounds(#[MapRequestPayload] Bounds $bounds): JsonResponse
    {
        return $this->json($bounds);
    }

    #[Route('/check/bounds', name: 'bounds_query', methods: 'GET')]
    public function boundsQuery(#[MapQueryString] Bounds $bounds): JsonResponse
    {
        return $this->json($bounds);
    }

    #[Route('/check/lists', name: 'lists', methods: 'POST')]
    public function lists(#[MapRequestPayload] Lists $lists): JsonResponse
    {
        return $this->json($lists);
    }

    #[Route('/check/groups', name: 'groups', methods: 'POST')]
    public function groups(#[MapRequestPayload] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/groups/create', name: 'groups_create', methods: 'POST')]
    public function groupsCreate(#[MapRequestPayload(validationGroups: ['create'])] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/groups/create', name: 'groups_query', methods: 'GET')]
    public function groupsQuery(#[MapQueryString(validationGroups: 'create')] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/groups/update', name: 'groups_update', methods: 'POST')]
    public function groupsUpdate(#[MapRequestPayload(validationGroups: ['update', 'Default', 'create'])] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/groups/all', name: 'groups_all', methods: 'POST')]
    public function groupsAll(#[MapRequestPayload(validationGroups: ['Default', 'create', 'update', 'Grouped', 'none'])] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/groups/own', name: 'groups_own', methods: 'POST')]
    public function groupsOwn(#[MapRequestPayload(validationGroups: ['Grouped'])] Grouped $grouped): JsonResponse
    {
        return $this->json($grouped);
    }

    #[Route('/check/posts/{page}', name: 'posts', defaults: ['page' => 1], requirements: ['page' => '\d+'], methods: 'GET')]
    public function posts(int $page): JsonResponse
    {
        return $this->json($page);
    }

    #[Route('/check/posts/{slug}', name: 'post', methods: 'PUT')]
    public function post(string $slug): JsonResponse
    {
        return $this->json($slug);
    }

    #[Route('/check/archive/{year}/{month}/{status}', name: 'archive', defaults: ['year' => 2026, 'month' => null, 'status' => null], methods: 'GET')]
    public function archive(int $year, ?int $month, ?Status $status): JsonResponse
    {
        return $this->json([$year, $month, $status]);
    }

    #[Route('/check/files/{name}.{format}', name: 'file', defaults: ['format' => 'json'], methods: 'GET')]
    public function document(string $name, string $format): JsonResponse
    {
        return $this->json([$name, $format]);
    }

    #[Route('/check/important/{!page}', name: 'important', defaults: ['page' => 1], methods: 'GET')]
    public function important(int $page): JsonResponse
    {
        return $this->json($page);
    }

    #[Route('/check/middle/{first}/x/{second}', name: 'middle', defaults: ['first' => 'a', 'second' => 'b'], methods: 'GET')]
    public function middle(string $first, string $second): JsonResponse
    {
        return $this->json([$first, $second]);
    }

    #[Route('/check/free/{text}', name: 'free', defaults: ['text' => 'none'], requirements: ['text' => '.*'], methods: 'GET')]
    public function free(string $text): JsonResponse
    {
        return $this->json($text);
    }

    #[Route('/check/urls', name: 'urls', methods: 'POST')]
    public function urls(#[MapRequestPayload] Target $target): JsonResponse
    {
        return $this->json($this->generateUrl($target->route, array_combine($target->names, $target->values)));
    }

    #[Route('/check/items/{number}', name: 'item', methods: 'GET')]
    public function item(int $number): JsonResponse
    {
        return $this->json($number);
    }

    #[Route('/check/items/{number}', name: 'item_put', methods: 'PUT')]
    public function put(int $number): JsonResponse
    {
        return $this->json(['put', $number]);
    }

    #[Route('/check/items/{number}', name: 'item_patch', methods: 'PATCH')]
    public function patch(int $number): JsonResponse
    {
        return $this->json(['patch', $number]);
    }

    #[Route('/check/items/{number}', name: 'item_delete', methods: 'DELETE')]
    public function delete(int $number): JsonResponse
    {
        return $this->json(null, 204);
    }

    #[Route('/check/ids/{id}/{status}/{level}', name: 'id', methods: 'GET')]
    public function id(Uuid $id, Status $status, Level $level): JsonResponse
    {
        return $this->json([$id, $status, $level, $this->generateUrl('id', ['id' => $id, 'status' => $status->value, 'level' => $level->value, 'page' => 2])]);
    }

    #[Route('/check/words/{word}.{extension}', name: 'word_file', requirements: ['extension' => 'txt|csv'], methods: 'GET')]
    public function wordFile(string $word, string $extension): JsonResponse
    {
        return $this->json([$extension, $word]);
    }

    #[Route('/check/words/{word}', name: 'word', methods: 'GET')]
    public function word(string $word): JsonResponse
    {
        return $this->json(['word' => $word, 'url' => $this->generateUrl('word', ['word' => $word, 'q' => $word])]);
    }

    #[Route('/check/paths/{path}/end', name: 'path', requirements: ['path' => '.+'], methods: 'GET')]
    public function path(string $path): JsonResponse
    {
        return $this->json($path);
    }

    #[Route('/check/slash/', name: 'slash', methods: 'GET')]
    public function slash(): JsonResponse
    {
        return $this->json(null);
    }

    #[Route('/check/floats', name: 'floats', methods: 'GET')]
    public function floats(): JsonResponse
    {
        return $this->json([0.1, 1.0, -0.0, 1e15, 1e16, 1.5e17, 1e21, 1e-4, 1.5e-5, 1e-7, 123456789.125, 5e-324, 1.7976931348623157e308, 100000.0, 0.30000000000000004, -12.5]);
    }

    #[Route('/check/failure', name: 'failure', methods: 'GET')]
    public function failure(): JsonResponse
    {
        throw new \RuntimeException('secret');
    }

    #[Route('/check/cached', name: 'cached', methods: 'GET')]
    public function cached(): JsonResponse
    {
        return $this->json([], 200, ['Cache-Control' => 'max-age=60', 'ETag' => '"a"']);
    }
}
class Kernel extends Base
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return getenv('CACHE').'/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }

    protected function configureContainer(ContainerConfigurator $c): void
    {
        $c->extension('framework', ['secret' => 'essai', 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => false], 'router' => ['utf8' => true, 'strict_requirements' => true], 'serializer' => ['enabled' => true], 'validation' => ['enabled' => true], 'property_info' => ['enabled' => true], 'cache' => ['app' => 'cache.adapter.filesystem']]);
        $c->extension('security', ['providers' => ['m' => ['memory' => ['users' => ['ada' => ['roles' => ['ROLE_API']], 'bob' => ['roles' => ['ROLE_USER']]]]]], 'firewalls' => ['api' => ['pattern' => '^/api', 'stateless' => true, 'provider' => 'm', 'access_token' => ['token_handler' => TokenHandler::class]]], 'access_control' => [['path' => '^/api', 'roles' => 'ROLE_API']]]);
        $s = $c->services()->defaults()->autowire()->autoconfigure();
        $s->set(TokenHandler::class);
        $s->set(Products::class);
        foreach ([Api::class, Check::class] as $c) {
            $s->set($c)->tag('controller.service_arguments')->public();
        }
        $s->set('logger', \Psr\Log\NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $r): void
    {
        $r->import(Api::class, 'attribute');
        $r->import(Check::class, 'attribute');
    }
}
