<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_locator_dump')) {
    throw new LogicException('Unexpected locator dump support.');
}

$render = Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
$state = Closure::bind(static fn ($dumper) => [$dumper->locatedIds, $dumper->exportedVariables], null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->register('leaf', stdClass::class)->setPublic(true);
$builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false]);
$typed = new TypedReference('leaf', 'App\Item');
$optional = new Reference('fresh', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
$warm = new ServiceLocatorArgument(['key' => $typed, $optional, 7 => 'literal']);
$first = $render($dumper, $warm);
if ($native && $first !== symfony_rust_locator_dump($dumper, $warm, 7)) {
    throw new LogicException('The standard locator must use the native renderer.');
}

if ('roots' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $values = ['item' => $typed, 9 => false, 'skip' => $optional, $i - 4100 => $i, 'value' => 'literal'];
        unset($values[9]);
        $arg = new ServiceLocatorArgument($values);
        $code = $render($dumper, $arg);
        if (!str_contains($code, "'item' => ['services', 'leaf', 'getLeafService', false],")
            || !str_contains($code, "'skip' => [false, 'fresh', NULL, false],")
            || !str_contains($code, ($i - 4100).' => ['.$i.'],')
            || !str_contains($code, "'item' => 'App\\\\Item',")
            || $native && $code !== symfony_rust_locator_dump($dumper, $arg, 7)
        ) {
            throw new LogicException('The service and type maps diverged.');
        }
    }
} elseif ('live' === $phase) {
    $custom = new class('leaf', 'ignored') extends TypedReference {
        public int $calls = 0;

        public function getType(): string
        {
            return 'Type'.++$this->calls;
        }
    };
    for ($i = 1; $i <= 4096; ++$i) {
        $arg = new ServiceLocatorArgument(['pending' => $typed, 'custom' => $custom]);
        $before = $state($dumper);
        if ($native && (null !== symfony_rust_locator_dump($dumper, $arg, 7) || $before !== $state($dumper))) {
            throw new LogicException('An unsupported row committed partial writes.');
        }
        $code = $render($dumper, $arg);
        if ($custom->calls !== $i || !str_contains($code, "'custom' => 'Type".$i."',") || $first !== $render($dumper, $warm)) {
            throw new LogicException('Custom type getter called out of order.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $key = 'entry'.$i;
        $ref = new TypedReference('leaf', 'Item'.$i);
        $weak = WeakReference::create($ref);
        $arg = new ServiceLocatorArgument([$key => $ref]);
        $batch = $native ? symfony_rust_locator_dump($dumper, $arg, 7) : null;
        $code = $render($dumper, $arg);
        unset($arg, $ref);
        if ($weak->get() || !str_contains($code, "'$key' => 'Item$i',")
            || $native && [$code, [], [$key => "'$key'", 'Item'.$i => "'Item$i'"]] !== $batch
        ) {
            throw new LogicException('Unexpected cache delta or retained reference.');
        }
    }
} else {
    throw new LogicException('Unknown locator dump phase.');
}

echo 'Locator dump checks passed ('.$phase.").\n";
