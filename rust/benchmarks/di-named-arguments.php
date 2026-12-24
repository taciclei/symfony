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
use Symfony\Component\DependencyInjection\Compiler\ResolveNamedArgumentsPass;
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

foreach ([ResolveNamedArgumentsPass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class, Reference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class ServiceArgumentDependency
{
}

final class ServiceArgumentController
{
    public function __construct($id, $label = '', ...$items)
    {
    }

    public static function create($number, $title): self
    {
        return new self($number, $title);
    }

    public function configure($first, $second, ...$tail): void
    {
    }

    public function inject(ServiceArgumentDependency $main, ServiceArgumentDependency $other): void
    {
    }
}

$results = [];
$pass = new ResolveNamedArgumentsPass();
foreach (['empty', 'plain', 'numeric', 'sparse', 'named', 'gap', 'auto', 'mixed keys', 'variadic', 'typed', 'calls', 'factory', 'child', 'nested', 'services', 'mixed', 'many'] as $case) {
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
            'services' => 'numeric',
            'mixed', 'many' => ['numeric', 'named', 'variadic', 'typed', 'calls', 'factory', 'gap', 'nested'][$i % 8],
            default => $case,
        };
        $class = ServiceArgumentController::class;
        $item = 'child' === $kind ? (new ChildDefinition('base'))->setClass($class) : new Definition($class);
        $builder->setDefinition('product.'.$i, $item);
        $ref = new Reference('repository');
        $calls = $output = $args = $target = [];
        switch ($kind) {
            case 'numeric':
                $args = $target = [$ref, 'label', [1, 2, 3]];
                break;
            case 'sparse':
                $args = $target = [4 => $ref, -2 => 'label'];
                break;
            case 'named':
            case 'child':
                $args = ['$label' => 'label', '$id' => $ref];
                $target = [$ref, 'label'];
                break;
            case 'gap':
            case 'auto':
                $item->setAutowired('auto' === $kind);
                $args = ['$label' => 'label'];
                $target = 'auto' === $kind ? [1 => 'label'] : ['label' => 'label'];
                break;
            case 'mixed keys':
                $args = [1 => 'old', '$id' => $ref, '$label' => 'new'];
                $target = [$ref, 'new'];
                break;
            case 'variadic':
                $args = ['$items' => ['x' => 'A', 7 => 'B'], 0 => $ref, '$label' => null];
                $target = [$ref, null, 'A', 'B'];
                break;
            case 'typed':
                $calls = [['inject', [ServiceArgumentDependency::class => $ref]]];
                $output = [['inject', [$ref, $ref]]];
                break;
            case 'calls':
                $calls = [['configure', ['$second' => null, '$first' => $ref, '$tail' => ['B']], true]];
                $output = [['configure', [$ref, null, 'B'], true]];
                break;
            case 'factory':
                $item->setFactory([$class, 'create']);
                $args = ['$title' => 'title', '$number' => $ref];
                $target = [$ref, 'title'];
                break;
            case 'nested':
                $nested = new Definition($class);
                $args = $target = [$nested];
                $reset[] = [$nested, ['$id' => $ref], []];
                $expected[] = [$nested, [$ref], []];
                break;
        }
        if ($args !== $target || $calls !== $output) {
            $reset[] = [$item, $args, $calls];
        } else {
            $item->setArguments($args);
        }
        $expected[] = [$item, $target, $output];
    }

    $count = max(10, intdiv($iterations, max(1, $size)));
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            foreach ($reset as [$item, $args, $calls]) {
                if ($calls) {
                    $item->setMethodCalls($calls);
                } else {
                    $item->setArguments($args);
                }
            }
            $pass->process($builder);
        }
        $duration = hrtime(true) - $start;
        foreach ($expected as [$item, $args, $calls]) {
            if ($item->getArguments() !== $args || $item->getMethodCalls() !== $calls) {
                throw new LogicException('Unexpected service arguments for '.$case.'.');
            }
        }
    }
    $results['arguments '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
