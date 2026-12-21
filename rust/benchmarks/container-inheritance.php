<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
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

foreach ([Definition::class, ChildDefinition::class, ContainerBuilder::class, ResolveChildDefinitionsPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new ResolveChildDefinitionsPass();
foreach (['empty', 'append', 'named', 'replace', 'property', 'numeric', 'list', 'positions', 'properties', 'sparse', 'combined', 'large'] as $case) {
    $count = match ($case) {
        'empty' => 0,
        'list', 'positions', 'properties', 'numeric', 'sparse', 'combined' => 12,
        'large' => 64,
        default => 1,
    };
    $container = new ContainerBuilder();
    $parent = $container->register('parent', stdClass::class);
    $child = new ChildDefinition('parent');
    for ($i = 0; $i < $count; ++$i) {
        $parent->addArgument($i);
        if (in_array($case, ['property', 'properties', 'combined', 'large'], true)) {
            $parent->setProperty('p'.$i, $i);
            $child->setProperty('p'.$i, -$i);
        }
        if (in_array($case, ['replace', 'positions', 'combined', 'large'], true)) {
            $child->replaceArgument($i, 'override'.$i);
        }
        if (in_array($case, ['append', 'list', 'combined', 'large'], true)) {
            $child->addArgument('extra'.$i);
        }
        if (in_array($case, ['named', 'combined', 'large'], true)) {
            $child->setArgument('$name'.$i, 'value'.$i);
        }
        if ('numeric' === $case) {
            $child->setArgument('0'.$i, 'value'.$i);
        }
    }
    if ('sparse' === $case) {
        $arguments = range(0, 11);
        $properties = ['a' => 0, 'drop' => 1, 'b' => 2];
        unset($arguments[1], $arguments[7], $properties['drop']);
        $child->setArguments($arguments)->setProperties($properties);
    }
    $container->setDefinition('child', $child);
    $pass->process($container);
    $expected = $container->getDefinition('child');
    $n = 'large' === $case ? max(10, intdiv($iterations, 5)) : $iterations;
    for ($i = -20; $i < $n; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $container->setDefinition('child', $child);
        $pass->process($container);
    }
    $results['resolve '.$case] = (hrtime(true) - $start) / $n;
    $actual = $container->getDefinition('child');
    if ($actual instanceof ChildDefinition || $actual->getArguments() !== $expected->getArguments() || $actual->getProperties() !== $expected->getProperties()) {
        throw new LogicException('Unstable definition.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
