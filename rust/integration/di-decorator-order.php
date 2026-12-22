<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\DecoratorOrder;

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

interface CatalogTitle
{
    public function title(): string;
}

final class Title implements CatalogTitle
{
    public function title(): string
    {
        return 'Shop';
    }
}

final class FramedTitle implements CatalogTitle
{
    public static int $created = 0;

    public function __construct(private CatalogTitle $inner, private string $frame)
    {
        ++self::$created;
    }

    public function title(): string
    {
        return $this->frame.'('.$this->inner->title().')';
    }
}

final class CatalogPage
{
    public function __construct(private CatalogTitle $title)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->title->title().' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected decorator backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('title', Title::class)->addTag('catalog.role');
    foreach (['page' => -3, 'cache' => 8, 'trace' => 8] as $name => $priority) {
        $builder->register('title.'.$name, FramedTitle::class)
            ->setDecoratedService('title', null, $priority)
            ->setArguments([new Reference('.inner'), $name]);
    }
    $builder->register('catalog.page', CatalogPage::class)
        ->setPublic(true)
        ->addArgument(new Reference('title'));
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->addArgument(new Reference('service_container'));
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments([new Reference('events'), new Reference('resolver')]);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $outer = $container->getDefinition('title.page');
            if (!$outer->hasTag('catalog.role') || 'title.cache.inner' !== ($outer->getTag('container.decorator')[0]['inner'] ?? null)) {
                throw new \LogicException('Unexpected catalog decorator order.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledDecoratorApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledDecoratorApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    if (3 * $i !== FramedTitle::$created) {
        throw new \LogicException('A decorator was created before the request.');
    }
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'page(trace(cache(Shop))) book-'.$i !== $response->getContent()
        || 3 * ($i + 1) !== FramedTitle::$created
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
