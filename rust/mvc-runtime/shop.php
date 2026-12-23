<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require __DIR__.'/vendor/autoload.php';

#[ORM\Entity]
class Category
{
    public function __construct(
        #[ORM\Id, ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name,
    ) {
    }
}

#[ORM\Entity]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        public string $name,
        #[ORM\ManyToOne]
        public Category $category,
    ) {
    }
}

final class ProductController
{
    public function __construct(
        private EntityManager $manager,
        private Environment $twig,
        private Router $router,
        private RequestStack $stack,
    ) {
    }

    public function show(Request $request, string $id): Response
    {
        if ($request !== $this->stack->getCurrentRequest() || 'product' !== $request->attributes->get('_route')) {
            throw new LogicException('Expected the canonical route on the current request.');
        }
        $product = $this->find($id);
        if (!$this->manager->getUnitOfWork()->isUninitializedObject($product->category)) {
            throw new LogicException('Expected a lazy category before rendering.');
        }

        $url = $this->router->generate('product', ['_locale' => $request->attributes->get('_locale'), 'id' => $id]);
        $html = $this->twig->render('detail.html', ['product' => $product, 'url' => $url]);
        if ($this->manager->getUnitOfWork()->isUninitializedObject($product->category)) {
            throw new LogicException('Twig did not load the category.');
        }

        return new Response($html);
    }

    public function index(): Response
    {
        $items = $this->manager->getRepository(Product::class)->findBy([], ['id' => 'ASC']);

        return new Response($this->twig->render('list.html', ['items' => $items]));
    }

    public function create(Request $request): Response
    {
        $name = trim($request->request->getString('name'));
        if ('' === $name) {
            return new Response('Name required', 422);
        }

        $category = $this->manager->getReference(Category::class, 1);
        $product = new Product($name, $category);
        $this->manager->persist($product);
        $this->manager->flush();

        return $this->redirectToProduct($request, $product);
    }

    public function update(Request $request, string $id): Response
    {
        $product = $this->find($id);
        $name = trim($request->request->getString('name'));
        if ('' === $name) {
            return new Response('Name required', 422);
        }
        $product->name = $name;
        $this->manager->flush();

        return $this->redirectToProduct($request, $product);
    }

    public function delete(Request $request, string $id): Response
    {
        $this->manager->remove($this->find($id));
        $this->manager->flush();

        return new RedirectResponse($this->router->generate('catalog', ['_locale' => $request->attributes->get('_locale')]), 303);
    }

    private function redirectToProduct(Request $request, Product $product): RedirectResponse
    {
        $url = $this->router->generate('product', ['_locale' => $request->attributes->get('_locale'), 'id' => $product->id]);

        return new RedirectResponse($url, 303);
    }

    private function find(string $id): Product
    {
        return $this->manager->getRepository(Product::class)->find((int) $id) ?? throw new NotFoundHttpException('Missing product.');
    }
}

final class CountingRouteLoader extends PhpFileLoader
{
    public int $loads = 0;

    public function load(mixed $file, ?string $type = null): RouteCollection
    {
        ++$this->loads;

        return parent::load($file, $type);
    }
}

function products(): EntityManager
{
    $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true, cache: new ArrayAdapter());
    $config->enableNativeLazyObjects(true);
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $manager = new EntityManager($db, $config);
    (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(Product::class), $manager->getClassMetadata(Category::class)]);
    $category = new Category(1, 'Cuisine & Maison');
    $manager->persist($category);
    $manager->persist(new Product('Thé <vert>', $category));
    $manager->flush();

    $db->beginTransaction();
    $manager->persist(new Product('Annulé', $category));
    $manager->flush();
    $db->rollBack();
    $manager->clear();

    return $manager;
}

