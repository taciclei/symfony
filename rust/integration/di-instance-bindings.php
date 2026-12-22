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

use function implode as joinValues;
use function symfony_rust_instance_binding as instanceBinding;
use function symfony_rust_instance_expression as instanceExpression;
use function symfony_rust_instance_statement as instanceStatement;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_instance_binding')) {
    throw new \LogicException('Unexpected instance binding backend.');
}

function installJoin(): void
{
    function implode(string $glue, array $parts): string
    {
        ++$GLOBALS['joins'];

        return joinValues($glue, $parts);
    }
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump();
$emit = (fn (Definition $service, string $prefix) => $this->addNewInstance($service, $prefix))->bindTo($dumper, $dumper);
$page = new Definition('Shop\Page');
$target = ['Shop\Store', 'load'];
$factory = (new Definition())->setFactory($target);
$prefix = 'return (';
$GLOBALS['joins'] = 0;
$phase = $argv[2] ?? 'plain';
if ('early' === $phase) {
    installJoin();
}
if ("return (new \\Shop\\Page());\n" !== $emit($page, $prefix) || '\Shop\Store::load()' !== $emit($factory, '')) {
    throw new \LogicException('Unexpected initial expression.');
}

if ($native) {
    $bound = instanceBinding($dumper, 'Shop\Page', $prefix);
    if ('early' === $phase) {
        if (null !== $bound) {
            throw new \LogicException('A custom join must keep control.');
        }
    } else {
        $state = (new \ReflectionMethod($dumper, 'addNewInstance'))->getStaticVariables();
        if (!\is_int($bound) || $bound !== ($state['statementBound'] & $bound)
            || "return (new \\Shop\\Page());\n" !== instanceStatement($dumper, $page, $prefix, $bound)
            || true !== instanceExpression($dumper, 'Shop\Page', null)
            || null !== instanceBinding($dumper, 'NotExported', '')
            || null !== instanceBinding($dumper, ['Shop\Store', 'bad-name'], '')
            || null !== instanceBinding($dumper, $target, ')')
            || null !== instanceBinding($dumper, $target, [])
            || null !== instanceBinding($dumper, new \stdClass(), '')
            || null !== instanceBinding(new \stdClass(), $target, '')
        ) {
            throw new \LogicException('Unexpected constructor binding.');
        }
    }
}

$factory->setArguments([7]);
if ('\Shop\Store::load(7)' !== $emit($factory, '')) {
    throw new \LogicException('Unexpected first argument.');
}
if ('late' === $phase) {
    installJoin();
}
for ($i = 0; $i < 3; ++$i) {
    if ("return (new \\Shop\\Page());\n" !== $emit($page, $prefix) || '\Shop\Store::load(7)' !== $emit($factory, '')) {
        throw new \LogicException('Unexpected repeated expression.');
    }
}
if ($native && 'plain' === $phase) {
    $sites = instanceBinding($dumper, $target, '');
    $state = (new \ReflectionMethod($dumper, 'addNewInstance'))->getStaticVariables();
    if (!\is_int($sites) || $sites !== ($state['statementBound'] & $sites)
        || !\is_int(instanceStatement($dumper, $factory, '', $sites))
        || '\Shop\Store::load(7)' !== instanceStatement($dumper, $factory, '', $state['statementBound'])
    ) {
        throw new \LogicException('Unexpected factory binding.');
    }
}
$expected = 'early' === $phase ? 8 : 0;
if ($expected !== $GLOBALS['joins']) {
    throw new \LogicException('Unexpected join count '.$GLOBALS['joins']);
}
