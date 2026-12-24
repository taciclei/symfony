<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_next_resource as nextResource;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== function_exists('symfony_rust_next_resource')) {
    throw new LogicException('Unexpected resource tracking backend.');
}
if ('rust' !== $argv[1]) {
    return;
}

$eager = new Definition();
$lazy = (new Definition())->setLazy(true);
$later = new Definition();
$items = ['start' => $eager, 'gap' => $eager, -3 => $lazy, '01' => $later, 'last' => $eager];
unset($items['gap']);
if (-3 !== nextResource($items, null) || 'last' !== nextResource($items, -3) || null !== nextResource($items, 'last')) {
    throw new LogicException('Unexpected sparse traversal.');
}
$later->setLazy(true);
if ('01' !== nextResource($items, -3) || 'last' !== nextResource($items, '01')) {
    throw new LogicException('Missed a changed flag.');
}

$packed = [$eager, $lazy, $eager, $eager];
unset($packed[2]);
if (1 !== nextResource($packed, null) || 3 !== nextResource($packed, 1) || null !== nextResource($packed, 3)
    || false !== nextResource($packed, 2) || false !== nextResource($items, new stdClass())
    || false !== nextResource(null, null) || null !== nextResource([], null)) {
    throw new LogicException('Unexpected cursor or packed key.');
}
if (false !== nextResource([$lazy, $eager, $lazy, $lazy], null) || 2 !== nextResource([$lazy, $eager, $lazy, $lazy], 0)) {
    throw new LogicException('Dense calls may use foreach only before the first callback.');
}

$custom = new class extends Definition {
    public function isLazy(): bool
    {
        throw new LogicException('The scanner must not invoke PHP.');
    }
};
$ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
    throw new LogicException('Only PHP may initialize this definition.');
});
foreach ([$custom, $ghost, null, new stdClass()] as $value) {
    if (0 !== nextResource([$value, $eager], null)) {
        throw new LogicException('Expected a live PHP visit.');
    }
}
$flag = false;
$bound = new Definition();
Closure::bind(static function () use ($bound, &$flag) {
    $bound->lazy = &$flag;
}, null, Definition::class)();
$reference = $eager;
$items = ['before' => $eager, 'ref' => &$reference, 'next' => $eager, 'flag' => $bound, 'end' => $eager];
if ('ref' !== nextResource($items, null) || 'next' !== nextResource($items, 'ref') || 'flag' !== nextResource($items, 'next')) {
    throw new LogicException('Aliased slots must preserve assignments and reads.');
}
