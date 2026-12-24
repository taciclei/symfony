<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveAutowireInlineAttributesPass;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([ResolveAutowireInlineAttributesPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_autowire_inline')) {
    throw new LogicException('Missing inline argument planner.');
}

final class InlinePlainService
{
    public function __construct(string $a, string $b, string $c, string $d)
    {
    }

    public function configure(string $a, string $b)
    {
    }
}

final class InlineAnnotatedService
{
    public function __construct(string $a, #[AutowireInline(stdClass::class)] stdClass $b, string $c)
    {
    }
}

final class InlineNestedService
{
    public function __construct(#[AutowireInline(InlineAnnotatedService::class)] InlineAnnotatedService $dependency)
    {
    }
}

$pass = new ResolveAutowireInlineAttributesPass();
$results = [];
foreach (['plain', 'autowired', 'supplied', 'named', 'setters', 'annotated', 'child', 'nested'] as $kind) {
    $class = match ($kind) {
        'annotated', 'child' => InlineAnnotatedService::class,
        'nested' => InlineNestedService::class,
        default => InlinePlainService::class,
    };
    $services = match ($kind) {
        'annotated', 'child' => 1,
        'nested' => 2,
        default => 0,
    };
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder();
            $expected = [];
            for ($j = 0; $j < $size; ++$j) {
                $definition = 'child' === $kind ? (new ChildDefinition('parent'))->setClass($class) : new Definition($class);
                $definition->setAutowired('plain' !== $kind);
                match ($kind) {
                    'supplied' => $definition->setArguments(['a', 'b', 'c', 'd']),
                    'named' => $definition->setArguments(['$c' => 'c', '$a' => 'a', '$d' => 'd', '$b' => 'b']),
                    'setters' => $definition->addMethodCall('configure', ['a', 'b']),
                    'child' => $definition->replaceArgument(1, ''),
                    default => null,
                };
                $name = 'service.'.$j;
                $builder->setDefinition($name, $definition);
                $expected[$name] = [$definition->getArguments(), $definition->getMethodCalls()];
            }
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;

            if (1 + $size * (1 + $services) !== count($builder->getDefinitions())) {
                throw new LogicException('Unexpected number of definitions.');
            }
            foreach ($expected as $name => [$arguments, $calls]) {
                $definition = $builder->getDefinition($name);
                if ($services) {
                    $id = '.autowire_inline.'.$name.'.1';
                    $arguments[match ($kind) {
                        'child' => '$b',
                        'nested' => 0,
                        default => 1,
                    }] = new Reference($id);
                    $inline = $builder->getDefinition($id);
                    if (2 === $services) {
                        $nested = '.autowire_inline.'.$name.'.2';
                        if (InlineAnnotatedService::class !== $inline->getClass() || $nested !== (string) $inline->getArgument(1)) {
                            throw new LogicException('Incorrect nested service.');
                        }
                        $inline = $builder->getDefinition($nested);
                    }
                    if (stdClass::class !== $inline->getClass()) {
                        throw new LogicException('Incorrect inline class.');
                    }
                }
                if ($arguments != $definition->getArguments() || $calls !== $definition->getMethodCalls()) {
                    throw new LogicException('Incorrect inline arguments or setters for '.$name);
                }
            }
        }
        $results['inline '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
