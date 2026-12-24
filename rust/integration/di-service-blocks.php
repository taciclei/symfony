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
use Symfony\Component\DependencyInjection\Reference;

use function explode as globalExplode;
use function symfony_rust_service_block as serviceBlock;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_block')) {
    throw new \LogicException('Unexpected block backend.');
}

$code = str_repeat("a\n0\n\n\xFF\0\n", 128);
$body = str_repeat("    a\n0\n\n    \xFF\0\n", 128);
if ($native && (false !== serviceBlock($code, false)
    || $body !== serviceBlock($code, true)
    || null !== serviceBlock([], true)
    || null !== serviceBlock($code, 1)
    || null !== serviceBlock(str_repeat('a', 1048573), true)
)) {
    throw new \LogicException('Unexpected native block.');
}

$builder = new ContainerBuilder();
$builder->register('page', \stdClass::class)->setPublic(true)->setSynthetic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$method = new \ReflectionMethod($dumper, 'wrapServiceConditionals');
$args = [new Reference('page', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)];
$first = $method->getClosure($dumper);
$expected = "        if (isset(\$container->services['page'])) {\n".$body."        }\n";
if ($expected !== $first($args, $code)) {
    throw new \LogicException('Incorrect initial block.');
}

// A new closure resolves this override independently of the previous one.
if (!\function_exists(__NAMESPACE__.'\explode')) {
    function explode(string $separator, string $value): array
    {
        return globalExplode($separator, 'prefix-'.$value);
    }
}

$fresh = $method->getClosure($dumper);
$overridden = str_replace($body, '    prefix-'.substr($body, 4), $expected);
for ($i = 0; $i < 3; ++$i) {
    if ($expected !== $first($args, $code)
        || $overridden !== $fresh($args, $code)
        || $overridden !== $method->invoke($dumper, $args, $code)
    ) {
        throw new \LogicException('Block bindings leaked between closures.');
    }
}
