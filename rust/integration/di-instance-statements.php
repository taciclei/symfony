<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\InstanceStatements;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\ServiceLocator;

use function symfony_rust_instance_statement as instanceStatement;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_statement')) {
    throw new \LogicException('Unexpected instance backend.');
}

$builder = new ContainerBuilder();
$builder->register('shop', \stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['class' => 'StatementContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected instance dump.');
}
$create = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$page = new Definition('Shop\Page', ['index' => 3, 'active' => false]);
$factory = (new Definition('Shop\Page', [12]))->setFactory(['Shop\Page', 'load']);
$prefix = 'return ((';
$constructor = "return ((new \\Shop\\Page(index: 3, active: false)));\n";
$call = "return ((\\Shop\\Page::load(12)));\n";
for ($i = 0; $i < 3; ++$i) {
    if ($constructor !== $create($page, $prefix) || $call !== $create($factory, $prefix)) {
        throw new \LogicException('Unexpected instance code.');
    }
}

if ($native) {
    $bound = instanceStatement($dumper, $page, $prefix, 0);
    if (!\is_int($bound) || !$bound || $constructor !== instanceStatement($dumper, $page, $prefix, $bound)) {
        throw new \LogicException('Unexpected instance binding.');
    }

    $more = instanceStatement($dumper, $factory, $prefix, $bound);
    if (!\is_int($more) || !$more || $call !== instanceStatement($dumper, $factory, $prefix, $bound | $more)) {
        throw new \LogicException('Unexpected instance factory.');
    }

    $factory->setFactory(['Shop\Page', 'refresh']);
    if ('\Shop\Page::refresh(12)' !== instanceStatement($dumper, $factory, '', $bound | $more)
        || null !== instanceStatement($dumper, $page, 'return )', $bound)
        || null !== instanceStatement($dumper, $page, [], $bound)
        || null !== instanceStatement($dumper, $page, '', false)
        || null !== instanceStatement($dumper, new Definition('Uncached'), '', $bound)
        || null !== instanceStatement($dumper, new Definition(ServiceLocator::class), '', $bound)
        || null !== instanceStatement($dumper, new class('Shop\Page') extends Definition {}, '', $bound)
        || null !== instanceStatement($dumper, (new Definition())->setFactory(['Closure', 'fromCallable']), '', $bound)
    ) {
        throw new \LogicException('Unexpected instance delegation.');
    }

    $page->setArguments([new \stdClass()]);
    if (null !== instanceStatement($dumper, $page, '', $bound)) {
        throw new \LogicException('Unsupported argument should run in PHP.');
    }
}
