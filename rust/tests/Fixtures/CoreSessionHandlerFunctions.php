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

function core_handler_event(string $name, mixed ...$arguments): void
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return;
    }
    $state = &$GLOBALS['core_handler_boundary'];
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

function headers_sent()
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return ('headers_sent')();
    }
    core_handler_event('headers');

    return $GLOBALS['core_handler_boundary']['headers'] ?? false;
}

function header($value)
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return ('header')($value);
    }
    core_handler_event('header', $value);
}

function session_create_id()
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return ('session_create_id')();
    }
    core_handler_event('create');

    return $GLOBALS['core_handler_boundary']['generated'];
}

function get_debug_type($value)
{
    core_handler_event('type');

    return ('get_debug_type')($value);
}

function session_get_cookie_params()
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return ('session_get_cookie_params')();
    }
    core_handler_event('params');

    return ['lifetime' => 99, 'path' => '/native', 'domain' => '', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'];
}

function setcookie($name, $value, $options)
{
    if (!isset($GLOBALS['core_handler_boundary'])) {
        return ('setcookie')($name, $value, $options);
    }
    core_handler_event('cookie', $name, $value, $options);

    return false;
}
