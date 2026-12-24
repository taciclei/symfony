<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher\Dumper;

use Symfony\Component\Routing\Route;

use function str_replace as replace;
use function substr_replace as replacePart;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_cache_export')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$calls = [];
match ($phase) {
    'scalar' => CompiledUrlMatcherDumper::export('first'),
    'array' => CompiledUrlMatcherDumper::export([null, []]),
    'mixed' => CompiledUrlMatcherDumper::export(['key' => 42]),
    default => null,
};

if ('builtin' !== $phase) {
    function var_export($value, $return = false)
    {
        $GLOBALS['calls'][] = ['scalar', $value, $return];

        return exportValue($value, $return);
    }

    function str_replace($search, $replace, $subject)
    {
        $GLOBALS['calls'][] = ['replace', $search, $replace, $subject];

        return replace($search, $replace, $subject);
    }

    function substr_replace($string, $replacement, $offset)
    {
        $GLOBALS['calls'][] = ['part', $string, $replacement, $offset];

        return replacePart($string, $replacement, $offset);
    }
}

for ($i = 0; $i < 3; ++$i) {
    foreach (['text', true, -2, [], [null, []], ['key' => "a\0b\nc", 2 => ['a', 'b']], ['float' => 1.5]] as $value) {
        $calls[] = CompiledUrlMatcherDumper::export($value);
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    $text = 'abc';
    if (1 !== symfony_rust_route_cache_export(false, 0)
        || 2 !== symfony_rust_route_cache_export([null], 0)
        || 3 !== symfony_rust_route_cache_export(['name' => false], 0)
        || "'abc'" !== symfony_rust_route_cache_export($text, 1)
        || "['name' => false]" !== symfony_rust_route_cache_export(['name' => false], 3)
        || null !== symfony_rust_route_cache_export([&$text], 3)
        || null !== symfony_rust_route_cache_export([1.5], 3)
        || null !== symfony_rust_route_cache_export(new \stdClass(), 3)
        || null !== symfony_rust_route_cache_export(1, -1)
        || null !== symfony_rust_route_cache_export(1, 4)
        || null !== symfony_rust_route_cache_export(1, '1')) {
        throw new \LogicException('Unexpected cache export decision.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
