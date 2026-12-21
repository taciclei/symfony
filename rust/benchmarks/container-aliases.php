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
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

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

foreach ([Alias::class, ContainerBuilder::class, Definition::class, Reference::class, ResolveReferencesToAliasesPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['direct' => 0, 'one' => 1, 'two' => 2, 'short' => 6, 'long' => 64, 'numeric' => 4, 'leading' => 4] as $case => $length) {
    $container = new ContainerBuilder();
    $id = 'service';
    $expected = $container->register($id, stdClass::class);
    for ($i = 0; $i < $length; ++$i) {
        $key = match ($case) {
            'numeric' => (string) $i,
            'leading' => '0'.$i,
            default => 'alias.'.$i,
        };
        $container->setAlias($key, $id);
        $id = $key;
    }
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $found = $container->findDefinition($id);
    }
    $results['find '.$case] = (hrtime(true) - $start) / $iterations;
    if ($found !== $expected) {
        throw new LogicException('Wrong definition instance.');
    }
}

foreach (['missing' => 0, 'unrelated' => 0, 'dangling' => 1, 'unresolved' => 12] as $case => $length) {
    $container = new ContainerBuilder();
    $id = 'missing';
    if ('unrelated' === $case) {
        $container->setAlias('unrelated', 'other');
    }
    for ($i = 0; $i < $length; ++$i) {
        $container->setAlias('a.'.$i, $id);
        $id = 'a.'.$i;
    }
    $n = max(10, intdiv($iterations, 4));
    for ($i = -30; $i < $n; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        try {
            $container->findDefinition($id);
            throw new LogicException('Resolved a missing definition.');
        } catch (ServiceNotFoundException $e) {
        }
    }
    $results['find '.$case] = (hrtime(true) - $start) / $n;
    if ('missing' !== $e->getId()) {
        throw new LogicException('Unexpected missing id.');
    }
}

$pass = new ResolveReferencesToAliasesPass();
$iterations = max(10, intdiv($iterations, 50));
foreach (['direct' => 0, 'one' => 1, 'short' => 6, 'mixed' => 12, 'long' => 32] as $case => $length) {
    $container = new ContainerBuilder();
    $container->register('service', stdClass::class);
    $consumer = $container->register('consumer', stdClass::class);
    $aliases = [];
    $id = 'service';
    for ($i = 0; $i < $length; ++$i) {
        $aliases['alias.'.$i] = new Alias($id);
        $id = 'alias.'.$i;
    }
    $references = [];
    for ($i = 0; $i < 24; ++$i) {
        $references[] = new Reference('mixed' === $case && $i % 2 ? 'service' : $id);
    }
    for ($i = -20; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $container->setAliases($aliases);
        $consumer->setArguments($references);
        $pass->process($container);
    }
    $results['pass '.$case] = (hrtime(true) - $start) / $iterations;
    foreach ($consumer->getArguments() as $reference) {
        if ('service' !== (string) $reference) {
            throw new LogicException('Unresolved reference.');
        }
    }
    foreach ($container->getAliases() as $alias) {
        if ('service' !== (string) $alias) {
            throw new LogicException('Unresolved alias.');
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
