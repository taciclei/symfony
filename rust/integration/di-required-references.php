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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_required_references as requiredReferences;
use function symfony_rust_service_alternatives as serviceAlternatives;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installDiagnosticFunctions(): void
{
    function levenshtein(string $id, string $name): int
    {
        ++$GLOBALS['distances'];

        return 'chosen' === $name ? 0 : 100;
    }

    function str_contains(string $name, string $id): bool
    {
        ++$GLOBALS['contains'];

        return 'special' === $name;
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_required_references') || $native !== \function_exists('symfony_rust_service_alternatives')) {
    throw new \LogicException('Unexpected reference backend.');
}

$distances = $contains = 0;
$pass = new CheckExceptionOnInvalidReferenceBehaviorPass();
for ($i = 0; $i < 128; ++$i) {
    if (('early' === $argv[2] && 0 === $i) || ('late' === $argv[2] && 64 === $i)) {
        installDiagnosticFunctions();
    }
    $builder = new ContainerBuilder();
    foreach (['different', 'chosen', 'special', '.target', 'targat', 'target.service'] as $name) {
        $builder->register($name);
    }
    $builder->register('consumer')->addArgument(new Reference('target'));
    try {
        $pass->process($builder);
        throw new \LogicException('Unexpected required reference success.');
    } catch (ServiceNotFoundException $e) {
        $expected = 'early' === $argv[2] ? ['chosen', 'special'] : ['targat', 'target.service'];
        if ($expected !== $e->getAlternatives() || 'consumer' !== $e->getSourceId()) {
            throw new \LogicException('Unexpected service alternatives.');
        }
    }
    $builder->setAlias('target', 'special');
    $pass->process($builder);
}
if (('early' === $argv[2] ? [768, 640] : [0, 0]) !== [$distances, $contains]) {
    throw new \LogicException('Unexpected diagnostic callbacks.');
}
if (!$native) {
    return;
}

$builder->register('-4');
$builder->register('hidden')->addTag('container.excluded')->addArgument(new Reference('absent'));
if (-4 !== requiredReferences($builder, $builder->getDefinitions())
    || true !== requiredReferences($builder, $builder->getDefinition('consumer'))
    || true !== requiredReferences($builder, new Definition(null, [new Reference('absent', 3)]))
    || null !== requiredReferences($builder, new Definition(null, [new Reference('absent', 0)]))
    || null !== requiredReferences($builder, new Definition(null, [new Reference('absent')]))
    || null !== requiredReferences(new class extends ContainerBuilder {}, [])
    || null !== requiredReferences(null, [])
    || null !== requiredReferences($builder, false)
) {
    throw new \LogicException('Unexpected required reference check.');
}
if ('plain' === $argv[2]) {
    $ids = [0 => 'a', 7 => 'a..', 'key' => 'a.b', 12 => '.a.b', 13 => 'a..'];
    if (['a..', 'a.b', 'a..'] !== serviceAlternatives('a.b', 'other', $ids)
        || null !== serviceAlternatives('a.b', 'other', ['ok', 5])
        || null !== serviceAlternatives(null, 'other', [])
    ) {
        throw new \LogicException('Unexpected matching IDs.');
    }
}
