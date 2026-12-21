<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\CompiledServices;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Contracts\Service\ResetInterface;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

class Product implements ResetInterface
{
    public static int $created = 0;
    public bool $configured = false;
    public int $resets = 0;

    private function __construct(public int $number)
    {
    }

    public static function create(): self
    {
        return new self(++self::$created);
    }

    public static function configure(self $product): void
    {
        $product->configured = true;
    }

    public function reset(): void
    {
        ++$this->resets;
    }
}

final class Decorator
{
    public function __construct(public Product $inner)
    {
    }
}

final class Catalog
{
    public function __construct(public ContainerInterface $services)
    {
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \LogicException($message);
    }
}

function compileContainer(string $file): void
{
    $builder = new ContainerBuilder();
    $builder->register('product', Product::class)->setLazy(true)->setPublic(true);
    $builder->register('sample', Product::class)->setShared(false);
    $builder->register('decorator', Decorator::class)
        ->setDecoratedService('product')
        ->setArguments([new Reference('decorator.inner')]);
    $builder->register('catalog', Catalog::class)
        ->setPublic(true)
        ->setArguments([new ServiceLocatorArgument([
            'shared' => new Reference('product'),
            'sample' => new Reference('sample'),
        ])]);

    // Register in reverse execution order so the second pass must observe the first one's edits.
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            foreach (['product', 'sample'] as $id) {
                $definition = $container->getDefinition($id);
                check([Product::class, 'create'] === $definition->getFactory(), 'The factory pass did not run first.');
                $definition->setConfigurator([Product::class, 'configure']);
            }
        }
    }, priority: 10);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            foreach (['product', 'sample'] as $id) {
                $container->getDefinition($id)->setFactory([Product::class, 'create']);
            }
        }
    }, priority: 20);

    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'RuntimeShopContainer']);
    check(\is_string($code) && \strlen($code) === file_put_contents($file, $code), 'Incomplete dumped container.');
}

function exerciseContainer(string $file): array
{
    require $file;
    $container = new \RuntimeShopContainer();
    $observations = [];

    for ($i = 0; $i < 20; ++$i) {
        $catalog = $container->get('catalog');
        $services = $catalog->services;
        $locator = (new ServiceLocator([
            'shared' => static fn (): Decorator => $services->get('shared'),
            'sample' => static fn (): Product => $services->get('sample'),
        ]))->withContext('catalog', $container);

        $types = $locator->getProvidedServices();
        check(['shared' => Decorator::class, 'sample' => Product::class] === $types, 'Unexpected closure types.');
        $item = $locator->get('shared');
        check($item === $container->get('product') && $item === $locator->get('shared'), 'Lost shared decorator identity.');
        check(3 * $i === Product::$created, 'The lazy product was created early.');
        check($item->inner->configured && 3 * $i + 1 === Product::$created, 'Expected a configured lazy product.');

        $a = $locator->get('sample');
        $b = $locator->get('sample');
        check($a !== $b && $a->configured && $b->configured && 3 * $i + 3 === Product::$created, 'Expected distinct configured samples.');

        $container->reset();
        check(1 === $item->inner->resets && 0 === $a->resets && 0 === $b->resets, 'Wrong services received reset.');
        check($catalog !== $container->get('catalog'), 'The catalog was retained across reset.');
        $observations[] = [$item->inner->number, $a->number, $b->number, $services->getProvidedServices()];
    }

    return $observations;
}

[, $mode, $phase, $file] = $argv;
check(('rust' === $mode) === \extension_loaded('symfony_rust'), 'Unexpected container backend.');
if ('compile' === $phase) {
    compileContainer($file);
} else {
    check('run' === $phase, 'Unexpected container operation.');
    echo json_encode(exerciseContainer($file), \JSON_THROW_ON_ERROR);
}
