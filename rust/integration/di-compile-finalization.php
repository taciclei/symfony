<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_finalize_ids as finalizeIds;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== function_exists('symfony_rust_finalize_ids')) {
    throw new LogicException('Unexpected container finalization backend.');
}

if ('rust' !== $argv[1]) {
    return;
}

$public = (new Definition())->setPublic(true);
$private = new Definition();
$alias = new Alias('target');
$traced = new class('target') extends Alias {
    public function isPrivate(): bool
    {
        throw new LogicException('Shadowed and hidden aliases must be skipped.');
    }
};
$definitions = [0 => $private, 'gap' => $public, 'target' => $public, '01' => $private, -1 => $public];
unset($definitions['gap']);
$aliases = ['target' => $traced, -1 => $traced, '.hidden' => $traced, 12 => $alias, "a\0b" => $alias, '01' => $traced];
$ids = ['earlier' => true, '01' => false];
if ([['earlier' => true, '01' => true, 0 => true, 12 => true, "a\0b" => true], $alias] !== finalizeIds($ids, $definitions, $aliases)
    || ['earlier' => true, '01' => false] !== $ids) {
    throw new LogicException('Finalized service IDs must keep union order and the last binding.');
}
if ([[0 => true, 2 => true, 3 => true], $alias] !== finalizeIds([], [$private, $public, $private], [$traced, $traced, $traced, $alias])) {
    throw new LogicException('Packed tables must preserve numeric keys.');
}

$flag = false;
$ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
    throw new LogicException('Finalization must defer initialization to PHP.');
});
foreach ([
    [$ids, $definitions, ['visible' => $traced]],
    [$ids, [$private, $ghost], []],
    [$ids, [$private, &$public], []],
    [[1 => &$flag], [$private, $private], []],
    [[1 => new stdClass()], [$private, $private], []],
    [$ids, false, []],
    [$ids, [], []],
] as $input) {
    if (null !== finalizeIds(...$input) || $flag || ['earlier' => true, '01' => false] !== $ids) {
        throw new LogicException('Unsupported entries must leave the original flags untouched.');
    }
}
