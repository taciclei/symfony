<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

function handler_factory_event(string $name, mixed ...$arguments): void
{
    if (!isset($GLOBALS['handler_factory_boundary'])) {
        return;
    }
    $state = &$GLOBALS['handler_factory_boundary'];
    $state['events'][] = [$name, $arguments];
    foreach (debug_backtrace() as $frame) {
        if ($frame['function'] === $state['target']) {
            $state['observed'] = true;
            $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
        }
    }
    if (isset($state['hooks'][$name])) {
        $state['hooks'][$name](...$arguments);
    }
}
function substr_count($value, $needle)
{
    handler_factory_event('count', $value, $needle);

    return ('substr_count')($value, $needle);
}
function strrchr($value, $needle)
{
    handler_factory_event('tail', $value, $needle);

    return ('strrchr')($value, $needle);
}
function ltrim($value, $characters)
{
    handler_factory_event('trim', $value, $characters);

    return ('ltrim')($value, $characters);
}
function is_dir($path)
{
    handler_factory_event('directory', $path);

    return ('is_dir')($path);
}
function mkdir($path, $permissions, $recursive)
{
    handler_factory_event('mkdir', $path, $permissions, $recursive);

    return ('mkdir')($path, $permissions, $recursive);
}
function ini_set($name, $value)
{
    handler_factory_event('ini', $name, $value);

    return ('ini_set')($name, $value);
}
function str_contains($value, $needle)
{
    handler_factory_event('contains', $value, $needle);

    return ('str_contains')($value, $needle);
}
function str_starts_with($value, $prefix)
{
    handler_factory_event('prefix', $value, $prefix);

    return ('str_starts_with')($value, $prefix);
}
function substr($value, $offset, $length = null)
{
    handler_factory_event('slice', $value, $offset);

    return ('substr')($value, $offset, $length);
}
function unlink($path)
{
    handler_factory_event('unlink', $path);

    return ('unlink')($path);
}
function parse_url($url, $component = -1)
{
    handler_factory_event('url', $url);

    return ('parse_url')($url, $component);
}
function parse_str($input, &$result)
{
    handler_factory_event('query', $input);
    ('parse_str')($input, $result);
}
function array_intersect_key($left, ...$right)
{
    handler_factory_event('filter', $left);

    return ('array_intersect_key')($left, ...$right);
}
