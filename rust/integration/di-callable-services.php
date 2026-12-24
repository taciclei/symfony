<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Attribute\AsCallable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function array_is_list as isList;
use function symfony_rust_callable_declarations as callableDeclarations;
use function symfony_rust_callable_idle as callableIdle;
use function symfony_rust_callable_methods as callableMethods;
use function symfony_rust_callable_scalars as callableScalars;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

class CallableProbe
{
    #[AsCallable(['notify'])]
    public function sendMail()
    {
    }

    public function unrelated()
    {
    }
}

final class CallableChildProbe extends CallableProbe
{
}

final class CallableAliasProbe
{
    #[CallableAlias(['notify'])]
    public function sendMail()
    {
    }
}

$autoloads = [];
$loaded = class_exists(AsCallable::class, false);
spl_autoload_register(static function (string $class) use (&$autoloads): void {
    if (AsCallable::class === $class || CallableAlias::class === $class) {
        $autoloads[] = $class;
    }
    if (CallableAlias::class === $class) {
        class_alias(AsCallable::class, $class);
    }
}, true, true);

if ($native && !$loaded && (null !== callableMethods(CallableProbe::class) || $autoloads)) {
    throw new \LogicException('The filter must be loaded by PHP reflection.');
}
$exercise = static function (string $class): void {
    $builder = new ContainerBuilder();
    $builder->register('source', $class)->setAutoconfigured(true);
    (new RegisterAsCallableAttributesPass())->process($builder);
    (new RegisterCallableServicesPass())->process($builder);
    if ([[]] !== $builder->getDefinition('source::sendMail')->getTag('notify')) {
        throw new \LogicException('Missing callable tag.');
    }
};

if ('late' === $phase) {
    $exercise(CallableProbe::class);
}
$GLOBALS['listCalls'] = 0;
if ('roots' !== $phase) {
    function array_is_list(array $tags): bool
    {
        ++$GLOBALS['listCalls'];

        return isList($tags);
    }
}

$exercise(CallableProbe::class);
$exercise(CallableChildProbe::class);
$exercise(CallableAliasProbe::class);
$expected = $loaded ? [CallableAlias::class] : [AsCallable::class, CallableAlias::class];
if ($expected !== $autoloads || ('override' === $phase ? 3 : 0) !== $GLOBALS['listCalls']) {
    throw new \LogicException('Unexpected filter autoloading or namespace binding.');
}

if ($native && 'roots' === $phase) {
    $tags = [['method' => 'sendMail', 'declared_by' => CallableProbe::class]];
    $rule = ['method' => 'sendMail', 'declared_by' => 'ParentRule', 'inherited' => true];
    $other = ['method' => 'other', 'declared_by' => 'AnotherRule', 'inherited' => true];
    if ($tags !== callableMethods(CallableProbe::class) || ['sendMail'] !== callableMethods(CallableChildProbe::class)
        || null !== callableMethods(CallableAliasProbe::class) || null !== callableMethods('UnknownCallableClass')
        || ['sendMail' => CallableProbe::class, 'other' => 'AnotherRule'] !== callableDeclarations([$other, $rule, $tags[0]])
        || null !== callableDeclarations([['method' => '31', 'declared_by' => 'ParentRule']])
        || null !== callableDeclarations([['method' => 'missing']])
        || null !== callableDeclarations(null)
        || !callableScalars(['flags' => [null, 0, false, '', 0.5]]) || callableScalars(null)
    ) {
        throw new \LogicException('Incorrect callable plan.');
    }

    $definition = new Definition();
    $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function (): void {
        throw new \LogicException('Native traversal initialized a lazy definition.');
    });
    if (!callableIdle(['inactive' => $definition]) || callableIdle([$lazy])
        || callableIdle([$definition->setAutoconfigured(true)]) || !callableIdle([$definition->addTag('container.ignore_attributes')])
    ) {
        throw new \LogicException('Incorrect callable eligibility.');
    }
    $cycle = [];
    $cycle[] = &$cycle;
    if (callableScalars($cycle) || callableScalars(array_fill(0, 513, 1))) {
        throw new \LogicException('Unbounded tag attributes.');
    }
    unset($cycle);

    for ($i = 0; $i < 4096; ++$i) {
        $object = new \stdClass();
        $weak = \WeakReference::create($object);
        if (callableScalars(['key' => [0 => $object]]) || null !== callableDeclarations([$rule, ['method' => 'later', 'declared_by' => $object]])) {
            throw new \LogicException('Unexpected nested object.');
        }
        unset($object);
        if (null !== $weak->get()) {
            throw new \LogicException('Native code retained a callable argument.');
        }
    }
}

echo "Callable service checks passed ($phase).\n";
