<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\SubscriberController;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    public static int $created = 0;

    public function __construct()
    {
        ++self::$created;
    }
}

final class CatalogPage implements ServiceSubscriberInterface
{
    public function __construct(private ContainerInterface $services)
    {
    }

    public static function getSubscribedServices(): array
    {
        return ['items' => Catalog::class, 'zone' => '?'.\DateTimeZone::class];
    }

    public function show(string $slug): Response
    {
        $item = $this->services->get('items');
        if (!$item instanceof Catalog || $item !== $this->services->get('items')
            || $this->services->has('zone') || $this->services->has('kernel')
        ) {
            throw new \LogicException('Unexpected subscriber scope.');
        }

        return new Response('Item '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected subscriber backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register(Catalog::class);
    $builder->register('catalog.page', CatalogPage::class)
        ->setPublic(true)
        ->addTag('container.service_subscriber')
        ->setArguments([new Reference(ContainerInterface::class)]);
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->setArguments(['$container' => new Reference('service_container')]);
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments(['$resolver' => new Reference('resolver'), '$dispatcher' => new Reference('events')]);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $page = $container->getDefinition('catalog.page');
            if ($page->hasTag('container.service_subscriber.locator') || !$container->hasDefinition((string) $page->getArgument(0))) {
                throw new \LogicException('Controller locator was not resolved.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledSubscriberApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledSubscriberApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    $container->get('catalog.page');
    if ($i !== Catalog::$created) {
        throw new \LogicException('The subscriber instantiated a dependency too early.');
    }
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Item book-'.$i !== $response->getContent() || $i + 1 !== Catalog::$created
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
