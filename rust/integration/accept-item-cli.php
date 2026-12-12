<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

function array_shift(array &$parts): mixed
{
    $GLOBALS['calls'][] = 'shift';
    $GLOBALS['observed'] = \in_array('symfony_rust_accept_item_parse', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
    $part = ('array_shift')($parts);
    if ('shift-failure' === $GLOBALS['mode']) {
        throw new \RuntimeException('Shift failed.');
    }
    if ('combine-failure' === $GLOBALS['mode']) {
        $parts = [[[]]];
    }
    if ('create-failure' === $GLOBALS['mode']) {
        return [[]];
    }

    return $part;
}

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$mode = $argv[1];
$calls = [];
$observed = false;
$result = $error = null;
try {
    if (str_starts_with($mode, 'attribute-')) {
        $item = new AcceptHeaderItem('value');
        $previous = new class {
            public function __destruct()
            {
                $GLOBALS['calls'][] = 'release';
                $GLOBALS['observed'] = \in_array('symfony_rust_accept_item_attribute', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
                if ('attribute-failure' === $GLOBALS['mode']) {
                    throw new \RuntimeException('Attribute release failed.');
                }
            }
        };
        (new \ReflectionProperty(AcceptHeaderItem::class, 'attributes'))->setValue($item, ['x' => $previous]);
        unset($previous);
        try {
            $item->setAttribute('x', 'new');
        } finally {
            $result = $item->getAttributes();
        }
    } else {
        $item = AcceptHeaderItem::fromString('empty' === $mode ? null : 'text/plain;Q=0.2; q=0.75; flag;name="a b"');
        $result = [$item->getValue(), $item->getQuality(), $item->getAttributes(), (string) $item];
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'calls' => $calls, 'result' => $result, 'error' => $error], \JSON_THROW_ON_ERROR);
