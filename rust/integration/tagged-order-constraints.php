<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\BeforeAfterSorter;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$names = [];
for ($i = 0; $i < 64; ++$i) {
    $names[] = 'item.'.$i;
}

foreach (['before', 'after'] as $direction) {
    $constraints = [];
    $seed = [];
    foreach ($names as $i => $name) {
        $seed[$name] = null;
        if (isset($names[$i + 1])) {
            $constraints[$name][$direction][] = $names[$i + 1];
        }
    }
    $expected = 'before' === $direction ? $names : array_reverse($names);
    $fixed = end($names);
    // Visit the free end first so the fixed priority travels one edge per pass.
    for ($round = 1; $round <= 32; ++$round) {
        $seed[$fixed] = 'before' === $direction ? $round : -$round;
        $actual = BeforeAfterSorter::sortWithPriorities($seed, $constraints);
        if (array_fill_keys($expected, $seed[$fixed]) !== $actual) {
            throw new LogicException('Incomplete priority propagation.');
        }
    }
}

echo "64 chains\n";