function buildContainer(string $dir): void
{
    $builder = new ContainerBuilder();
    foreach ([Router::class, EntityManager::class] as $class) {
        $builder->register($class, $class)->setSynthetic(true)->setPublic(true);
    }
    $builder->register('templates', ArrayLoader::class)->setArguments([$builder->getParameterBag()->escapeValue([
        'base.html' => '<main>{% block body %}{% endblock %}</main>',
        'list.html' => '{% extends "base.html" %}{% block body %}{% for item in items %}<p>{{ item.name }}</p>{% endfor %}{% endblock %}',
        'detail.html' => '{% extends "base.html" %}{% block body %}<a href="{{ url }}">{{ product.name|upper }}</a>{% include "category.html" %}{% endblock %}',
        'category.html' => '<small>{{ product.category.name }}</small>',
    ])]);
    $builder->register('twig', Environment::class)->setArguments([new Reference('templates'), ['strict_variables' => true, 'autoescape' => 'html']]);
    $builder->register('events', EventDispatcher::class)->setPublic(true);
    $builder->register('stack', RequestStack::class)->setPublic(true);
    $builder->register('resolver', ContainerControllerResolver::class)->setArguments([new Reference('service_container')]);
    $builder->register('kernel', HttpKernel::class)
        ->setArguments([new Reference('events'), new Reference('resolver'), new Reference('stack')])
        ->setPublic(true);
    $builder->register(ProductController::class, ProductController::class)
        ->setArguments([new Reference(EntityManager::class), new Reference('twig'), new Reference(Router::class), new Reference('stack')])
        ->setPublic(true);
    $builder->compile();
    file_put_contents($dir.'/container.php', (new PhpDumper($builder))->dump(['class' => 'ProductContainer']));
}

function writeRoutes(string $dir, string $prefix): void
{
    $source = <<<'PHP'
        <?php

        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;

        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        foreach (['en' => 'products', 'fr' => 'PREFIX'] as $locale => $path) {
            foreach ([
                ['catalog', 'index', 'GET', ''],
                ['create', 'create', 'POST', ''],
                ['product', 'show', 'GET', '/{id}'],
                ['update', 'update', 'PUT', '/{id}'],
                ['delete', 'delete', 'DELETE', '/{id}'],
            ] as [$name, $action, $method, $suffix]) {
                $routes->add($name.'.'.$locale, new Route('/'.$path.$suffix, [
                    '_controller' => ProductController::class.'::'.$action,
                    '_canonical_route' => $name,
                    '_locale' => $locale,
                ], $suffix ? ['id' => '\d+'] : [], schemes: ['https'], methods: [$method]));
            }
        }

        return $routes;
        PHP;
    $path = $dir.'/routes.php';
    file_put_contents($path, str_replace('PREFIX', $prefix, $source));
}

