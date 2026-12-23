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

use function implode as joinStrings;
use function str_starts_with as startsWith;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

function installReceiverHooks(): void
{
    function str_starts_with(string $text, string $needle): bool
    {
        if ('new \App\Shop()' === $text) {
            $GLOBALS['calls'][] = $needle;
        }

        return startsWith($text, $needle);
    }

    function implode(string $glue, array $parts): string
    {
        if (['17'] === $parts) {
            $GLOBALS['calls'][] = 'join';
        }

        return joinStrings($glue, $parts);
    }
}

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected receiver backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
(new \ReflectionProperty($dumper, 'definitionVariables'))->setValue($dumper, new \SplObjectStorage());
$emit = (new \ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
$factory = (new Definition())->setFactory([new Definition('App\Shop'), 'read']);
$early = 'early' === $argv[2];
if (!$early) {
    $emit($factory);
}
installReceiverHooks();
for ($i = 0; $i < 64; ++$i) {
    $GLOBALS['calls'] = [];
    $code = $emit($factory->setArguments([17]));
    if ('(new \App\Shop())->read(17)' !== $code || ($early ? ["'", 'new ', 'join'] : ['join']) !== $GLOBALS['calls']) {
        throw new \LogicException('A receiver hook lost its original call site.');
    }
}
