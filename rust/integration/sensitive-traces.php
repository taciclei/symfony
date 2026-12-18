<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

if (!extension_loaded('symfony_rust') || ini_get('zend.exception_ignore_args')) {
    throw new LogicException('Trace checks require the extension and visible arguments.');
}

$input = 'sample';
$calls = [
    [static fn () => symfony_rust_stack_lookup([$input], []), [0]],
    [static fn () => symfony_rust_stack_lookup($input, 0), [0]],
    [static fn () => symfony_rust_stack_head($input), [0]],
    [static fn () => symfony_rust_stack_seed($input, $input), [0, 1]],
    [static fn () => symfony_rust_session_present($input, []), [0]],
    [static fn () => symfony_rust_parameter_contains($input, $input), [0, 1]],
    [static fn () => symfony_rust_header_initial($input, $input), [0, 1]],
    [static fn () => symfony_rust_url_route($input, $input, []), [0, 1]],
    [static fn () => symfony_rust_url_suffix($input, $input, []), [0, 1, 2]],
    [static fn () => symfony_rust_url_directory($input, $input, $input), [0, 1, 2]],
];

foreach ($calls as [$call, $positions]) {
    try {
        $call();
    } catch (Throwable $exception) {
        $frame = $exception->getTrace()[0];
        if (!str_starts_with($frame['function'], 'symfony_rust_')) {
            throw new LogicException('Missing extension frame.');
        }
        foreach ($positions as $position) {
            if (!($frame['args'][$position] ?? null) instanceof SensitiveParameterValue) {
                throw new LogicException('Unmasked argument in '.$frame['function'].'.');
            }
        }

        continue;
    }

    throw new LogicException('Expected an invalid argument to raise an exception.');
}

echo "Sensitive arguments are redacted.\n";
