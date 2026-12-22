<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\RelativePaths;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_directory_plan as directoryPlan;
use function symfony_rust_relative_path as relativePath;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_directory_plan') || $native !== \function_exists('symfony_rust_relative_path')) {
    throw new \LogicException('Unexpected relative path backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$pattern = '#(^|file://|[:;, \|\r\n])/srv(/shop(/cache)?)?#';
(new \ReflectionProperty($dumper, 'targetDirRegex'))->setValue($dumper, $pattern);
(new \ReflectionProperty($dumper, 'targetDirMaxMatches'))->setValue($dumper, 2);
$export = (new \ReflectionMethod($dumper, 'export'))->getClosure($dumper);
$export('prime');
$uri = 'file:///srv/shop/cache/item.php';
$expected = "('file://'.__DIR__.'/item.php')";
$posix = $native && '\\' !== \DIRECTORY_SEPARATOR;
if ($native && !$posix && null !== directoryPlan($pattern, 2)) {
    throw new \LogicException('Unexpected directory plan on Windows.');
}
if ($posix && ([$pattern, '/srv', '/shop', '/cache'] !== directoryPlan($pattern, 2)
    || null !== directoryPlan($pattern, 1)
    || null !== directoryPlan('#^/srv#', 0)
    || null !== directoryPlan([], 2)
    || null !== relativePath($dumper, $uri, 0)
    || false !== relativePath($dumper, 'unseen', 0)
    || '__DIR__' !== relativePath($dumper, '/srv/shop/cache', 0)
    || '\dirname(__DIR__, 2)' !== relativePath($dumper, '/srv', 0)
)) {
    throw new \LogicException('Unexpected relative directory or cache miss.');
}

for ($i = 0; $i < 4; ++$i) {
    if ($expected !== $export($uri) || '__DIR__' !== $export('/srv/shop/cache') || "'prime'" !== $export('prime')) {
        throw new \LogicException('Unexpected relative expression.');
    }
}

if ($posix && (3 !== relativePath($dumper, $uri, 0)
    || 2 !== relativePath($dumper, $uri, 1)
    || 1 !== relativePath($dumper, $uri, 2)
    || $expected !== relativePath($dumper, $uri, 3)
    || "'prime'" !== relativePath($dumper, 'prime', 0)
    || null !== relativePath($builder, $uri, 3)
    || null !== relativePath($dumper, [], 3)
    || null !== relativePath($dumper, $uri, false)
)) {
    throw new \LogicException('Unexpected relative path binding.');
}

$dumper->dump();
if ($native && null !== relativePath($dumper, $uri, 3)) {
    throw new \LogicException('Unexpected directory plan after reset.');
}
