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
use Symfony\Component\DependencyInjection\Compiler\ResolveFactoryClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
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

foreach ([ResolveFactoryClassPass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class, Reference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new ResolveFactoryClassPass();
foreach (['empty', 'plain', 'implicit', 'explicit', 'receiver', 'function', 'child', 'arguments', 'calls', 'configurator', 'inline', 'property', 'excluded', 'services', 'mixed', 'many'] as $case) {
    $size = match ($case) {
        'empty' => 0,
        'services', 'mixed' => 32,
        'many' => 256,
        default => 1,
    };
    $builder = new ContainerBuilder();
    $expected = $reset = [];
    for ($i = 0; $i < $size; ++$i) {
        $kind = match ($case) {
            'services' => 'plain',
            'mixed', 'many' => ['plain', 'implicit', 'receiver', 'explicit', 'arguments', 'calls', 'configurator', 'property'][$i % 8],
            default => $case,
        };
        $item = 'child' === $kind ? (new ChildDefinition('base'))->setClass('Product') : new Definition('Product');
        $builder->setDefinition('product.'.$i, $item);
        $ref = new Reference('repository');
        $factory = match ($kind) {
            'implicit', 'child', 'excluded' => [null, 'make'],
            'explicit' => ['Maker', 'make'],
            'receiver' => [$ref, 'make'],
            'function' => 'time',
            'inline' => [$nested = new Definition('Maker'), 'open'],
            default => null,
        };
        if (null !== $factory) {
            $item->setFactory($factory);
        }
        if ('excluded' === $kind) {
            $item->addTag('container.excluded');
        } elseif ('child' === $kind || 'implicit' === $kind) {
            $reset[] = $item;
            $factory = ['Product', 'make'];
        } elseif ('arguments' === $kind) {
            $item->setArguments([1, 'text', ['links' => [$ref, 0, false]], range(0, 15)]);
        } elseif ('calls' === $kind) {
            $item->addMethodCall('initialize', [$ref])->addMethodCall('withCode', ['A'], true);
        } elseif ('configurator' === $kind) {
            $item->setConfigurator([$ref, 'configure']);
        } elseif ('property' === $kind || 'inline' === $kind) {
            if ('property' === $kind) {
                $nested = new Definition('Maker');
                $item->setProperty('maker', [$nested]);
            }
            $reset[] = $nested;
            $expected[] = [$nested, ['Maker', 'make']];
        }
        $expected[] = [$item, $factory];
    }

    $count = max(10, intdiv($iterations, max(1, $size)));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            foreach ($reset as $item) {
                $item->setFactory([null, 'make']);
            }
            $pass->process($builder);
        }
        $duration = hrtime(true) - $start;
        foreach ($expected as [$item, $factory]) {
            if ($item->getFactory() !== $factory) {
                throw new LogicException('Unexpected factory for '.$case.'.');
            }
        }
    }
    $results['factory '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
