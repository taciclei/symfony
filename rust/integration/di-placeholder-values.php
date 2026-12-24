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

use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

use function explode as originalExplode;
use function get_debug_type as originalType;
use function symfony_rust_placeholder_bindings as placeholderBindings;
use function symfony_rust_placeholder_parameters as placeholderParameters;
use function symfony_rust_placeholder_values as placeholderValues;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
foreach (['bindings', 'parameters', 'values'] as $operation) {
    if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_placeholder_'.$operation)) {
        throw new \LogicException('Unexpected placeholder validation backend.');
    }
}

$bag = new class(['one' => 1, 'two' => 2, 'env(RAW)' => 'original']) extends EnvPlaceholderParameterBag {
    public function getEnvPlaceholders(): array
    {
        return ['RAW' => ['plain'], 'default:one:custom:X' => ['nested'], 'custom:Y' => ['typed']];
    }
};
$bag->setProvidedTypes(['custom' => ['bool']]);
$container = new class($bag) extends ContainerBuilder {
    public function getExtensions(): array
    {
        return ['plain' => new \stdClass()];
    }
};
$pass = new ValidateEnvPlaceholdersPass();
$storage = new \ReflectionProperty(BaseNode::class, 'placeholders');
$phase = $argv[2] ?? 'roots';

if ('late' === $phase) {
    $pass->process($container);
    BaseNode::resetPlaceholders();
}
if ('roots' !== $phase) {
    function get_debug_type(mixed $value): string
    {
        return 'original' === $value ? 'custom' : originalType($value);
    }

    function explode(string $separator, string $string, int $limit = \PHP_INT_MAX): array
    {
        return originalExplode($separator, str_replace('default:one:', 'default:two:', $string), $limit);
    }
}

$override = 'override' === $phase;
$expected = [
    'plain' => [($override ? 'custom' : 'string') => 'original'],
    'nested' => ['int' => $override ? 2 : 1, 'bool' => false],
    'typed' => ['bool' => false],
];
for ($i = 0; $i < 8; ++$i) {
    $pass->process($container);
    if ($storage->getValue() !== $expected) {
        throw new \LogicException('Unexpected namespace binding for '.$phase);
    }
    BaseNode::resetPlaceholders();
}

if ($native && 'roots' === $phase) {
    $fixtures = ['array' => [], 'bool' => false, 'float' => 0.0, 'int' => 0, 'string' => ''];
    $params = ['one' => 1, 'env(NULL)' => null];
    $types = ['custom' => ['bool', 'array', 'BackedEnum']];
    $context = [$params, $types, $fixtures];
    $ref = 1;
    if (15 !== placeholderBindings(15) || !placeholderParameters($params)
        || placeholderParameters(['a' => &$ref]) || placeholderParameters(['+1' => true])
        || placeholderParameters(['foo' => new \stdClass()]) || placeholderParameters([1 => 'numeric'])
        || null !== placeholderValues([], [], 15) || null !== placeholderValues(false, $context, 15)
        || null !== placeholderValues(['X' => []], $context, 0)
        || ['NULL' => ['string' => null]] !== placeholderValues(['X' => [], 'NULL' => [], 'custom:X' => []], $context, 1)
    ) {
        throw new \LogicException('Invalid snapshot or partial binding mask.');
    }
    $deep = str_repeat('default:one:', 8192).'NULL';
    if ([$deep => ['int' => 1, 'string' => null]] !== placeholderValues([$deep => []], $context, 15)) {
        throw new \LogicException('Incorrect result for a deep chain of defaults.');
    }
    $keys = ['custom:A' => [], 'custom:B' => [], 'default:one:NULL' => []];
    for ($i = 0; $i < 4096; ++$i) {
        $context[0]['one'] = $i;
        $result = placeholderValues($keys, $context, 15);
        $result['custom:A']['array'][] = $i;
        if (['bool' => false, 'array' => [], 'BackedEnum' => null] !== $result['custom:B']
            || ['int' => $i, 'string' => null] !== $result['default:one:NULL']
            || [] !== $context[2]['array']
        ) {
            throw new \LogicException('Shared fixtures did not separate on write.');
        }
    }
}

echo "Configuration placeholder checks passed ($phase).\n";
