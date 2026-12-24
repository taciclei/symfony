<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_bulk_definitions as bulkDefinitions;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== function_exists('symfony_rust_bulk_definitions')) {
    throw new LogicException('Unexpected definition backend.');
}

if (!function_exists('strcspn')) {
    // The constructor itself registers service_container through the setter.
    $builder = (new ReflectionClass(ContainerBuilder::class))->newInstanceWithoutConstructor();
    $entries = ['first' => new Definition()];
    if ('rust' === $argv[1] && null !== bulkDefinitions($builder, $entries)) {
        throw new LogicException('Missing setter functions require PHP.');
    }
    try {
        $builder->addDefinitions($entries);
        throw new LogicException('Expected the original setter error.');
    } catch (Error $e) {
        if ('Call to undefined function Symfony\Component\DependencyInjection\strcspn()' !== $e->getMessage() || $builder->getDefinitions()) {
            throw $e;
        }
    }

    return;
}

if ('rust' !== $argv[1]) {
    return;
}

$builder = new ContainerBuilder();
$one = new Definition('One');
$ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
    throw new LogicException('The setter must leave a lazy definition untouched.');
});
$entries = ['one' => $one, 'gap' => new Definition(), -2 => $ghost, '01' => new ChildDefinition('one')];
unset($entries['gap']);
if (true !== bulkDefinitions($builder, $entries) || $builder->hasDefinition('one')) {
    throw new LogicException('Expected an insertion plan without mutations.');
}
$builder->setDefinitions($entries);
if ($entries !== $builder->getDefinitions() || true !== bulkDefinitions($builder, $entries)) {
    throw new LogicException('Expected identical objects after reset.');
}
$builder->setAlias('alias', 'one');
$builder->register('back');
$builder->removeDefinition('back');
$excluded = (new Definition())->addTag('container.excluded');
foreach (['one', 'back', 'alias'] as $id) {
    if (false !== bulkDefinitions($builder, [$id => $excluded])) {
        throw new LogicException('Expected an ordered write even for an excluded definition.');
    }
}
$builder->register('nested')->addArgument(new stdClass());
$weak = new WeakMap();
$weak[$one] = true;
foreach ([['one' => $excluded], ['nested' => $one], ['ref' => &$one], ['invalid' => new Alias('one')], ['lazy' => null], ["bad\nid" => $one]] as $invalid) {
    if (null !== bulkDefinitions($builder, $invalid)) {
        throw new LogicException('Expected the original setter loop.');
    }
}
$compiled = new ContainerBuilder();
$compiled->compile();
if (null !== bulkDefinitions(null, []) || null !== bulkDefinitions($builder, null)
    || null !== bulkDefinitions(new class extends ContainerBuilder {}, $entries)
    || null !== bulkDefinitions($compiled, $entries)) {
    throw new LogicException('Only uncompiled exact builders and arrays are eligible.');
}
