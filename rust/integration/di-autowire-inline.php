<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Compiler\ResolveAutowireInlineAttributesPass;

use function interface_exists as originalInterfaceExists;
use function symfony_rust_autowire_inline as inlineArguments;
use function symfony_rust_autowire_inline_walk as inlineWalk;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class InlineArgumentsProbe
{
    public function __construct(string $plain, string $other)
    {
    }

    public function configure(#[AutowireInline(\stdClass::class)] object $first, object $second)
    {
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_autowire_inline') || $native !== \function_exists('symfony_rust_autowire_inline_walk')) {
    throw new \LogicException('Unexpected inline argument backend.');
}

$phase = $argv[2] ?? 'roots';
$run = static function () {
    $builder = new ContainerBuilder();
    $builder->register('ordinary', InlineArgumentsProbe::class)->setAutowired(true);
    (new ResolveAutowireInlineAttributesPass())->process($builder);
};
if ('late' === $phase) {
    $run();
}
if ('roots' !== $phase) {
    function interface_exists(string $name, bool $autoload = true): bool
    {
        ++$GLOBALS['inlineChecks'];

        return originalInterfaceExists($name, $autoload);
    }
}
$GLOBALS['inlineChecks'] = 0;
$events = [];
$loader = static function ($class) use (&$events) {
    if (AutowireInline::class === $class) {
        $events[] = $class;
    }
};
spl_autoload_register($loader, true, true);
$cold = !class_exists(AutowireInline::class, false);
$run();
spl_autoload_unregister($loader);
if (($cold ? [AutowireInline::class] : []) !== $events) {
    throw new \LogicException('Unexpected reflection autoload sequence.');
}
if (('override' === $phase ? 2 : 0) !== $GLOBALS['inlineChecks']) {
    throw new \LogicException('Unexpected ContainerBuilder constructor calls.');
}

if ($native) {
    $method = new \ReflectionMethod(InlineArgumentsProbe::class, 'configure');
    if ('roots' !== $phase) {
        if (null !== inlineArguments($method, [], false)) {
            throw new \LogicException('A namespace override must defer to PHP.');
        }
    } else {
        $active = (new Definition(InlineArgumentsProbe::class))->setAutowired(true)->setAbstract(true);
        $plain = new Definition();
        $ignored = (clone $active)->addTag('container.ignore_attributes');
        $roots = ['a' => $plain, 'b' => $active, 'c' => $ignored];
        if ([2, 'b'] !== inlineWalk($roots, 0) || 'c' !== inlineWalk($roots, 2) || null !== inlineWalk($roots, 4)) {
            throw new \LogicException('Unexpected resume point for inline services.');
        }
        if ([0 => null] !== inlineArguments($method, [], false)
            || [] !== inlineArguments($method, [null], false)
            || [] !== inlineArguments($method, ['$first' => '', 0 => ''], false)
            || [0 => null] !== inlineArguments($method, ['index_0' => ''], true)
            || null !== inlineArguments(new \ReflectionFunction('strlen'), [], false)
            || null !== inlineArguments(new \ReflectionMethod(\ArrayObject::class, 'offsetSet'), [], false)
            || null !== inlineArguments($method, [1 => &$plain], false)
        ) {
            throw new \LogicException('Unexpected explicit or reflected argument source.');
        }
        for ($i = 0; $i < 4096; ++$i) {
            $attribute = new AutowireInline(\stdClass::class);
            $weak = \WeakReference::create($attribute);
            $child = (bool) ($i % 2);
            $key = $child ? 'index_1' : 1;
            $plan = inlineArguments($method, ['$first' => $attribute, $key => $attribute], $child);
            unset($attribute);
            if (['$first', $key] !== $plan || null !== $weak->get()) {
                throw new \LogicException('An inline argument escaped its signature.');
            }
        }
    }
}

echo "Autowire inline checks passed ($phase).\n";
