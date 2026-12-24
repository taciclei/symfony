<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarExporter;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\TagDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function deepclone_from_array as restore;
use function symfony_rust_tag_decorator_mode as tagDecoratorMode;
use function symfony_rust_tag_decorator_reusable as tagDecoratorReusable;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

$run = static function (): void {
    $builder = new ContainerBuilder();
    foreach (['a', 'b', 'c'] as $id) {
        $builder->register($id)->addTag('group');
    }
    $builder->register('template', \stdClass::class)->addResourceTag('container.tag_decorator', ['decorates_tag' => 'group']);
    (new TagDecoratorPass())->process($builder);
    foreach (['a', 'b', 'c'] as $id) {
        if ([$id, null, 0] !== $builder->getDefinition('.decorator.'.$id.'.template')->getDecoratedService()) {
            throw new \LogicException('Incorrect decorator target.');
        }
    }
};
if ('late' === $phase) {
    $run();
}
$GLOBALS['cloneCalls'] = 0;
if ('roots' !== $phase) {
    function deepclone_from_array(array $payload, ?array $allowedClasses, bool $allowNamedClosure): mixed
    {
        ++$GLOBALS['cloneCalls'];

        return restore($payload, $allowedClasses, $allowNamedClosure);
    }
}
$run();
if (('override' === $phase ? 3 : 0) !== $GLOBALS['cloneCalls']) {
    throw new \LogicException('Incorrect deepclone_from_array binding.');
}

if ($native && 'roots' === $phase) {
    $definition = new Definition(\stdClass::class, [['key' => 'value']]);
    $payload = (new DeepCloner($definition))->toArray();
    $nested = (new DeepCloner(new Definition(null, [new Reference('inner')])))->toArray();
    $child = (new DeepCloner(new ChildDefinition('parent')))->toArray();
    if (null !== tagDecoratorMode(null, 1) || -1 !== tagDecoratorMode([], 1)
        || 0 !== tagDecoratorMode([], 3) || 1 !== tagDecoratorMode([], '3')
        || 1 !== tagDecoratorMode([[]], 3) || 2 !== tagDecoratorMode([[], []], 1)
        || tagDecoratorReusable($child) || tagDecoratorReusable($nested)
        || tagDecoratorReusable(null) || tagDecoratorReusable($payload + ['states' => []])
    ) {
        throw new \LogicException('Incorrect decorator plan.');
    }

    $source = (new \ReflectionFunction('deepclone_from_array'))->getFileName();
    if ($source && str_ends_with($source, '/symfony/polyfill-deepclone/bootstrap81.php') && !tagDecoratorReusable($payload)) {
        throw new \LogicException('A plain definition should be reusable.');
    }

    $payload['properties'][Definition::class]['extra'] = [0 => 'dynamic'];
    if (tagDecoratorReusable($payload)) {
        throw new \LogicException('Unknown properties require hydration.');
    }
    unset($payload['properties'][Definition::class]['extra']);
    $payload['properties'][Definition::class]['arguments'][0] = array_fill(0, 513, 1);
    if (tagDecoratorReusable($payload)) {
        throw new \LogicException('Unbounded decorator graph.');
    }
    $cycle = [];
    $cycle[] = &$cycle;
    $payload['properties'][Definition::class]['arguments'][0] = $cycle;
    if (tagDecoratorReusable($payload)) {
        throw new \LogicException('Recursive array accepted.');
    }
    unset($cycle);
    for ($i = 0; $i < 4096; ++$i) {
        $object = new \stdClass();
        $weak = \WeakReference::create($object);
        $payload['properties'][Definition::class]['arguments'][0] = [$object];
        if (tagDecoratorReusable($payload)) {
            throw new \LogicException('Nested object accepted.');
        }
        unset($object, $payload['properties'][Definition::class]['arguments'][0]);
        if (null !== $weak->get()) {
            throw new \LogicException('A decorator retained a service.');
        }
    }
}

echo "Tag decorator checks passed ($phase).\n";
