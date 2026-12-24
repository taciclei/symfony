<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\TaggedLocators;

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    public static int $created = 0;

    public function __construct(public string $name)
    {
        ++self::$created;
    }
}

final class CatalogPage
{
    public function __construct(private ServiceLocator $titles, private ServiceLocator $catalogs)
    {
    }

    public function show(string $slug): Response
    {
        $catalog = $this->catalogs->get('catalog.shop');
        if ($catalog !== $this->catalogs->get('catalog.shop') || !$this->catalogs->has('catalog.unused')) {
            throw new \LogicException('Unexpected service locator contents.');
        }

        return new Response($catalog->name.' '.$this->titles->get('title')->name.' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected service locator backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    foreach (['shop' => 'Shop', 'title' => 'Item', 'unused' => 'Unused'] as $key => $name) {
        $builder->register('catalog.'.$key, Catalog::class)->addArgument($name);
    }
    $builder->register('catalog.page', CatalogPage::class)
        ->setPublic(true)
        ->addArgument(new ServiceLocatorArgument(['title' => new Reference('catalog.title')]))
        ->addArgument(new Reference('catalog.locator'));
    $builder->register('catalog.locator')
        ->addTag('container.service_locator')
        ->addArgument([new Reference('catalog.unused'), new Reference('catalog.shop')]);
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->addArgument(new Reference('service_container'));
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments([new Reference('events'), new Reference('resolver')]);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $entries = $container->getDefinition('catalog.locator')->getArgument(0);
            if (['catalog.shop', 'catalog.unused'] !== array_keys($entries)) {
                throw new \LogicException('Unexpected catalog locator keys.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledLocatorApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledLocatorApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    if (2 * $i !== Catalog::$created) {
        throw new \LogicException('A locator created services before the request.');
    }
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Shop Item book-'.$i !== $response->getContent()
        || 2 * ($i + 1) !== Catalog::$created
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
