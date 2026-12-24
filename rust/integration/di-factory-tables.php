<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\FactoryTables;

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_factory_tables as factoryTables;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_factory_tables')) {
    throw new \LogicException('Unexpected factory table backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
if ($native && (null !== factoryTables($dumper) || null !== factoryTables([]))) {
    throw new \LogicException('Invalid or uninitialized dumper accepted.');
}
$dumper->dump(['inline_class_loader' => false]);
$start = new \ReflectionMethod($dumper, 'startClass');
$tables = [];
foreach (['sortedDefinitions', 'asFiles', 'inlineFactories', 'hotPathTag', 'usedMethodNames', 'serviceIdToMethodNameMap'] as $name) {
    $tables[$name] = new \ReflectionProperty($dumper, $name);
}
$definitions = $tables['sortedDefinitions'];
$names = $tables['serviceIdToMethodNameMap'];
$used = $tables['usedMethodNames'];
$aliases = new \ReflectionProperty($builder, 'aliasDefinitions');
$hot = (new Definition())->setPublic(true)->addTag('fast');
$cold = (new Definition())->setPublic(true);
$old = (clone $hot)->setDeprecated('shop', '1', '');
$external = (new Definition())->setSynthetic(true);
$tables['hotPathTag']->setValue($dumper, 'fast');
$tables['asFiles']->setValue($dumper, true);
$aliases->setValue($builder, ['Old\Item' => (new Alias('Warm\Item'))->setDeprecated('shop', '1', ''), 'active' => new Alias('Warm\Item')]);
$rows = ['service_container' => $external, 'external' => $external, 'Cold\Item' => $cold, 'Warm\Item' => $hot, 'Hidden\Item' => new Definition(), 'Deprecated\Item' => $old];
$definitions->setValue($dumper, $rows);
$source = <<<'PHP'
            $this->syntheticIds = [
                'external' => true,
            ];
            $this->methodMap = [
                'Warm\\Item' => 'getItem2Service',
                'Old\\Item' => 'getItem3Service',
            ];
            $this->fileMap = [
                'Cold\\Item' => 'getItem4Service',
                'Deprecated\\Item' => 'getItem5Service',
            ];

    PHP;
$expected = ['Warm\Item' => 'getItem2Service', 'Old\Item' => 'getItem3Service', 'Cold\Item' => 'getItem4Service', 'Deprecated\Item' => 'getItem5Service'];
$reserved = ['getitemservice' => true];
$used->setValue($dumper, $reserved);
$names->setValue($dumper, []);

if ($native) {
    $batch = factoryTables($dumper);
    if (!\is_array($batch) || $source !== $batch[0] || $expected !== $batch[2]
        || [] !== $names->getValue($dumper) || $reserved !== $used->getValue($dumper)
    ) {
        throw new \LogicException('Factory reservations escaped the batch.');
    }
}

$generated = $start->invoke($dumper, 'Shop', 'Container', false);
if (!str_contains($generated, $source) || $expected !== $names->getValue($dumper)
    || ($native && $source !== factoryTables($dumper))
) {
    throw new \LogicException('Invalid constructor tables.');
}

if ($native) {
    $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected lazy initialization.');
    });
    $names->setValue($dumper, []);
    $used->setValue($dumper, $reserved);
    foreach ([['custom' => new class extends Definition {}], ['ghost' => $lazy], [7 => $hot], ["line\nbreak" => $cold], ["null\0byte" => $hot]] as $tail) {
        $definitions->setValue($dumper, $rows + $tail);
        if (null !== factoryTables($dumper) || [] !== $names->getValue($dumper) || $reserved !== $used->getValue($dumper)) {
            throw new \LogicException('Incomplete table published.');
        }
    }
    $definitions->setValue($dumper, $rows);
    $aliases->setValue($builder, ['custom' => new class('target') extends Alias {}]);
    if (null !== factoryTables($dumper)) {
        throw new \LogicException('Custom alias bypassed.');
    }
    $aliases->setValue($builder, []);
    $slot = null;
    $used->setValue($dumper, ['getitemservice' => &$slot]);
    if (null !== factoryTables($dumper) || null !== $slot) {
        throw new \LogicException('Referenced method reservation replaced.');
    }
}
