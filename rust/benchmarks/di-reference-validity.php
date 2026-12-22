<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CheckReferenceValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([CheckReferenceValidityPass::class, ContainerBuilder::class, Definition::class, Reference::class, TypedReference::class, IteratorArgument::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new CheckReferenceValidityPass();
$cases = ['empty', 'scalar', 'single', 'typed', 'missing', 'alias', 'nested', 'properties', 'methods', 'factory', 'iterator', 'inline', 'batch'];
foreach ($cases as $case) {
    $container = new ContainerBuilder();
    $container->register('item', stdClass::class);
    $container->setAlias('shortcut', 'item');
    $size = 'batch' === $case ? 128 : 8;
    $count = max(10, intdiv($iterations, $size));
    for ($index = 0; $index < $size; ++$index) {
        $type = 'batch' === $case ? $cases[$index % (count($cases) - 1)] : $case;
        $item = $container->register('client.'.$index, stdClass::class);
        $ref = new Reference('item');
        $list = ['a' => [$ref, new TypedReference('item', 'Item'), new Reference('missing')], 42, false, null];
        match ($type) {
            'scalar' => $item->setArguments(['label', 24, true, ['nested' => 'value']]),
            'single' => $item->addArgument($ref),
            'typed' => $item->addArgument(new TypedReference('item', 'Item')),
            'missing' => $item->addArgument(new Reference('optional')),
            'alias' => $item->addArgument(new Reference('shortcut')),
            'nested' => $item->setArguments([$list, $list, $list]),
            'properties' => $item->setProperties(['field' => $list]),
            'methods' => $item->addMethodCall('init', $list),
            'factory' => $item->setFactory([$ref, 'make']),
            'iterator' => $item->addArgument(new IteratorArgument($list)),
            'inline' => $item->addArgument((new Definition(stdClass::class))->setArguments($list)),
            default => $item,
        };
    }
    $before = $container->getDefinitions();
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $pass->process($container);
    }
    $results['references '.$case] = (hrtime(true) - $start) / $count;
    if ($container->getDefinitions() !== $before || count($before) !== $size + 2) {
        throw new LogicException('Unexpected reference result for '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
