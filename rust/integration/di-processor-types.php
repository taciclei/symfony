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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

use function explode as originalExplode;
use function symfony_rust_processor_types as processorTypes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_processor_types')) {
    throw new \LogicException('Unexpected processor registration backend.');
}

final class ProcessorWithTypes implements EnvVarProcessorInterface
{
    public static array $declarations = [];

    public static function getProvidedTypes(): array
    {
        return self::$declarations;
    }

    public function getEnv(string $prefix, string $name, \Closure $getEnv): mixed
    {
        throw new \LogicException('Registration read an environment value.');
    }
}

$pass = new RegisterEnvVarProcessorsPass();
$phase = $argv[2] ?? 'roots';
if ('roots' !== $phase) {
    if ('late' === $phase) {
        $pass->process(new ContainerBuilder());
    }
    function explode(string $separator, string $string, int $limit = \PHP_INT_MAX): array
    {
        if ('|' === $separator) {
            $GLOBALS['reads'][] = $string;

            return ['float'];
        }

        return originalExplode($separator, $string, $limit);
    }

    $GLOBALS['reads'] = [];
    $builder = new ContainerBuilder();
    $builder->register('processor', ProcessorWithTypes::class)->addTag('container.env_var_processor');
    $provided = ProcessorWithTypes::$declarations = ['custom' => 'array|int', 'json' => 'string'];
    $pass->process($builder);
    $all = $provided + EnvVarProcessor::getProvidedTypes();
    $expected = 'late' === $phase ? [] : array_values($all);
    if ($GLOBALS['reads'] !== $expected) {
        throw new \LogicException('Unexpected explode() binding or prefix order.');
    }
    $types = $builder->getParameterBag()->getProvidedTypes();
    foreach ($all as $prefix => $declaration) {
        if (('late' === $phase ? originalExplode('|', $declaration) : ['float']) !== $types[$prefix]) {
            throw new \LogicException('Unexpected namespace override for '.$prefix);
        }
    }
    echo "Processor type namespace checks passed ($phase).\n";

    return;
}

if ($native) {
    $allowed = ['array', 'bool', 'float', 'int', 'string', \BackedEnum::class];
    $provided = ['a' => 'bool|bool|int', '01' => 'BackedEnum', -2 => 'float|string'];
    if (['a' => ['bool', 'bool', 'int'], '01' => ['BackedEnum'], -2 => ['float', 'string']] !== processorTypes($provided, $allowed)
        || [['int'], ['array']] !== processorTypes(['int', 'array'], $allowed)
        || [] !== processorTypes([], $allowed)
        || null !== processorTypes(null, $allowed) || null !== processorTypes([], [])
    ) {
        throw new \LogicException('Invalid type map or helper arguments.');
    }
    $ref = 'bool';
    foreach ([['bool', 'int|'], ['unrecognized'], ['bool', null], [new \stdClass()], [&$ref], ["bool\0"], ['array||bool']] as $invalid) {
        if (null !== processorTypes($invalid, $allowed)) {
            throw new \LogicException('Invalid processor declaration accepted.');
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $builder = new ContainerBuilder();
    $builder->register('processor', ProcessorWithTypes::class)->addTag('container.env_var_processor');
    $type = $i % 2 ? 'bool' : 'float';
    ProcessorWithTypes::$declarations = ['first' => 'int', 'json' => 'array|'.$type, 'item.'.$i => $type];
    $pass->process($builder);
    $types = $builder->getParameterBag()->getProvidedTypes();
    if (['array', $type] !== $types['json'] || [$type] !== $types['item.'.$i] || ['string'] !== $types['base64']) {
        throw new \LogicException('Stale or missing processor types.');
    }
    $root = \WeakReference::create($builder);
    unset($builder);
    if ($root->get()) {
        throw new \LogicException('Processor registration retained the builder.');
    }
}
if ($native && true !== ((new \ReflectionMethod($pass, 'process'))->getStaticVariables()['enabled'] ?? null)) {
    throw new \LogicException('Missing native selection for processor types.');
}
echo "Processor types completed 4096 iterations.\n";
