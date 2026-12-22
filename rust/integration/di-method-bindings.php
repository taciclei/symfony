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

use function implode as globalImplode;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected method call backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$method = new \ReflectionMethod($dumper, 'addServiceMethodCalls');
$first = $method->getClosure($dumper);
$definition = (new Definition())->setPublic(true)->addMethodCall('copy', [1, 2], true);
$expected = "        \$container->services['page'] = \$instance = \$instance->copy(1, 2);\n";
if ($expected !== $first($definition, 'instance', 'page')) {
    throw new \LogicException('Unexpected initial method call.');
}

// Only the first closure has resolved the unqualified function at this point.
if (!\function_exists(__NAMESPACE__.'\implode')) {
    function implode(string $separator, array $values): string
    {
        return globalImplode($separator.' ', $values);
    }
}

$fresh = $method->getClosure($dumper);
$overridden = str_replace('1, 2', '1,  2', $expected);
for ($i = 0; $i < 3; ++$i) {
    if ($first($definition, 'instance', 'page') !== $expected
        || $fresh($definition, 'instance', 'page') !== $overridden
        || $method->invoke($dumper, $definition, 'instance', 'page') !== $overridden
        || "        \$item = \$item->copy(1,  2);\n" !== $fresh($definition, 'item', null)
    ) {
        throw new \LogicException('Method bindings leaked between closures.');
    }
}
