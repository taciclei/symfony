<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

use function array_combine as combineArrays;
use function array_keys as keysOf;
use function array_map as mapArray;
use function preg_replace as replacePattern;

function installArrayOverrides(): void
{
    function array_combine(array $keys, array $values): array
    {
        $GLOBALS['trace'][] = 'combine';

        return combineArrays($keys, $values);
    }

    function array_keys(array $items): array
    {
        $GLOBALS['trace'][] = 'keys';

        return keysOf($items);
    }

    function array_map(callable $callback, array $items): array
    {
        $GLOBALS['trace'][] = 'map';

        return mapArray($callback, $items);
    }
}

function installPatternOverride(): void
{
    function preg_replace(string $pattern, string $replacement, string $subject): string
    {
        $GLOBALS['trace'][] = 'pattern';

        return 'custom_'.replacePattern($pattern, $replacement, $subject);
    }
}

final class ConstructorBindingProbe
{
    public array $values;

    public function __construct(...$values)
    {
        $this->values = $values;
    }
}

$late = 'late' === $argv[2];
$reference = new class extends ContainerBuilder {};
$reference->register('probe', ConstructorBindingProbe::class)->setShared(false)->setArguments(['$name' => 1]);
$builder = new ContainerBuilder();
$builder->register('probe', ConstructorBindingProbe::class)->setShared(false)->setArguments(['$name' => 1]);
if ($late) {
    $builder->get('probe');
    $builder->get('probe');
}
if ('early' === $argv[2]) {
    installArrayOverrides();
}
if ('early' !== $argv[2]) {
    installPatternOverride();
}
if ('rust' === $argv[1] && null !== symfony_rust_constructor_keys($builder, ['$name' => 1])) {
    throw new \LogicException('A local function could be bypassed.');
}
for ($i = 0; $i < 3; ++$i) {
    // With OPcache the closure may resolve preg_replace again. Compare
    // the original call in an inherited builder under the same PHP runtime.
    $trace = [];
    $referenceValues = $reference->get('probe')->values;
    $referenceTrace = $trace;
    $trace = [];
    $item = $builder->get('probe');
    $expected = match ($argv[2]) {
        'early' => ['keys', 'map', 'combine'],
        'text' => ['pattern'],
        'late' => $referenceTrace,
    };
    if ($trace !== $expected || $referenceValues !== $item->values || $late && $trace && ['pattern'] !== $trace) {
        throw new \LogicException('Unexpected callback order or argument name.');
    }
}

echo "Constructor binding checks passed ($argv[2]).\n";
