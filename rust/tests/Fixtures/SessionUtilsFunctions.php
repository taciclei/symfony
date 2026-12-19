<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session;

function session_utils_record(string $name, array $arguments): void
{
    $state = &$GLOBALS['session_utils_boundary'];
    $state['calls'][] = [$name, $arguments];
    foreach (debug_backtrace() as $frame) {
        if ('symfony_rust_session_cookie' === $frame['function']) {
            $state['native'] = true;
            $state['masked'] = 1 === \count($frame['args']) && $frame['args'][0] instanceof \SensitiveParameterValue;
        }
        if ('popSessionCookie' === $frame['function']) {
            $state['public_masked'] = $frame['args'][1] instanceof \SensitiveParameterValue;
        }
    }
}

function headers_list()
{
    if (!isset($GLOBALS['session_utils_boundary'])) {
        return ('headers_list')();
    }
    session_utils_record('list', \func_get_args());
    $state = &$GLOBALS['session_utils_boundary'];
    if (isset($state['list_hook'])) {
        ($state['list_hook'])();
    }

    return $state['headers'];
}

function header_remove($name = null)
{
    if (!isset($GLOBALS['session_utils_boundary'])) {
        return ('header_remove')($name);
    }
    session_utils_record('remove', \func_get_args());
    $state = &$GLOBALS['session_utils_boundary'];
    if (isset($state['remove_hook'])) {
        return ($state['remove_hook'])($name);
    }
}

function header($header, $replace = true, $code = 0)
{
    if (!isset($GLOBALS['session_utils_boundary'])) {
        return ('header')($header, $replace, $code);
    }
    session_utils_record('header', \func_get_args());
    $state = &$GLOBALS['session_utils_boundary'];
    if (isset($state['header_hook'])) {
        return ($state['header_hook'])($header, $replace);
    }
}
