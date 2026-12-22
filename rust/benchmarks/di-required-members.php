<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredPropertiesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\Attribute\Required;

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

foreach ([AutowireRequiredMethodsPass::class, AutowireRequiredPropertiesPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_required_walk') || !function_exists('symfony_rust_required_members'))) {
    throw new LogicException('Missing required member helpers.');
}

class RequiredBenchmarkEmpty
{
}

class RequiredBenchmarkAction
{
    public string $alpha;
    public string $beta;
    public string $gamma;
    public string $delta;
    public string $epsilon;

    #[Required]
    public stdClass $clock;

    public function one(): void
    {
    }

    public function two(): void
    {
    }

    public function three(): void
    {
    }

    public function four(): void
    {
    }

    public function five(): void
    {
    }

    #[Required]
    public function inject(stdClass $value): void
    {
    }
}

class RequiredBenchmarkSingle
{
    #[Required]
    public stdClass $clock;

    #[Required]
    public function inject(stdClass $value): void
    {
    }
}

$results = [];
foreach ([4, 64, 256] as $size) {
    foreach (['plain', 'references', 'nested', 'first', 'last', 'empty', 'dense', 'single'] as $kind) {
        $builder = new ContainerBuilder();
        $methods = new AutowireRequiredMethodsPass();
        $properties = new AutowireRequiredPropertiesPass();
        $expected = [];
        $class = match ($kind) {
            'single' => RequiredBenchmarkSingle::class,
            'empty' => RequiredBenchmarkEmpty::class,
            default => RequiredBenchmarkAction::class,
        };
        for ($i = 0; $i < $size; ++$i) {
            $definition = $builder->register('consumer.'.$i, $class);
            if ('references' === $kind) {
                $definition->setArguments([new Reference('source'), 'literal', 42]);
            } elseif ('nested' === $kind) {
                $definition->setProperties(['nested' => new Definition(null, [['literal', 42]])])->addMethodCall('init', [new Reference('source')]);
            } elseif ('empty' === $kind || 'dense' === $kind || 'single' === $kind || ('first' === $kind && 0 === $i) || ('last' === $kind && $i === $size - 1)) {
                $definition->setAutowired(true);
                $expected[] = $definition;
            }
        }
        $count = max(4, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            foreach ($expected as $definition) {
                $definition->setMethodCalls([]);
                $definition->setProperties([]);
            }
            $start = hrtime(true);
            $methods->process($builder);
            $properties->process($builder);
            $elapsed += hrtime(true) - $start;
        }
        $results['required '.$kind.' '.$size] = $elapsed / $count;
        foreach ($expected as $definition) {
            if ('empty' === $kind) {
                if ($definition->getMethodCalls() || $definition->getProperties()) {
                    throw new LogicException('Unexpected injection.');
                }
            } elseif ([['inject', []]] !== $definition->getMethodCalls() || stdClass::class !== (string) ($definition->getProperties()['clock'] ?? '')) {
                throw new LogicException('Missing required member.');
            }
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $count = max(3, intdiv($iterations, 16 * $size));
    $elapsed = 0;
    for ($i = 0; $i < $count; ++$i) {
        $builder = new ContainerBuilder();
        $builder->register('source', ArrayIterator::class)->setPublic(true);
        for ($j = 0; $j < $size; ++$j) {
            $builder->register('consumer.'.$j, IteratorIterator::class)->setArguments([new Reference('source')])->setPublic(true);
        }
        $start = hrtime(true);
        $builder->compile();
        $elapsed += hrtime(true) - $start;
        if (!$builder->get('consumer.'.($size - 1)) instanceof IteratorIterator) {
            throw new LogicException('Missing compiled consumer.');
        }
    }
    $results['required compile '.$size] = $elapsed / $count;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
