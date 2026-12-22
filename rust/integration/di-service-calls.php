<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceCalls;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_service_call as serviceCall;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode] = $argv;
$native = 'rust' === $mode;
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_call')) {
    throw new \LogicException('Unexpected service call backend.');
}

$builder = new ContainerBuilder();
$catalog = $builder->register('catalog', \stdClass::class)->setPublic(true);
$builder->register('main', \stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->register('page', \stdClass::class)->setPublic(true)->setProperty('value', 1);
$builder->compile();
$builder->setAlias('shop', 'catalog');
$builder->setAlias('view', 'page');
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$emit = (new \ReflectionMethod($dumper, 'getServiceCall'))->getClosure($dumper);

$custom = new class('view') extends Reference {
    public int $calls = 0;

    public function getInvalidBehavior(): int
    {
        ++$this->calls;

        return 4;
    }
};
if ($native) {
    $lazy = (new \ReflectionClass(Reference::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected lazy initialization.');
    });
    if (true !== serviceCall($dumper, 'service_container', null)
        || $catalog !== serviceCall($dumper, 'catalog', null)
        || ['catalog', $catalog] !== serviceCall($dumper, 'shop', null)
        || null !== serviceCall($dumper, 'page', $custom)
        || null !== serviceCall($dumper, 'page', $lazy)
        || null !== serviceCall($dumper, "line\nbreak", null)
        || null !== serviceCall($dumper, "nul\0byte", null)
    ) {
        throw new \LogicException('Unexpected service resolution.');
    }
    foreach (['main', 'missing', 'view'] as $target) {
        foreach ([null, new Reference($target, 2), new Reference($target, 4)] as $reference) {
            if ($emit($target, $reference) !== serviceCall($dumper, $target, $reference)) {
                throw new \LogicException('Expected a native expression for '.$target);
            }
        }
    }
}

$files = new \ReflectionProperty($dumper, 'asFiles');
$reference = new Reference('view');
for ($i = 0; $i < 512; ++$i) {
    $files->setValue($dumper, (bool) ($i % 2));
    $expression = match ($i % 4) {
        0 => 'null',
        1, 3 => "\$container->load('getPageService')",
        2 => 'self::getPageService($container)',
    };
    $arg = $i % 4 ? $reference : $custom;
    $expected = "(\$container->services['page'] ?? $expression)";
    if ($expected !== $emit('view', $arg) || ($native && $arg === $reference && $expected !== serviceCall($dumper, 'view', $arg))) {
        throw new \LogicException('Service call changed across cache layouts.');
    }
}
if (128 !== $custom->calls) {
    throw new \LogicException('Unexpected number of user callbacks.');
}
