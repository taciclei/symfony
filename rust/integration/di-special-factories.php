<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\SpecialFactories;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_instance_statement as instanceStatement;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_statement')) {
    throw new \LogicException('Unexpected special factory backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$create = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$current = (new Definition(null, [[17]]))->setFactory('current');
$closure = (new Definition(\Closure::class))->setFactory([\Closure::class, 'fromCallable']);
$cases = [
    [(clone $closure)->setArguments(['strval']), '\strval(...)'],
    [(clone $closure)->setArguments([['Shop\Page', 'load']]), '\Shop\Page::load(...)'],
    [(clone $closure)->setArguments(['Shop\Page::load']), '\Shop\Page::load(...)'],
];
$prefix = 'return (';
for ($i = 0; $i < 4; ++$i) {
    if ("return (17);\n" !== $create($current, $prefix)) {
        throw new \LogicException('Unexpected special factory projection.');
    }
    foreach ($cases as [$definition, $code]) {
        if ($prefix.$code.");\n" !== $create($definition, $prefix)) {
            throw new \LogicException('Unexpected special factory callable.');
        }
    }
}

if ($native) {
    $bound = instanceStatement($dumper, $current, $prefix, 0);
    if (!\is_int($bound) || !$bound || "return (17);\n" !== instanceStatement($dumper, $current, $prefix, $bound)) {
        throw new \LogicException('Unexpected special factory binding.');
    }
    foreach ($cases as [$definition, $code]) {
        $more = instanceStatement($dumper, $definition, $prefix, $bound);
        if (!\is_int($more) || !$more || $prefix.$code.");\n" !== instanceStatement($dumper, $definition, $prefix, $bound | $more)) {
            throw new \LogicException('Unexpected special factory call site.');
        }
        $bound |= $more;
    }
    foreach ([[1 => [2]], [[1 => 2]], [[new \stdClass()]], [17]] as $arguments) {
        if (null !== instanceStatement($dumper, $current->setArguments($arguments), $prefix, $bound)) {
            throw new \LogicException('Unexpected special factory keys.');
        }
    }
    foreach ([[], ['@=service()'], ['NotExported::load'], [[new Reference('page'), 'load']], ['strval', null]] as $arguments) {
        if (null !== instanceStatement($dumper, $closure->setArguments($arguments), $prefix, $bound)) {
            throw new \LogicException('Unexpected special factory receiver.');
        }
    }

    $other = new ContainerBuilder();
    $other->setParameter('defaults', [17]);
    $other->compile();
    $parameter = new PhpDumper($other);
    $parameter->dump();
    if (null !== instanceStatement($parameter, $current->setArguments([[17]]), $prefix, $bound)) {
        throw new \LogicException('Unexpected special factory parameter match.');
    }
}

$builder = new ContainerBuilder();
for ($i = 0; $i < 4; ++$i) {
    $builder->register('self.'.$i, Container::class)->setPublic(true)
        ->setFactory('current')->setArguments([[new Reference('service_container')]]);
    $builder->register('string.'.$i, \Closure::class)->setPublic(true)
        ->setFactory([\Closure::class, 'fromCallable'])->setArguments(['strval']);
    $builder->register('date.'.$i, \Closure::class)->setPublic(true)
        ->setFactory([\Closure::class, 'fromCallable'])
        ->setArguments([$i % 2 ? 'DateTimeImmutable::createFromFormat' : [\DateTimeImmutable::class, 'createFromFormat']]);
}
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'SpecialFactoryContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected special factory dump.');
}
eval(substr($code, 5));
$container = new \SpecialFactoryContainer();
for ($i = 0; $i < 4; ++$i) {
    $date = $container->get('date.'.$i);
    if ($container !== $container->get('self.'.$i) || (string) $i !== $container->get('string.'.$i)($i)
        || $date !== $container->get('date.'.$i) || '2031-02-03' !== $date('!Y-m-d', '2031-02-03')->format('Y-m-d')
    ) {
        throw new \LogicException('Unexpected special factory service.');
    }
}
