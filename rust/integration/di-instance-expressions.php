<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\InstanceExpressions;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Variable;

use function symfony_rust_constructor_arguments as constructorArguments;
use function symfony_rust_instance_expression as instanceExpression;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_expression')) {
    throw new \LogicException('Unexpected instance backend.');
}
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$line = new Definition('Line');
$storage = new \SplObjectStorage();
$storage[$line] = new Variable('item');
$field = new \ReflectionProperty($dumper, 'definitionVariables');
$field->setValue($dumper, $storage);
$page = new Definition('Shop\Page', [$line]);
$emit($page);
if ($native) {
    if (true !== instanceExpression($dumper, 'Shop\Page', null)
        || 'new \Shop\Page()' !== instanceExpression($dumper, 'Shop\Page', [])
        || '\Shop\Page::build($item)' !== instanceExpression($dumper, ['Shop\Page', 'build'], ['$item'])
        || null !== instanceExpression($dumper, ['Shop\Page', 'bad-call'], [])
        || null !== instanceExpression($dumper, 'Uncached', [])
        || null !== instanceExpression($dumper, 'Shop\Page', [false])
        || null !== constructorArguments($dumper, [clone $line], 63)
        || ['$item'] !== constructorArguments($dumper, [$line], 63)
    ) {
        throw new \LogicException('Unexpected native expression.');
    }
    $custom = new class extends \SplObjectStorage {
        public function offsetGet(mixed $object): mixed
        {
            throw new \LogicException('Unexpected access to application storage.');
        }
    };
    $custom[$line] = new Variable('other');
    $field->setValue($dumper, $custom);
    if (null !== constructorArguments($dumper, [$line], 63)) {
        throw new \LogicException('Custom storage requires PHP.');
    }
    $field->setValue($dumper, $storage);
}

for ($i = 0; $i < 512; ++$i) {
    $storage[$line] = $variable = new Variable('line'.$i);
    $factory = $i % 2 ? ['Shop\Page', 'create'] : null;
    $page->setFactory($factory)->setArguments([[1, true, $line], 'offset' => $i]);
    $expected = $factory ? '\Shop\Page::create' : 'new \Shop\Page';
    $arguments = ['[1, true, $line'.$i.']', 'offset: '.$i];
    $expected .= '('.implode(', ', $arguments).')';
    if ($expected !== $emit($page)
        || ($native && $expected !== instanceExpression($dumper, $factory ?? 'Shop\Page', $arguments))
        || ($native && $arguments !== constructorArguments($dumper, $page->getArguments(), 63))
    ) {
        throw new \LogicException('Variable reuse changed a generated expression.');
    }
    $weak = \WeakReference::create($variable);
    unset($variable, $storage[$line]);
    if (null !== $weak->get()) {
        throw new \LogicException('The renderer retained a released variable.');
    }
}
