<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveBindingsPass;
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

foreach ([ResolveBindingsPass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class, Reference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class ServiceBindingCatalog
{
}

final class ServiceBindingController
{
    public function __construct(?ServiceBindingCatalog $catalog, #[Target('page_title')] string $label, $page = 1)
    {
    }

    public static function create(int $number, string $title): void
    {
    }

    public function configure(string $first, string $second): void
    {
    }
}

$results = [];
$pass = new ResolveBindingsPass();
foreach (['empty', 'plain', 'arguments', 'explicit', 'class', 'name', 'typed', 'target', 'parsed', 'variable', 'gap', 'calls', 'factory', 'child', 'nested', 'services', 'mixed', 'many'] as $case) {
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
            'mixed', 'many' => ['arguments', 'class', 'parsed', 'calls', 'plain', 'factory', 'gap', 'nested'][$i % 8],
            default => $case,
        };
        $class = ServiceBindingController::class;
        $type = ServiceBindingCatalog::class;
        $item = 'child' === $kind ? (new ChildDefinition('base'))->setClass($class) : new Definition($class);
        $builder->setDefinition('product.'.$i, $item);
        $ref = new Reference('repository');
        $calls = $output = $args = $target = $bindings = [];
        switch ($kind) {
            case 'child':
            case 'arguments':
                $args = $target = [$ref, 'title', [1, 2, 3]];
                break;
            case 'explicit':
                $bindings = ['$page' => new BoundArgument(5, false)];
                $args = $target = [$ref, 'title', null];
                break;
            case 'class':
            case 'typed':
                $bindings = ['class' === $kind ? $type : $type.' $catalog' => $ref];
                $target = [$ref];
                break;
            case 'name':
                $bindings = ['$page' => 42];
                $target = [2 => 42];
                break;
            case 'target':
            case 'parsed':
            case 'variable':
                $key = match ($kind) {
                    'target' => 'string $page_title',
                    'parsed' => 'string $pageTitle',
                    'variable' => 'string $label',
                };
                $bindings = [$key => 'index'];
                $target = [1 => 'index'];
                break;
            case 'gap':
                $args = ['page' => 1];
                $bindings = [$type => $ref, '$label' => 'new'];
                $target = [$ref, 'new', 1];
                break;
            case 'calls':
                $calls = [['configure', [], true]];
                $bindings = ['string $first' => 'a', '$second' => 'b'];
                $output = [['configure', ['a', 'b'], true]];
                break;
            case 'factory':
                $item->setFactory([$class, 'create']);
                $bindings = ['string $title' => 'title', 'int $number' => 5];
                $target = [5, 'title'];
                break;
            case 'nested':
                $nested = new Definition($class);
                $bindings = [$type => $ref];
                $args = $target = [$nested];
                $reset[] = [$nested, [new TypedReference($type, $type)], []];
                $expected[] = [$nested, [$ref], []];
                break;
        }
        $item->setBindings($bindings);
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
                throw new LogicException('Unexpected service bindings for '.$case.'.');
            }
        }
    }
    $results['bindings '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
