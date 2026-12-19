<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['jit']['on'] ?? false)) {
    throw new LogicException('Unexpected extension or tracing JIT state.');
}

$request = new Request();
$empty = new RequestStack();
$nested = new RequestStack([$request]);
$first = 'stack' === $argv[2] ? $empty : $request;
$attempts = 0;
$failure = new RuntimeException('Retry session exception autoload.');
$loader = static function (string $class) use (&$attempts, $failure): void {
    if (SessionNotFoundException::class !== $class) {
        return;
    }
    $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null;
    if ('getSession' !== $caller) {
        throw new LogicException('The exception was loaded outside getSession().');
    }
    if (1 === ++$attempts) {
        throw $failure;
    }
};
spl_autoload_register($loader, true, true);
try {
    try {
        $first->getSession();
        throw new LogicException('The autoloader failure was lost.');
    } catch (RuntimeException $error) {
        if ($error !== $failure) {
            throw $error;
        }
    }

    $previous = null;
    for ($i = 0; $i < 4096; ++$i) {
        $source = 0 === $i ? $first : match ($i % 3) {
            0 => $request,
            1 => $empty,
            2 => $nested,
        };
        try {
            $source->getSession();
            throw new LogicException('Missing session returned a value.');
        } catch (SessionNotFoundException $error) {
            $frame = $error->getTrace()[0] ?? [];
            if ($previous === $error || $source::class !== ($frame['class'] ?? null) || 'getSession' !== ($frame['function'] ?? null)) {
                throw new LogicException('A session exception lost the original caller or reused an earlier object.');
            }
            $expected = $source === $request ? 'Session has not been set.' : 'There is currently no session available.';
            if ($expected !== $error->getMessage()) {
                throw new LogicException('Unexpected session exception message.');
            }
            $previous = $error;
        }
    }
} finally {
    spl_autoload_unregister($loader);
}
if (2 !== $attempts) {
    throw new LogicException('The exception should autoload once after the failure.');
}

echo "Session constructors passed 4096 iterations.\n";
