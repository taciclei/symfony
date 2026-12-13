<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage;

function native_session_record(string $name, array $arguments = []): mixed
{
    $state = &$GLOBALS['native_session_boundary'];
    $state['calls'][] = [$name, $arguments];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_storage_')) {
            $state['native'] = true;
        }
    }

    return isset($state['hooks'][$name]) ? ($state['hooks'][$name])(...$arguments) : ($state[$name] ?? null);
}

function session_status()
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('status') : ('session_status')();
}

function headers_sent(&$file = null, &$line = null)
{
    if (!isset($GLOBALS['native_session_boundary'])) {
        return ('headers_sent')($file, $line);
    }
    $file = 'output.php';
    $line = 42;

    return native_session_record('headers', [\func_num_args()]);
}

function filter_var($value, $filter)
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('cookies', [$value, $filter]) : ('filter_var')($value, $filter);
}

function session_name()
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('name') : ('session_name')();
}

function preg_match($pattern, $subject)
{
    if (!isset($GLOBALS['native_session_boundary'])) {
        return ('preg_match')($pattern, $subject);
    }
    native_session_record('match', [$pattern, $subject]);

    return \array_key_exists('match', $GLOBALS['native_session_boundary']) ? $GLOBALS['native_session_boundary']['match'] : ('preg_match')($pattern, $subject);
}

function session_create_id()
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('create') : ('session_create_id')();
}

function session_id($id)
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('id', [$id]) : ('session_id')($id);
}

function session_start()
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('start') : ('session_start')();
}

function session_regenerate_id($destroy)
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('regenerate', [$destroy]) : ('session_regenerate_id')($destroy);
}

function ini_set($name, $value)
{
    return isset($GLOBALS['native_session_boundary']) ? native_session_record('ini', [$name, $value]) : ('ini_set')($name, $value);
}
