<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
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

foreach ([Definition::class, ChildDefinition::class, Reference::class, Alias::class, IteratorArgument::class, ServiceLocatorTagPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$ref = new Reference('logger');
$optional = new Reference('cache', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
$typed = new TypedReference('app.client', 'app.client', ContainerInterface::NULL_ON_INVALID_REFERENCE, 'client');
$service = (new Definition(stdClass::class, [$ref, 'host', null]))
    ->setShared(false)
    ->setPublic(true)
    ->addMethodCall('configure', [$typed])
    ->addTag('app.service');
$child = (new ChildDefinition('app.parent'))->setPublic(true)->addArgument($ref);
$aliases = [new Alias('logger'), new Alias('app.client', true)];
$cases = [
    'empty' => new Definition(),
    'service' => $service,
    'child' => $child,
    'reference' => $ref,
    'optional' => $optional,
    'typed' => $typed,
    'zero' => new Alias('0'),
    'alias' => $aliases[0],
    'public' => $aliases[1],
    'blank' => new Alias(''),
    'argument' => new AbstractArgument('value'),
    'binding' => new BoundArgument(false),
    'iterator' => new IteratorArgument([$ref, $optional]),
    'closure' => new ServiceClosureArgument($ref),
    'env' => new EnvClosureArgument('APP_DEBUG'),
    'map' => new TaggedClassMapArgument('app.clients'),
    'proxy' => new LazyProxyArgument($typed),
    'locator' => new ServiceLocatorArgument(['app' => $ref, 'cache' => $optional]),
    'tagged' => new TaggedIteratorArgument('plugin'),
];
$results = [];
foreach ($cases as $case => $instance) {
    $expected = $instance->__serialize();
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $fields = $instance->__serialize();
    }
    $results['fields '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $fields) {
        throw new LogicException('Unstable fields.');
    }
    $expected = serialize($instance);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $bytes = serialize($instance);
    }
    $results['serialize '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $bytes) {
        throw new LogicException('Unstable serialization.');
    }
}
$iterations = max(10, intdiv($iterations, 10));
$expected = serialize($cases);
for ($i = -25; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $bytes = serialize($cases);
}
$results['serialize graph'] = (hrtime(true) - $start) / $iterations;
if ($expected !== $bytes) {
    throw new LogicException('Unstable graph.');
}

$container = new ContainerBuilder();
$map = [];
for ($i = 0; $i < 12; ++$i) {
    $map['slot'.$i] = new Reference('service.'.$i);
}
$id = (string) ServiceLocatorTagPass::register($container, $map);
for ($i = -25; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $locator = ServiceLocatorTagPass::register($container, $map);
}
$results['locator pass'] = (hrtime(true) - $start) / $iterations;
if ((string) $locator !== $id || 12 !== count($container->getDefinition($id)->getArgument(0))) {
    throw new LogicException('Unstable locator.');
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
