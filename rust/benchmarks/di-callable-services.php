<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Attribute\AsCallable;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\RegisterAsCallableAttributesPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterCallableServicesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
foreach ([RegisterAsCallableAttributesPass::class, RegisterCallableServicesPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && (!function_exists('symfony_rust_callable_idle') || !function_exists('symfony_rust_callable_methods') || !function_exists('symfony_rust_callable_declarations') || !function_exists('symfony_rust_callable_scalars'))) {
    throw new LogicException('Missing callable service support.');
}

final class CallablePlain
{
    public function apply()
    {
    }

    public function other()
    {
    }
}

interface CallableRule
{
    #[AsCallable(['rule'])]
    public function apply();
}

class CallableDirect implements CallableRule
{
    #[AsCallable(['direct'])]
    public function apply()
    {
    }

    public function ignored()
    {
    }
}

final class CallableInherited extends CallableDirect
{
}

final class CallableStatic
{
    #[AsCallable(['direct'])]
    public static function apply()
    {
    }
}

final class CallableNested
{
    #[AsCallable([['direct' => ['flags' => [['on' => false, 'priority' => 3], ['name' => null]]]]])]
    public function apply()
    {
    }
}

final class CallableMany
{
    #[AsCallable(['direct'])]
    public function apply()
    {
    }

    #[AsCallable(['direct'])]
    public function other()
    {
    }

    #[AsCallable(['direct'])]
    public function last()
    {
    }
}

$scan = new RegisterAsCallableAttributesPass();
$register = new RegisterCallableServicesPass();
$results = [];
foreach (['plain', 'ignored', 'unmarked', 'scan', 'register', 'cached', 'rules', 'direct', 'static', 'nested', 'inherited', 'many'] as $kind) {
    $class = match ($kind) {
        'unmarked' => CallablePlain::class,
        'static' => CallableStatic::class,
        'nested' => CallableNested::class,
        'inherited' => CallableInherited::class,
        'many' => CallableMany::class,
        default => CallableDirect::class,
    };
    $scanOnly = in_array($kind, ['plain', 'ignored', 'unmarked', 'scan'], true);
    $registerOnly = in_array($kind, ['register', 'cached', 'rules'], true);
    $methods = 'many' === $kind ? ['apply', 'other', 'last'] : ['apply'];
    $expected = 'nested' === $kind ? [['flags' => [['on' => false, 'priority' => 3], ['name' => null]]]] : [[]];
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder();
            if ('cached' === $kind) {
                $builder->getReflectionClass($class, false);
            }
            $sources = [];
            for ($j = 0; $j < $size; ++$j) {
                $id = 'source.'.$j;
                $service = $sources[$id] = $builder->register($id, $class)->setAutoconfigured('plain' !== $kind);
                if ('ignored' === $kind) {
                    $service->addTag('container.ignore_attributes');
                }
                if ($registerOnly) {
                    if ('rules' === $kind) {
                        $service->addTag(RegisterCallableServicesPass::TAG, ['method' => 'apply', 'declared_by' => CallableRule::class, 'inherited' => true]);
                    }
                    $service->addTag(RegisterCallableServicesPass::TAG, ['method' => 'apply', 'declared_by' => $class]);
                }
            }
            $start = hrtime(true);
            if (!$registerOnly) {
                $scan->process($builder);
            }
            if (!$scanOnly) {
                $register->process($builder);
            }
            $elapsed += hrtime(true) - $start;

            if (1 + $size * ($scanOnly ? 1 : 1 + count($methods)) !== count($builder->getDefinitions())) {
                throw new LogicException('Unexpected callable count.');
            }
            foreach ($sources as $id => $service) {
                $tags = 'scan' === $kind ? [['method' => 'apply', 'declared_by' => $class]] : [];
                if ($tags !== $service->getTag(RegisterCallableServicesPass::TAG)) {
                    throw new LogicException('Incorrect relay tag.');
                }
                if ($scanOnly) {
                    continue;
                }
                foreach ($methods as $method) {
                    $closure = $builder->getDefinition($id.'::'.$method);
                    [$target, $name] = $closure->getArgument(0);
                    if ($method !== $name || ('static' === $kind ? $target !== $class : !$target instanceof Reference || $id !== (string) $target)
                        || ('static' !== $kind) !== $closure->isLazy() || ['Closure', 'fromCallable'] !== $closure->getFactory()
                        || ['direct' => $expected] !== $closure->getTags()
                    ) {
                        throw new LogicException('Unexpected callable service.');
                    }
                }
            }
        }
        $results['callables '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
