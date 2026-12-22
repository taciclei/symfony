<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Resource;

use function str_starts_with as startsWith;

$phase = $argv[2] ?? 'roots';
if ('late' === $phase) {
    require \dirname(__DIR__, 2).'/vendor/autoload.php';
    new ComposerResource();
}
if ('roots' !== $phase) {
    function get_declared_classes(): array
    {
        $GLOBALS['composerHooks'][] = 'classes';

        return ['Closure'];
    }

    function str_starts_with(string $haystack, string $needle): bool
    {
        $GLOBALS['composerHooks'][] = $haystack;

        return startsWith($haystack, $needle);
    }
}

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\Config\Resource\ComposerResource;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function array_filter as originalFilter;
use function symfony_rust_composer_candidates as composerCandidates;
use function symfony_rust_decorator_attributes as decoratorAttributes;
use function symfony_rust_decorator_candidate as decoratorCandidate;
use function symfony_rust_decorator_constraints as decoratorConstraints;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

final class DecoratorPlainProbe
{
}

#[AsDecorator('target', within: '0', around: '')]
final class DecoratorOrderProbe
{
}

#[AsTagDecorator('app.tag')]
#[AsDecorator('target')]
final class DecoratorMixedProbe
{
}

$native = 'rust' === $argv[1];
foreach (['composer_candidates', 'decorator_candidate', 'decorator_attributes', 'decorator_constraints'] as $helper) {
    if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_'.$helper)) {
        throw new \LogicException('Unexpected decorator attribute backend.');
    }
}
$GLOBALS['composerHooks'] = [];
new ComposerResource();
if (('override' === $phase ? ['classes', 'Closure'] : []) !== $GLOBALS['composerHooks']) {
    throw new \LogicException('Unexpected Composer resource namespace calls.');
}

$filterClasses = [AsDecorator::class, AsTagDecorator::class];
$expected = array_values(originalFilter($filterClasses, static fn ($class) => !class_exists($class, false)));
$events = [];
$loader = static function ($class) use (&$events, $filterClasses) {
    if (\in_array($class, $filterClasses, true)) {
        $events[] = $class;
    }
};
spl_autoload_register($loader, true, true);
$pass = new AutowireAsDecoratorPass();
$builder = new ContainerBuilder();
$builder->register('plain', DecoratorPlainProbe::class)->setAutowired(true);
$pass->process($builder);
spl_autoload_unregister($loader);
if ($events !== $expected) {
    throw new \LogicException('Unexpected decorator filter autoload sequence.');
}

$exercise = static function () use ($pass) {
    $builder = new ContainerBuilder();
    $service = $builder->register('marked', DecoratorOrderProbe::class)->setAutowired(true);
    $pass->process($builder);
    if ([['within' => ['0'], 'around' => [''], 'priority' => null]] !== $service->getTag('container.decoration_order')) {
        throw new \LogicException('Lost a string constraint.');
    }
};
if ('late' === $phase) {
    $exercise();
}
if ('roots' !== $phase) {
    function array_filter(array $values, ?callable $callback = null, int $mode = 0): array
    {
        if (isset($values['within'], $values['around'])) {
            ++$GLOBALS['orderCalls'];
        }

        return originalFilter($values, $callback, $mode);
    }
}
$GLOBALS['orderCalls'] = 0;
$exercise();
$exercise();
if (('override' === $phase ? 2 : 0) !== $GLOBALS['orderCalls']) {
    throw new \LogicException('Unexpected array_filter binding.');
}

if ($native && 'roots' === $phase) {
    $service = (new ChildDefinition('base'))->setAbstract(true)->setAutowired(true)->addTag('container.excluded');
    if (true !== decoratorCandidate($service) || false !== decoratorCandidate($service->addTag('container.ignore_attributes'))
        || null !== decoratorCandidate(new class extends Definition {})
        || 0 !== decoratorAttributes(DecoratorPlainProbe::class) || 1 !== decoratorAttributes(DecoratorOrderProbe::class)
        || 3 !== decoratorAttributes(DecoratorMixedProbe::class) || null !== decoratorAttributes('UnknownDecoratorProbe')
    ) {
        throw new \LogicException('Unexpected native attribute selection.');
    }

    $classes = ['ComposerAutoloaderInitOne', 'ComposerAutoloaderInitTwo'];
    if ($classes !== composerCandidates(['Closure', $classes[0], 'composerautoloaderinit', 'Other', $classes[1]])
        || null !== composerCandidates(['Closure']) || null !== composerCandidates([$classes[0], false])
    ) {
        throw new \LogicException('Unexpected Composer initializer list.');
    }

    for ($i = 0; $i < 4096; ++$i) {
        $object = new \stdClass();
        $weak = \WeakReference::create($object);
        $attribute = new AsTagDecorator('tag', within: [42 => $object], around: (string) $i);
        $order = decoratorConstraints($attribute);
        if (['within' => [42 => $object], 'around' => [(string) $i]] !== $order) {
            throw new \LogicException('Unexpected order list.');
        }
        unset($attribute, $object, $order);
        if (null !== $weak->get()) {
            throw new \LogicException('A constraint retained a previous service.');
        }
    }
}

echo "Decorator attribute checks passed ($phase).\n";
