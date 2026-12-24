<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\TaggedServices;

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

final class Title
{
    public static int $created = 0;

    public function __construct(public string $name)
    {
        ++self::$created;
    }
}

final class CatalogPage
{
    public function __construct(private array $titles, private string $category)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->category.' '.implode('/', array_map(static fn (Title $title) => $title->name, $this->titles)).' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected tag lookup backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('first', Title::class)->addTag('catalog.title', ['text' => 'Shop']);
    $builder->register('stale', Title::class)->addTag('catalog.title', ['text' => 'Old']);
    $builder->register('last', Title::class);
    $builder->register('category', Title::class)->addResourceTag('catalog.category', ['text' => 'Books']);
    $builder->register('ignored', Title::class)->addResourceTag('catalog.title');
    $builder->register('catalog.page', CatalogPage::class)->setPublic(true);
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->addArgument(new Reference('service_container'));
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments([new Reference('events'), new Reference('resolver')]);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            if (['first', 'stale'] !== array_keys($container->findTaggedServiceIds('catalog.title', true))) {
                throw new \LogicException('Unexpected tagged services.');
            }
            $container->getDefinition('stale')->clearTag('catalog.title');
            $container->getDefinition('last')->addTag('catalog.title', ['text' => 'New']);
        }
    }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $titles = [];
            foreach ($container->findTaggedServiceIds('catalog.title', true) as $id => $tags) {
                $container->getDefinition($id)->setArguments([$tags[0]['text']]);
                $titles[] = new Reference($id);
            }
            $resources = $container->findTaggedResourceIds('catalog.category');
            $container->getDefinition('catalog.page')->setArguments([$titles, $resources['category'][0]['text']]);
        }
    }, PassConfig::TYPE_BEFORE_OPTIMIZATION);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledTaggedApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledTaggedApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    if (2 * $i !== Title::$created) {
        throw new \LogicException('A title was created before the request.');
    }
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Books Shop/New book-'.$i !== $response->getContent()
        || 2 * ($i + 1) !== Title::$created
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
