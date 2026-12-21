<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ResolveInvalidReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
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

foreach ([ContainerBuilder::class, Definition::class, Reference::class, TypedReference::class, ResolveInvalidReferencesPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new ResolveInvalidReferencesPass();
$ignore = new Reference('unknown', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
$nullable = new Reference('unknown', ContainerInterface::NULL_ON_INVALID_REFERENCE);
$live = new Reference('live');
foreach (['empty', 'scalar', 'one', 'valid', 'typed', 'alias', 'missing', 'optional', 'ignore', 'excluded', 'decorated', 'properties', 'calls', 'collection', 'sparse', 'wide'] as $case) {
    $container = new ContainerBuilder();
    $def = $container->register('consumer', stdClass::class);
    if (in_array($case, ['one', 'valid', 'typed', 'alias', 'excluded', 'collection', 'sparse', 'wide'], true)) {
        $target = $container->register('live', stdClass::class);
        if ('excluded' === $case) {
            $target->addTag('container.excluded');
        } elseif ('alias' === $case) {
            $container->setAlias('linked', 'live');
        }
    }
    if ('decorated' === $case) {
        $def->innerServiceId = 'unknown';
        $def->decorationOnInvalid = ContainerInterface::NULL_ON_INVALID_REFERENCE;
    }
    $arguments = match ($case) {
        'scalar' => range(0, 15),
        'one' => [$live],
        'valid' => array_fill(0, 16, $live),
        'typed' => array_fill(0, 16, new TypedReference('live', 'A')),
        'alias' => array_fill(0, 16, new Reference('linked')),
        'missing' => array_fill(0, 16, new Reference('unknown')),
        'optional' => array_fill(0, 16, $nullable),
        'ignore', 'decorated' => array_fill(0, 16, $ignore),
        'excluded' => array_fill(0, 16, new Reference('live', ContainerInterface::NULL_ON_INVALID_REFERENCE)),
        'collection' => array_fill(0, 8, [$ignore, $live, $nullable, $ignore]),
        'sparse' => array_fill(0, 8, [3 => $ignore, 17 => $live, 'name' => $nullable]),
        'wide' => array_fill(0, 64, [$ignore, $live, $nullable, 1]),
        default => [],
    };
    $properties = [];
    $calls = [];
    for ($i = 0; $i < 12; ++$i) {
        if ('properties' === $case) {
            $properties['property'.$i] = $i % 2 ? $nullable : $ignore;
        }
        if ('calls' === $case) {
            $calls[] = ['configure', [$i % 2 ? $nullable : $ignore]];
        }
    }
    $def->setArguments($arguments)->setProperties($properties)->setMethodCalls($calls);
    $pass->process($container);
    $expected = [$def->getArguments(), $def->getProperties(), $def->getMethodCalls()];
    $n = 'wide' === $case ? max(10, intdiv($iterations, 4)) : $iterations;
    for ($i = -25; $i < $n; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $def->setArguments($arguments)->setProperties($properties)->setMethodCalls($calls);
        $pass->process($container);
    }
    $results['resolve '.$case] = (hrtime(true) - $start) / $n;
    if ([$def->getArguments(), $def->getProperties(), $def->getMethodCalls()] !== $expected) {
        throw new LogicException('Unstable reference resolution.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
