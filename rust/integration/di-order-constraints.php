<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\OrderConstraints;

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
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
    public function __construct(private iterable $titles)
    {
    }

    public function show(string $slug): Response
    {
        $labels = [];
        foreach ($this->titles as $key => $title) {
            $labels[] = $key.'='.$title->name;
        }

        return new Response(implode('/', $labels).' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected constraint backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('end', Title::class)->addArgument('Books')->addTag('catalog.title', ['key' => 'last', 'priority' => -4]);
    $builder->register('start', Title::class)->addArgument('Shop')
        ->addTag('catalog.title', ['key' => 'first', 'priority' => 8])
        ->addTag('catalog.title', ['key' => 'again', 'priority' => 8]);
    $builder->setAlias('catalog.home', 'start');
    $builder->register('middle', Title::class)->addArgument('New')
        ->addTag('catalog.title', ['key' => 'next', 'before' => 'catalog.home']);
    $builder->register('notice', Title::class)->addArgument('Open')
        ->addTag('catalog.title', ['key' => 'notice', 'before' => 'middle']);
    $builder->register('hidden', Title::class)->addArgument('Unused')->addTag('catalog.title', ['key' => 'hidden', 'priority' => 9]);
    $builder->register('catalog.page', CatalogPage::class)
        ->setPublic(true)
        ->addTag('catalog.title', ['key' => 'self'])
        ->addArgument(new TaggedIteratorArgument('catalog.title', 'key', exclude: ['hidden']));
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->addArgument(new Reference('service_container'));
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments([new Reference('events'), new Reference('resolver')]);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $titles = $container->getDefinition('catalog.page')->getArgument(0);
            if (!$titles instanceof TaggedIteratorArgument || ['notice', 'next', 'first', 'again', 'last'] !== array_keys($titles->getValues())) {
                throw new \LogicException('Unexpected order after alias expansion.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledConstraintApplication']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete application cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
require $file;
$container = new \CompiledConstraintApplication();
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    if (4 * $i !== Title::$created) {
        throw new \LogicException('A title was created before the request.');
    }
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'notice=Open/next=New/first=Shop/again=Shop/last=Books book-'.$i !== $response->getContent()
        || 4 * ($i + 1) !== Title::$created
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
