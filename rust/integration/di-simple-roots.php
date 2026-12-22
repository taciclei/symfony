<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\SimpleRoots;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_simple_root as simpleRoot;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Page
{
    public string $title = '';
    public array $calls = [];

    public function __construct(public array $items)
    {
    }

    public function setPrice(int $price): void
    {
        $this->calls[] = $price;
    }

    public static function configure(self $page): void
    {
        $page->calls[] = $page->title;
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_simple_root')) {
    throw new \LogicException('Unexpected root backend.');
}

$builder = new ContainerBuilder();
$plain = $builder->register('catalog', Page::class)->setPublic(true)->setArguments([['price' => [1, 2]]]);
$setup = $builder->register('page', Page::class)->setPublic(true)->setArguments([[]])
    ->setProperty('title', 'Shop')
    ->addMethodCall('setPrice', [15])
    ->setConfigurator([Page::class, 'configure']);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'SimpleRootContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options) || !str_contains($code, "return \$container->services['catalog'] = new ")) {
    throw new \LogicException('Unexpected root code.');
}

eval(substr($code, 5));
$container = new \SimpleRootContainer();
$page = $container->get('page');
if ([15, 'Shop'] !== $page->calls || $page !== $container->get('page') || ['price' => [1, 2]] !== $container->get('catalog')->items) {
    throw new \LogicException('Unexpected root construction.');
}

if ($native) {
    if (true !== simpleRoot($dumper, 'catalog', $plain)
        || false !== simpleRoot($dumper, 'page', $setup)
        || null !== simpleRoot($dumper, 'page', $plain)
        || null !== simpleRoot($dumper, 'missing', $plain)
        || null !== simpleRoot($dumper, [], $plain)
        || null !== simpleRoot($builder, 'catalog', $plain)
        || null !== simpleRoot($dumper, 'catalog', new Definition(Page::class))
    ) {
        throw new \LogicException('Unexpected root selection.');
    }

    $plain->addTag('container.tracked_for_reset', ['method' => 'reset']);
    if (null !== simpleRoot($dumper, 'catalog', $plain)) {
        throw new \LogicException('Unexpected root reset.');
    }

    $plain->clearTag('container.tracked_for_reset')->setLazy(true);
    if (null !== simpleRoot($dumper, 'catalog', $plain)) {
        throw new \LogicException('Unexpected root proxy.');
    }

    $plain->setLazy(false);
    $value = 'value';
    foreach ([[[new Reference('page')]], [new Definition(Page::class)], [&$value], [new \stdClass()]] as $arguments) {
        $plain->setArguments($arguments);
        if (null !== simpleRoot($dumper, 'catalog', $plain)) {
            throw new \LogicException('Unexpected root argument.');
        }
    }
}
