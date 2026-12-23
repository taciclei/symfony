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
use function symfony_rust_private_ids as privateIds;

require dirname(__DIR__, 2).'/vendor/autoload.php';

foreach (['symfony_rust_finalize_ids', 'symfony_rust_private_ids'] as $name) {
    if (('rust' === $argv[1]) !== function_exists($name)) {
        throw new LogicException('Unexpected private service backend.');
    }
}
if ('rust' !== $argv[1]) {
    return;
}

$private = new Definition();
$public = (new Definition())->setPublic(true);
$alias = new Alias('target');
$defs = ['first' => $private, 'present' => $private, 'target' => $public, "a\xff\0b" => $private];
$aliases = ['target' => $alias, -7 => $alias, 'tail' => $alias];
$final = 'symfony_rust_finalize_ids';
$dump = 'symfony_rust_private_ids';
$flags = [41 => true];
unset($flags[41]);
for ($i = 0; $i < 4096; ++$i) {
    $original = $i % 2 ? $flags : ['present' => false, 'earlier' => true];
    $expected = $original;
    foreach (['first', 'present', "a\xff\0b"] as $id) {
        $expected[$id] = true;
    }
    $expected[] = false;
    $ids = $i % 4 < 2 ? privateIds($original, $defs) : $dump($original, $defs);
    if (null === $ids) {
        throw new LogicException('The dumper declined ordinary private services.');
    }
    $ids[] = false;
    if ($ids !== $expected) {
        throw new LogicException('Dumper flags changed order or the next free index.');
    }
    array_pop($expected);
    $expected[-7] = true;
    $expected['tail'] = true;
    $result = $i % 4 < 2 ? finalizeIds($original, $defs, $aliases) : $final($original, $defs, $aliases);
    if ([$expected, $alias] !== $result || ($i % 2 ? [] : ['present' => false, 'earlier' => true]) !== $original) {
        throw new LogicException('Compilation changed the source or the service union.');
    }
}
$flag = false;
foreach ([['present' => &$flag], ['present' => new stdClass()], ['present' => 0]] as $source) {
    if (null !== privateIds($source, $defs) || null !== finalizeIds($source, $defs, $aliases) || $flag || isset($source['first'])) {
        throw new LogicException('A rejected write must leave both maps intact.');
    }
}
