<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\CompiledFactories;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    private function __construct(public string $label)
    {
    }

    public static function open(string $label): self
    {
        return new self($label);
    }
}

final class StoreController
{
    private function __construct(private Catalog $catalog)
    {
    }

    public static function create(Catalog $catalog): self
    {
        return new self($catalog);
    }

    public function __invoke(): string
    {
        return $this->catalog->label;
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected factory backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog', Catalog::class)->setFactory([null, 'open'])->setArguments(['shared']);
    $builder->register('store', StoreController::class)
        ->setFactory([null, 'create'])
        ->setArguments([new Reference('catalog')])
        ->setPublic(true);
    $builder->register('preview', StoreController::class)
        ->setFactory([null, 'create'])
        ->setArguments([(new Definition(Catalog::class, ['inline']))->setFactory([null, 'open'])])
        ->setPublic(true)
        ->setShared(false);
    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            foreach (['store', 'preview'] as $id) {
                if ([StoreController::class, 'create'] !== $container->getDefinition($id)->getFactory()) {
                    throw new \LogicException('The controller factory is unresolved.');
                }
            }
            $catalog = $container->getDefinition('preview')->getArgument(0);
            if ([Catalog::class, 'open'] !== $catalog->getFactory()) {
                throw new \LogicException('The inline factory is unresolved.');
            }
        }
    }, PassConfig::TYPE_BEFORE_REMOVING);
    $builder->compile();
    $code = (new PhpDumper($builder))->dump(['class' => 'CompiledStoreControllers']);
    if (!\is_string($code) || \strlen($code) !== file_put_contents($file, $code)) {
        throw new \LogicException('Incomplete controller cache.');
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected factory operation.');
}
require $file;
$container = new \CompiledStoreControllers();
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $controller = $container->get('store');
    $preview = $container->get('preview');
    if ('shared' !== $controller() || 'inline' !== $preview()
        || $controller !== $container->get('store') || $preview === $container->get('preview') || $controller === $previous
    ) {
        throw new \LogicException('Controller factories did not preserve the expected lifetime.');
    }
    $previous = $controller;
    $container->reset();
}
echo "20\n";
