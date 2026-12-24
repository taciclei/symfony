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

require_once __DIR__.'/NativeSessionFunctions.php';

function storage_config_record(string $name, array $arguments = []): mixed
{
    $state = &$GLOBALS['storage_config_boundary'];
    $state['calls'][] = [$name, $arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_config_storage_')) {
            $state['native'] = true;
            $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
        }
    }

    return isset($state['hooks'][$name]) ? ($state['hooks'][$name])(...$arguments) : ($state[$name] ?? null);
}

function session_register_shutdown()
{
    return isset($GLOBALS['storage_config_boundary']) ? storage_config_record('shutdown') : ('session_register_shutdown')();
}

function session_set_save_handler($handler, $registerShutdown = true)
{
    return isset($GLOBALS['storage_config_boundary']) ? storage_config_record('register', [$handler, $registerShutdown]) : ('session_set_save_handler')($handler, $registerShutdown);
}

function array_flip($values)
{
    if (!isset($GLOBALS['storage_config_boundary'])) {
        return ('array_flip')($values);
    }
    storage_config_record('flip', [$values]);

    return isset($GLOBALS['storage_config_boundary']['flip']) ? ($GLOBALS['storage_config_boundary']['flip'])($values) : ('array_flip')($values);
}