function exercise(string $dir, EntityManager $manager, string $prefix, string $absent, int $loads): array
{
    $loader = new CountingRouteLoader(new FileLocator($dir));
    $router = new Router($loader, 'routes.php', ['cache_dir' => $dir, 'debug' => true]);
    $container = new ProductContainer();
    $container->set(Router::class, $router);
    $container->set(EntityManager::class, $manager);
    $stack = $container->get('stack');
    $container->get('events')->addSubscriber(new RouterListener($router, $stack));
    $kernel = $container->get('kernel');

    $catalog = '/'.$prefix;
    $list = '<main><p>Thé &lt;vert&gt;</p></main>';
    $show = static fn (string $url, string $name) => '<main><a href="'.$url.'">'.$name.'</a><small>Cuisine &amp; Maison</small></main>';
    $transcript = [];
    foreach ([
        ['GET', $catalog, 200, $list],
        ['GET', $catalog.'/1', 200, $show($catalog.'/1', 'THÉ &lt;VERT&gt;')],
        ['GET', '/products/1', 200, $show('/products/1', 'THÉ &lt;VERT&gt;')],
        ['POST', $catalog.'/1', 405, 'GET, PUT, DELETE'],
        ['GET', $catalog.'/2', 404, 'record'],
        ['GET', $catalog.'/abc', 404, 'route'],
        ['GET', '/'.$absent.'/1', 404, 'route'],
        ['POST', $catalog, 422, 'Name required', ['name' => '  ']],
        ['GET', $catalog, 200, $list],
        ['POST', $catalog, 303, $catalog.'/2', ['name' => 'Café & thé']],
        ['GET', $catalog.'/2', 200, $show($catalog.'/2', 'CAFÉ &amp; THÉ')],
        ['PUT', $catalog.'/2', 422, 'Name required'],
        ['GET', $catalog, 200, '<main><p>Thé &lt;vert&gt;</p><p>Café &amp; thé</p></main>'],
        ['PUT', $catalog.'/2', 303, $catalog.'/2', ['name' => '<frais>']],
        ['GET', $catalog.'/2', 200, $show($catalog.'/2', '&lt;FRAIS&gt;')],
        ['DELETE', $catalog.'/2', 303, $catalog],
        ['GET', $catalog.'/2', 404, 'record'],
        ['GET', $catalog, 200, $list],
    ] as $case) {
        [$method, $path, $expected, $value] = $case;
        $manager->clear();
        $request = Request::create('https://shop.example'.$path, $method, $case[4] ?? []);
        try {
            $response = $kernel->handle($request, catch: false);
            $status = $response->getStatusCode();
            $actual = 303 === $status ? $response->headers->get('Location') : $response->getContent();
            if (303 === $status && !$response->isRedirect($value)) {
                throw new LogicException('Unexpected redirect for '.$path);
            }
            $kernel->terminate($request, $response);
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
            $actual = match ($status) {
                404 => 'Missing product.' === $e->getMessage() ? 'record' : 'route',
                405 => $e->getHeaders()['Allow'] ?? null,
                default => throw $e,
            };
        }
        if ($status !== $expected || $value !== $actual) {
            throw new LogicException(sprintf('Unexpected %d response for "%s" "%s": "%s".', $status, $method, $path, $actual));
        }
        if (null !== $stack->getCurrentRequest()) {
            throw new LogicException('The kernel retained a request.');
        }
        $transcript[] = [$method, $path, $status, $actual, $request->attributes->get('_route'), $manager->getConnection()->fetchAllNumeric('SELECT id, name FROM product ORDER BY id')];
    }

    if ($loads !== $loader->loads) {
        throw new LogicException(sprintf('Expected %d route loads, got %d.', $loads, $loader->loads));
    }

    return [
        hash_file('sha256', $dir.'/url_matching_routes.php'),
        hash_file('sha256', $dir.'/url_generating_routes.php'),
        hash('sha256', json_encode($transcript, \JSON_THROW_ON_ERROR)),
    ];
}

if (!in_array($argv[1] ?? null, ['php', 'rust'], true) || ('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

if ('rust' === $argv[1] && !function_exists('symfony_rust_route_entry')) {
    throw new LogicException('The native matcher entry function is unavailable.');
}
if ('preload' === $argv[4]) {
    foreach ([EventDispatcher::class, ContainerBuilder::class, HttpKernel::class, Router::class, CompiledUrlMatcherDumper::class] as $class) {
        if (!class_exists($class, false)) {
            throw new LogicException('Missing preloaded class '.$class);
        }
    }
}

[, , $dir, $phase] = $argv;
[$prefix, $absent, $loads] = match ($phase) {
    'cold' => ['produits', 'articles', 1],
    'warm' => ['produits', 'articles', 0],
    'change' => ['articles', 'produits', 1],
    'reuse' => ['articles', 'produits', 0],
};
if ('cold' === $phase) {
    buildContainer($dir);
}
require $dir.'/container.php';
if ($loads) {
    writeRoutes($dir, $prefix);
}

echo json_encode(exercise($dir, products(), $prefix, $absent, $loads), \JSON_THROW_ON_ERROR)."\n";
