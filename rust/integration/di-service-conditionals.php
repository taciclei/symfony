<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceConditionals;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_service_conditionals as serviceConditionals;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_conditionals')) {
    throw new \LogicException('Unexpected conditional backend.');
}
$builder = new ContainerBuilder();
$builder->register('page', \stdClass::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'getServiceConditionals'))->getClosure($dumper);
$available = new Reference('page', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE);
$initialized = new Reference('page', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE);
$missing = new Reference('unknown', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE);
$public = "isset(\$container->services['page']) && \$container->has('page')";
$private = "isset(\$container->privates['page'])";
$values = [$available, ['inner' => [$initialized, $available]], $initialized];
if ($native) {
    $custom = new class('page') extends Reference {
        public function getInvalidBehavior(): int
        {
            throw new \LogicException('Unexpected callback.');
        }
    };
    if (7 !== serviceConditionals($dumper, $values, 0)
        || ["isset(\$container->services['page'])", "\$container->has('page')"] !== serviceConditionals($dumper, $values, 7)
        || false !== serviceConditionals($dumper, [$available, $missing], 7)
        || null !== serviceConditionals($dumper, [$available, [$custom]], 7)
        || null !== serviceConditionals($dumper, [new Reference("a\nb", ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)], 7)
    ) {
        throw new \LogicException('Unexpected native condition.');
    }
}

$definition = $builder->getDefinition('page');
for ($i = 0; $i < 512; ++$i) {
    $visible = 0 === $i % 2;
    $definition->setPublic($visible);
    if (($visible ? $public : $private) !== $emit($values) || 'false' !== $emit([$initialized, $missing])) {
        throw new \LogicException('Stale service condition.');
    }
}

$weak = \WeakReference::create($initialized);
unset($initialized, $values);
if (null !== $weak->get()) {
    throw new \LogicException('The condition scan retained a reference.');
}

// A reflected closure and a normal method call have separate function caches.
$wrap = (new \ReflectionMethod($dumper, 'wrapServiceConditionals'))->getClosure($dumper);
$definition->setPublic(true);
$wrap([$available], "        yield 1;\n");
eval(<<<'PHP'
    namespace Symfony\Component\DependencyInjection\Dumper;
    function implode($separator, $parts)
    {
        if (' && ' === $separator) {
            throw new \LogicException('Condition join rebound after first use.');
        }

        return \implode($separator, $parts);
    }
    PHP);
$unusual = [new Reference("a\nb", ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)];
$emit($unusual);
$wrap($unusual, "        yield 1;\n");
