<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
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

foreach ([ServiceLocatorTagPass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class, Reference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new ServiceLocatorTagPass();
foreach (['empty', 'plain', 'arguments', 'child', 'empty map', 'pair', 'strings', 'typed', 'collision', 'gap', 'scalar', 'wrapped', 'nested', 'argument', 'wide', 'services', 'mixed', 'many'] as $case) {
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
            'services' => 'arguments',
            'mixed', 'many' => ['plain', 'arguments', 'child', 'strings', 'pair', 'wrapped', 'gap', 'typed'][$i % 8],
            default => $case,
        };
        $item = 'child' === $kind ? new ChildDefinition('base') : new Definition();
        $builder->setDefinition('service.'.$i, $item);
        $ref = new Reference('repo');
        $other = new Reference('catalog');
        $typed = new TypedReference('catalog', 'Catalog');
        $input = $output = [];
        switch ($kind) {
            case 'plain':
                $expected[] = [$item, [], false];
                continue 2;
            case 'child':
            case 'arguments':
                $args = [$ref, $typed, ['method' => true]];
                $item->setArguments($args)->addMethodCall('configure', [$other]);
                $expected[] = [$item, $args, false];
                continue 2;
            case 'pair':
                $input = [$ref, $other];
                $output = ['catalog' => $other, 'repo' => $ref];
                break;
            case 'strings':
                $input = $output = ['z' => $ref, 'a' => $other];
                break;
            case 'typed':
                $input = [$typed, 'display' => $other, $ref];
                $output = ['catalog' => $typed, 'display' => $other, 'repo' => $ref];
                break;
            case 'collision':
                $input = [$ref, $other, $typed];
                $output = ['repo' => $ref, 'catalog' => $typed];
                break;
            case 'gap':
                $input = [$ref, 9 => $other, 1 => $ref];
                $output = ['repo' => $ref, 9 => $other, 1 => $ref];
                break;
            case 'scalar':
                $input = $output = [null, 'name', false, 3];
                break;
            case 'wrapped':
                $input = ['db' => new ServiceClosureArgument($ref), 'page' => new ServiceClosureArgument($typed)];
                $output = ['db' => $ref, 'page' => $typed];
                break;
            case 'nested':
                $nested = new Definition('Page', [$ref]);
                $input = $output = ['page' => $nested];
                break;
            case 'argument':
                $arg = new ServiceLocatorArgument(['db' => $ref, 'catalog' => $typed]);
                $reset[] = [$item, [$arg]];
                $expected[] = [$item, null, false];
                continue 2;
            case 'wide':
                for ($j = 31; $j >= 0; --$j) {
                    $id = 'repo.'.$j;
                    $input[] = $output[$id] = new Reference($id);
                }
                ksort($output);
                break;
        }
        $item->addTag('container.service_locator');
        $reset[] = [$item, [$input]];
        $expected[] = [$item, $output, true];
    }

    $count = max(10, intdiv($iterations, max(1, $size)));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            foreach ($reset as [$item, $args]) {
                $item->setArguments($args);
            }
            $pass->process($builder);
        }
        $duration = hrtime(true) - $start;
        foreach ($expected as [$item, $args, $tagged]) {
            if ($tagged) {
                $entries = $item->getArgument(0);
                if (array_keys($entries) !== array_keys($args)) {
                    throw new LogicException('Unexpected key order for '.$case.'.');
                }
                foreach ($entries as $key => $entry) {
                    if (!$entry instanceof ServiceClosureArgument || [$args[$key]] !== $entry->getValues()) {
                        throw new LogicException('Unexpected locator entry for '.$case.'.');
                    }
                }
            } elseif (null === $args) {
                $id = $item->getArgument(0);
                if (!$id instanceof Reference || ['db', 'catalog'] !== array_keys($builder->getDefinition((string) $id)->getArgument(0))) {
                    throw new LogicException('Unresolved service locator argument.');
                }
            } elseif ($item->getArguments() !== $args) {
                throw new LogicException('Unexpected argument change.');
            }
        }
    }
    $results['locator '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
