<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\ExpressionLanguage\Expression;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_expression_arguments')) {
    throw new LogicException('Unexpected expression argument support.');
}

$bags = [new ParameterBag(), new EnvPlaceholderParameterBag(), new FrozenParameterBag()];
$builder = new ContainerBuilder();
$builder->set('live', $item = new stdClass());
$definition = $builder->register('expression', stdClass::class)->setShared(false)->setFactory('@=args');
if ('roots' === $phase) {
    $parameter = new Parameter('number');
    $inline = new Definition(stdClass::class);
    $nested = new ServiceLocatorArgument(['ignored' => new Reference('missing')]);
    $closure = new ServiceClosureArgument(new Reference('live'));
    $expression = new Expression('1 + 2');
    for ($i = 0; $i < 4096; ++$i) {
        $values = [$parameter, $inline, $nested, $closure, $expression, 'key' => '%literal%', 'value' => new Reference('live')];
        $values[$i + 17] = new TypedReference('missing', 'Type'.$i);
        unset($values[$i % 5]);
        $refs = $types = [];
        foreach ($values as $key => $value) {
            $refs[$key] = [$value, null];
            $types[$key] = $value instanceof TypedReference ? $value->getType() : '?';
        }
        $definition->setArguments($values);
        $locator = $builder->get('expression');
        if ($types !== $locator->getProvidedServices() || '%literal%' !== $locator->get('key') || $item !== $locator->get('value')) {
            throw new LogicException('Invalid argument order or eager lookup.');
        }
        if ($native && [$refs, $types] !== symfony_rust_expression_arguments($bags[$i % 3], [new ServiceLocatorArgument($values)])) {
            throw new LogicException('Incorrect expression maps.');
        }
    }
} elseif ('live' === $phase) {
    $custom = new class('live', 'Custom') extends TypedReference {
        public int $reads = 0;

        public function getType(): string
        {
            ++$this->reads;

            return parent::getType();
        }
    };
    $wrapper = new ServiceLocatorArgument([$custom]);
    if ($native) {
        $empty = new ServiceLocatorArgument();
        $child = new class extends ServiceLocatorArgument {};
        $lazy = (new ReflectionClass(ServiceLocatorArgument::class))->newLazyGhost(static fn () => throw new LogicException('Unexpected initialization.'));
        foreach ([null, [], [null], [2 => $empty], [$empty, $empty], [&$empty], [$wrapper], [$child], [$lazy], [new ServiceClosureArgument(1)]] as $args) {
            if (null !== symfony_rust_expression_arguments($bags[0], $args)) {
                throw new LogicException('Expected PHP argument handling.');
            }
        }
        if (null !== symfony_rust_expression_arguments(new class extends ParameterBag {}, [$empty])
            || null !== symfony_rust_expression_arguments(null, [$empty])
            || [[], []] !== symfony_rust_expression_arguments($bags[2], [$empty])
            || !symfony_rust_runtime_arguments($bags[2], [false, 1])
            || symfony_rust_runtime_arguments($bags[2], ['%missing%'])
            || symfony_rust_runtime_arguments($bags[2], [new Reference('live')])) {
            throw new LogicException('Unexpected parameter bag behavior.');
        }
    }
    $definition->setArguments($wrapper->getValues());
    for ($i = 1; $i <= 4096; ++$i) {
        $locator = $builder->get('expression');
        $builder->set('live', $next = new stdClass());
        if (['Custom'] !== $locator->getProvidedServices() || $i !== $custom->reads || $next !== $locator->get('0')) {
            throw new LogicException('Unexpected callback count or stale service.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $reference = new TypedReference('live', 'Item'.$i);
        $weak = WeakReference::create($reference);
        $definition->setArguments(['result' => &$reference]);
        $locator = $builder->get('expression');
        $definition->setArguments([]);
        $reference = new Reference('missing');
        if (!$weak->get() || $item !== $locator->get('result')) {
            throw new LogicException('Lost captured argument.');
        }
        unset($locator);
        if (null !== $weak->get()) {
            throw new LogicException('Retained a previous argument.');
        }
    }
} else {
    throw new InvalidArgumentException($phase);
}

echo "Expression factory checks passed ($phase).\n";
