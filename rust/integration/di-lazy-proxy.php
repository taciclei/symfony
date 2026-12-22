<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Argument;

use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredPropertiesPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterServiceSubscribersPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveLazyProxyPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveParameterPlaceHoldersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

use function array_filter as originalFilter;
use function symfony_rust_lazy_proxy_target as proxyTarget;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_lazy_proxy_target')) {
    throw new \LogicException('Unexpected lazy proxy backend.');
}

if ('override' === ($argv[2] ?? null)) {
    function array_filter(array $array, ?callable $callback = null, int $mode = 0): array
    {
        ++$GLOBALS['filters'];

        return originalFilter($array, $callback, $mode);
    }

    $GLOBALS['filters'] = 0;
    $builder = new ContainerBuilder();
    $builder->register('pending')->addArgument(new LazyProxyArgument(new Reference('service')));
    foreach ([new RegisterServiceSubscribersPass(), new ResolveParameterPlaceHoldersPass(false, false), new AutowireRequiredMethodsPass(), new AutowireRequiredPropertiesPass()] as $pass) {
        $before = $GLOBALS['filters'];
        $pass->process($builder);
        if ($GLOBALS['filters'] !== 1 + $before) {
            throw new \LogicException('Missing interface validation in '.$pass::class);
        }
    }
    echo "Lazy proxy interface checks passed.\n";

    return;
}

if ($native) {
    $pending = new LazyProxyArgument(new Reference('service'));
    $definition = new Definition(null, [$pending]);
    $roots = ['one' => $definition];
    if ('one' !== symfony_rust_required_walk($roots, 0) || !\is_array(symfony_rust_tagged_iterator_walk($roots, 0))) {
        throw new \LogicException('Only the proxy resolver should visit this pending proxy.');
    }
    $pending->setValues([new Reference('service'), [\Countable::class]]);
    if (!\is_array(symfony_rust_required_walk($roots, 0))) {
        throw new \LogicException('Explicit interfaces need live validation.');
    }
}

$builder = new ContainerBuilder();
$target = $builder->register('10', \stdClass::class);
$builder->setAlias('service', '10');
$builder->setAlias('wrapped', 'service');
$builder->setAlias('loop1', 'loop2');
$builder->setAlias('loop2', 'loop1');
$builder->setDefinition('custom', new class extends Definition {});
$builder->register('unknown');
if ($native) {
    foreach (['loop1', 'custom', 'absent', 'unknown', 10, [], null] as $id) {
        if (null !== proxyTarget($builder, $id)) {
            throw new \LogicException('Unexpected selection of a dynamic target.');
        }
    }
    if (null !== proxyTarget(null, 'wrapped') || null !== proxyTarget(new class extends ContainerBuilder {}, 'wrapped')) {
        throw new \LogicException('Unexpected builder selection.');
    }
}

$builder->removeAlias('loop1');
$builder->removeAlias('loop2');
$builder->removeDefinition('custom');
$pass = new ResolveLazyProxyPass();
$consumer = $builder->register('consumer');
$builder->register('end');
for ($i = 0; $i < 4096; ++$i) {
    $lazy = 0 === $i % 3;
    $class = $i % 2 ? \stdClass::class : \ArrayObject::class;
    $target->setClass($class)->setLazy($lazy);
    $id = $i % 2 ? 'wrapped' : '10';
    if ($native && ($lazy ? true : $class) !== proxyTarget($builder, $id)) {
        throw new \LogicException('Unexpected native target.');
    }
    $reference = new TypedReference($id, \Countable::class);
    $proxy = new LazyProxyArgument($reference);
    $consumer->setArguments([[$proxy]]);
    $pass->process($builder);
    $actual = $consumer->getArgument(0)[0];
    if ($lazy) {
        if ($actual !== $reference) {
            throw new \LogicException('Expected the original reference.');
        }
    } elseif ($proxy !== $actual || $class !== $builder->getDefinition((string) $proxy->getValues()[2])->getClass()) {
        throw new \LogicException('Unexpected generated proxy.');
    }
}

if ($native) {
    foreach ([AbstractRecursivePass::class => ['processValue', 'enabled'], ResolveLazyProxyPass::class => ['createProxyDefinition', 'enabled']] as $class => [$method, $flag]) {
        if (true !== ((new \ReflectionMethod($class, $method))->getStaticVariables()[$flag] ?? null)) {
            throw new \LogicException('The compiler did not select the native path for '.$class);
        }
    }
}
echo "Lazy proxy resolution passed 4096 iterations.\n";
