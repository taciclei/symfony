<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Proxy;

function storage_proxy_record(string $name, array $arguments = []): mixed
{
    $state = &$GLOBALS['storage_proxy_boundary'];
    $state['calls'][] = [$name, $arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_handler_proxy_')) {
            $state['native'] = true;
            $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
        }
    }

    return isset($state['hooks'][$name]) ? ($state['hooks'][$name])(...$arguments) : ($state[$name] ?? null);
}
function session_status()
{
    return isset($GLOBALS['storage_proxy_boundary']) ? storage_proxy_record('status') : ('session_status')();
}
function session_id($id = null)
{
    return isset($GLOBALS['storage_proxy_boundary']) ? storage_proxy_record('id', \func_num_args() ? [$id] : []) : ('session_id')(...\func_get_args());
}
function session_name($name = null)
{
    return isset($GLOBALS['storage_proxy_boundary']) ? storage_proxy_record('name', \func_num_args() ? [$name] : []) : ('session_name')(...\func_get_args());
}
function session_create_id()
{
    return isset($GLOBALS['storage_proxy_boundary']) ? storage_proxy_record('create') : ('session_create_id')();
}
function ini_get($name)
{
    if (isset($GLOBALS['storage_proxy_boundary'])) {
        throw new \RuntimeException('Namespace INI lookup must not be used.');
    }

    return ('ini_get')($name);
}
