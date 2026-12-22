<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckArgumentsValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([CheckArgumentsValidityPass::class, ContainerBuilder::class, Definition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new CheckArgumentsValidityPass();
$cases = ['empty', 'single', 'packed', 'wide', 'named', 'binary', 'mixed', 'empty methods', 'methods', 'setters', 'combined', 'batch'];
foreach ($cases as $case) {
    $container = new ContainerBuilder();
    $size = 'batch' === $case ? 128 : 8;
    $count = max(10, intdiv($iterations, $size));
    for ($index = 0; $index < $size; ++$index) {
        $type = 'batch' === $case ? $cases[$index % (count($cases) - 1)] : $case;
        $item = $container->register('client.'.$index, stdClass::class);
        $named = ['name' => 'value', '_2' => 2, 'enabled' => true, 'field' => null];
        $mixed = [0, false, null] + $named;
        match ($type) {
            'single' => $item->setArguments([1]),
            'packed' => $item->setArguments([1, 2, null, false]),
            'wide' => $item->setArguments(range(0, 63)),
            'named' => $item->setArguments($named),
            'binary' => $item->setArguments(["\x7f7" => false, "\xff" => 0]),
            'mixed' => $item->setArguments($mixed),
            'empty methods' => $item->addMethodCall('start')->addMethodCall('end'),
            'methods' => $item->addMethodCall('load', [1, 2])->addMethodCall('save', $named, true),
            'setters' => $item->setMethodCalls(array_fill(0, 16, ['set', [true]])),
            'combined' => $item->setArguments($mixed)->addMethodCall('first', $named)->addMethodCall('last', [true]),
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
    $results['arguments '.$case] = (hrtime(true) - $start) / $count;
    if ($container->getDefinitions() !== $before || count($before) !== $size + 1) {
        throw new LogicException('Unexpected argument result for '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
