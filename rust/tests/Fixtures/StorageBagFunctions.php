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

function storage_bag_record(string $name, array $arguments = []): mixed
{
    $state = &$GLOBALS['storage_bag_boundary'];
    $state['calls'][] = [$name, $arguments];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (\in_array($frame['function'], ['symfony_rust_bag_storage_register', 'symfony_rust_bag_storage_bag', 'symfony_rust_bag_storage_clear', 'symfony_rust_bag_storage_load', 'symfony_rust_bag_storage_save', 'symfony_rust_bag_storage_restore'], true)) {
            $state['native'] = true;
        }
    }

    return isset($state['hooks'][$name]) ? ($state['hooks'][$name])(...$arguments) : null;
}

function array_merge(...$arrays)
{
    if (!isset($GLOBALS['storage_bag_boundary'])) {
        return ('array_merge')(...$arrays);
    }
    storage_bag_record('merge');

    return isset($GLOBALS['storage_bag_boundary']['merge']) ? ($GLOBALS['storage_bag_boundary']['merge'])($arrays) : ('array_merge')(...$arrays);
}

function array_keys($array)
{
    if (!isset($GLOBALS['storage_bag_boundary'])) {
        return ('array_keys')($array);
    }
    storage_bag_record('keys');

    return isset($GLOBALS['storage_bag_boundary']['keys']) ? ($GLOBALS['storage_bag_boundary']['keys'])($array) : ('array_keys')($array);
}

function session_write_close()
{
    if (!isset($GLOBALS['storage_bag_boundary'])) {
        return ('session_write_close')();
    }
    storage_bag_record('write', [$_SESSION]);

    return true;
}

function set_error_handler($handler, $levels = \E_ALL)
{
    if (isset($GLOBALS['storage_bag_boundary'])) {
        storage_bag_record('handler_set', [\func_num_args()]);
    }

    return ('set_error_handler')($handler, $levels);
}

function restore_error_handler()
{
    if (isset($GLOBALS['storage_bag_boundary'])) {
        storage_bag_record('handler_restore');
    }

    return ('restore_error_handler')();
}
