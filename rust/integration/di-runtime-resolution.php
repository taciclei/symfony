<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_runtime_resolution')) {
    throw new LogicException('Missing runtime resolution support.');
}

$builder = new ContainerBuilder();
$builder->set('shared', $object = new stdClass());
$builder->setParameter('label', 'before');
$ref = new Reference('shared');
$label = new Parameter('label');

if ('roots' === $phase) {
    $args = [-1 => $ref, 'label' => $label, ['raw' => '%foo%'], 'tail' => null];
    $expected = [-1 => $object, 'label' => 'before', ['raw' => '%foo%'], 'tail' => null];
    if ($expected !== $builder->resolveServices($args)) {
        throw new LogicException('Unexpected order, parameter or service identity.');
    }
    if ($native) {
        $local = new stdClass();
        $missing = new Reference('missing');
        $recursive = [];
        $recursive[] = &$recursive;
        if ([$expected] !== symfony_rust_runtime_resolution($builder, $args, [])
            || [[$local]] !== symfony_rust_runtime_resolution($builder, [$ref], ['shared' => $local])
            || true !== symfony_rust_runtime_resolution($builder, [null, ['value' => 1]], [])
            || [1 => [0 => $ref, 2 => $missing, 4 => false]] !== symfony_rust_runtime_resolution($builder, [$ref, 1, $missing, 2, false], [])
            || null !== symfony_rust_runtime_resolution($builder, $recursive, [])
            || 0 !== symfony_rust_runtime_resolution($builder, [new Parameter('env(EXAMPLE)')], [])
            || 'service' !== symfony_rust_runtime_resolution($builder, [true, 'service' => $missing], [])
            || -30 !== symfony_rust_runtime_resolution($builder, [-30 => $missing], [])
            || null !== symfony_rust_runtime_resolution(new class extends ContainerBuilder {}, [$ref], [])
        ) {
            throw new LogicException('Unexpected runtime resolution plan.');
        }
    }
} elseif ('live' === $phase) {
    $bag = $builder->getParameterBag();
    $bag->deprecate('label', 'example/app', '1.0');
    $calls = 0;
    $replacement = new stdClass();
    set_error_handler(static function (int $type, string $message) use (&$calls, $builder, $replacement): bool {
        if (\E_USER_DEPRECATED !== $type || !str_contains($message, '"label"')) {
            return false;
        }
        ++$calls;
        $builder->set('shared', $replacement);

        return true;
    });
    try {
        $values = $builder->resolveServices([$ref, 1, $label, 2, $ref]);
    } finally {
        restore_error_handler();
    }
    if (1 !== $calls || [$object, 1, 'before', 2, $replacement] !== $values) {
        throw new LogicException('A deprecation must run before resolving the next service.');
    }
    $environment = new Parameter('env(EXAMPLE)');
    $values = $builder->resolveServices([$environment, false, $environment]);
    if ($values[0] !== $values[2] || !isset($bag->getEnvPlaceholders()['EXAMPLE'][$values[0]])) {
        throw new LogicException('Environment placeholder identity changed.');
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $builder->set('shared', $service = new stdClass());
        $builder->setParameter('label', $i);
        $weak = WeakReference::create($service);
        $values = $builder->resolveServices([['n' => $i], $ref, $label, $ref]);
        if ([['n' => $i], $service, $i, $service] !== $values) {
            throw new LogicException('Stale parameter or shared service.');
        }
        $builder->set('shared', null);
        unset($values, $service);
        if (null !== $weak->get()) {
            throw new LogicException('Runtime resolution retained a service.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown runtime resolution phase.');
}

echo "Runtime resolution checks passed ($phase).\n";
