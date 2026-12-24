<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\BoundServices;

use Symfony\Component\DependencyInjection\Attribute\Target;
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

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    public function __construct(public string $name)
    {
    }
}

final class CatalogPage
{
    private string $navigation;

    public function __construct(private Catalog $catalog, #[Target('page_title')] private string $title)
    {
    }

    public function configure(string $separator, array $links): void
    {
        $this->navigation = implode($separator, $links);
    }

    public function show(string $slug): Response
    {
        return new Response($this->catalog->name.' '.$this->title.' '.$slug.' '.$this->navigation);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected service bindings backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog', Catalog::class)->setBindings(['string $name' => 'Shop']);
    $builder->register('catalog.page', CatalogPage::class)
        ->setPublic(true)
        ->setBindings([
            Catalog::class => new Reference('catalog'),
            'string $pageTitle' => 'Item',
            'string $separator' => '/',
            '$links' => ['Previous', 'Next'],
        ])
        ->addMethodCall('configure');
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
            if ('Item' !== $page->getArgument(1) || [['configure', ['/', ['Previous', 'Next']]]] !== $page->getMethodCalls()) {
                throw new \LogicException('Controller bindings were resolved incorrectly.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledBoundApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledBoundApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Shop Item book-'.$i.' Previous/Next' !== $response->getContent()
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
