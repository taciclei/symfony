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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_definition_imports as definitionImports;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== function_exists('symfony_rust_definition_imports')) {
    throw new LogicException('Unexpected definition import backend.');
}
if ('rust' !== $argv[1]) {
    return;
}

$target = new ContainerBuilder();
$source = new ContainerBuilder();
$target->setDefinition('service_container', $source->getDefinition('service_container'));
$target->register('kept', 'Original');
$source->register('kept', 'Excluded')->addTag('container.excluded');
$source->register('hole', 'Removed');
$source->removeDefinition('hole');
$source->register('-2', 'Number');
$source->setDefinition('01', new ChildDefinition('kept'));
$incoming = $source->getDefinitions();
$before = $target->getDefinitions();
if (true !== definitionImports($target, $incoming) || $before !== $target->getDefinitions()) {
    throw new LogicException('Expected a read-only union decision for sparse keys.');
}
$target->setAlias('01', 'kept');
if (false !== definitionImports($target, $incoming)) {
    throw new LogicException('The alias must be removed.');
}
$target->removeAlias('01');
$target->register('-2', 'Old');
if (false !== definitionImports($target, $incoming)) {
    throw new LogicException('The definition must be replaced.');
}
$target->removeDefinition('-2');
if (false !== definitionImports($target, $incoming)) {
    throw new LogicException('The removed ID needs a setter.');
}

$source->register('shared', 'Skipped')->addTag('container.excluded');
$target->set('shared', new stdClass());
if (null !== definitionImports($target, $source->getDefinitions())) {
    throw new LogicException('A shared service may affect has().');
}

$value = new Definition();
$ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
    throw new LogicException('The scan must not initialize a lazy object.');
});
$custom = new class extends Definition {
    public function hasTag(string $name): bool
    {
        throw new LogicException('The scan must not invoke custom code.');
    }
};
$root = ['service_container' => $value];
foreach ([['bad' => $ghost], ['bad' => $custom], ['ref' => &$value], ['bad' => null], ["bad\nid" => $value], ['bad\\' => $value]] as $extra) {
    if (null !== definitionImports($target, $root + $extra)) {
        throw new LogicException('Expected the original PHP loop.');
    }
}

$builder = new ContainerBuilder();
$map = $root + ['new' => $value];
$builder->register('new', stdClass::class)->addArgument(new stdClass());
if (null !== definitionImports($builder, $map)
    || null !== definitionImports(new class extends ContainerBuilder {}, $map)
    || null !== definitionImports($builder, ['other' => $value] + $root)
    || null !== definitionImports(null, $map)
    || null !== definitionImports($builder, null)) {
    throw new LogicException('Unsafe definition import.');
}
$builder->removeDefinition('new');
$builder->compile();
if (null !== definitionImports($builder, $map)) {
    throw new LogicException('A compiled container must be rejected.');
}
