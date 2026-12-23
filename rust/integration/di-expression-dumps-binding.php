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

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

use function str_starts_with as startsWith;
use function var_export as exportValue;

function var_export(mixed $value, bool $return = false): ?string
{
    if (23 === $value) {
        $GLOBALS['reads'][] = $value;
    }

    return exportValue($value, $return);
}

function str_starts_with(string $haystack, string $needle): bool
{
    if ('@=args.count()' === $haystack && '@=' === $needle) {
        $GLOBALS['reads'][] = 'factory';
        $GLOBALS['factory']->setArguments([23, 42]);
    }

    return startsWith($haystack, $needle);
}

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected expression backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$emit = \Closure::bind(static fn ($definition) => $dumper->addNewInstance($definition), null, PhpDumper::class);
$factory = (new Definition('int'))->setFactory('@=args.count()');
for ($i = 0; $i < 64; ++$i) {
    $GLOBALS['reads'] = [];
    $code = $emit($factory->setArguments([23]));
    if ([23, 'factory', 23] !== $GLOBALS['reads'] || !str_contains($code, '1 => [42]')) {
        throw new \LogicException('A namespace callback lost an argument read.');
    }
}

echo "Expression binding checks passed.\n";
