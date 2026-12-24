<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_factory_entries as factoryEntries;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $phase] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_factory_entries')) {
    throw new \LogicException('Unexpected factory backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
foreach (['asFiles' => true, 'inlineFactories' => false, 'hotPathTag' => 'fast', 'usedMethodNames' => [], 'serviceIdToMethodNameMap' => []] as $name => $value) {
    (new \ReflectionProperty($dumper, $name))->setValue($dumper, $value);
}
$definitions = new \ReflectionProperty($dumper, 'sortedDefinitions');
$render = static function (array $map, bool $files = false) use ($definitions, $dumper): string {
    $definitions->setValue($dumper, $map);

    return (new \ReflectionMethod($dumper, $files ? 'addFileMap' : 'addMethodMap'))->invoke($dumper);
};
$hot = (new Definition())->setPublic(true)->addTag('fast');
$cold = (new Definition())->setPublic(true);
if ('ordinary' === $phase) {
    $calls = 0;
    $class = new \ReflectionClass(Definition::class);
    $lazy = $class->newLazyGhost(static function (Definition $service) use (&$calls): void {
        ++$calls;
        $service->setPublic(true);
    });
    $map = ['first' => $cold, 'last' => $lazy];
    if ($native) {
        $rows = ['page' => $hot, 'App\\Page' => $cold, 'old' => (clone $hot)->setDeprecated('app', '1', '')];
        $used = ['getpageservice' => true];
        $name = "            'page' => 'getPage2Service',\n";
        $batch = factoryEntries($rows, [], $used, 'fast', 1);
        if (!\is_array($batch) || $name !== $batch[0] || ['page' => 'getPage2Service'] !== $batch[2]
            || $used + ['getpage2service' => true] !== $batch[3] || 1 !== \count($used)
            || $name !== factoryEntries($rows, $batch[2], $batch[3], 'fast', 1)
        ) {
            throw new \LogicException('Unexpected method reservations.');
        }
        $files = factoryEntries($rows, $batch[2], $batch[3], 'fast', 2);
        if (!\is_array($files) || "            'App\\\\Page' => 'getPage3Service',\n            'old' => 'getOldService',\n" !== $files[0]) {
            throw new \LogicException('Unexpected file reservations.');
        }
        $custom = new class extends Definition {
            public function isSynthetic(): bool
            {
                throw new \LogicException('Unexpected application callback.');
            }
        };
        foreach ([$map, ['first' => $hot, 'last' => $custom], [$hot], ["a\nb" => $hot], ['a' => false]] as $unsupported) {
            if (null !== factoryEntries($unsupported, [], [], 'fast', 0)) {
                throw new \LogicException('Expected PHP factory selection.');
            }
        }
        preg_match('//u', "\xff");
        if (null !== factoryEntries($rows, [], [], 'fast', 0) || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
            throw new \LogicException('Lost PCRE error.');
        }
        preg_match('//', '');
    }
    if ($calls || !$class->isUninitializedLazyObject($lazy)
        || !str_contains($render($map, true), "'last' => 'getLastService'") || 1 !== $calls
    ) {
        throw new \LogicException('Unexpected lazy initialization.');
    }
    $slot = null;
    $reserved = ['getbookservice' => &$slot];
    (new \ReflectionProperty($dumper, 'usedMethodNames'))->setValue($dumper, $reserved);
    if (($native && null !== factoryEntries(['book' => $hot], [], $reserved, 'fast', 0))
        || !str_contains($render(['book' => $hot]), "'book' => 'getBookService'") || true !== $slot
    ) {
        throw new \LogicException('A name reservation must update the reference.');
    }

    return;
}

if ('late' === $phase) {
    $render(['App\\One' => $hot]);
} elseif ('plain' === $phase) {
    $render(['one' => $hot]);
} elseif ('empty' === $phase) {
    $render([]);
} elseif ('hidden' === $phase) {
    $render(['App\\One' => $cold]);
}
if ($phase) {
    function substr(string $id, int $offset): string
    {
        return 'Custom';
    }

    function var_export(mixed $value, bool $return = false): string
    {
        return exportValue('override.'.$value, $return);
    }
}
$expected = match ($phase) {
    'late' => "'getTwoService'",
    'plain' => "'getCustomService'",
    default => "'override.getCustomService'",
};
if (!str_contains($render(['App\\Two' => $hot]), $expected)) {
    throw new \LogicException('Unexpected factory binding for '.$phase);
}
