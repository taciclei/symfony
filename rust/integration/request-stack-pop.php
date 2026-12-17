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

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installPopOverride(): void
{
    function array_pop(array &$requests): mixed
    {
        ++$GLOBALS['pops'];

        return ('array_pop')($requests);
    }
}

$mode = $_SERVER['HTTP_X_CASE'] ?? $argv[1];
$GLOBALS['pops'] = 0;
$stack = new RequestStack();
$first = new Request();
$second = new Request();

if ('early' === $mode) {
    installPopOverride();
} elseif ('empty' === $mode) {
    if (null !== $stack->pop()) {
        throw new \LogicException('Expected an empty stack.');
    }
    installPopOverride();
} elseif ('recovery' !== $mode) {
    if ('sparse' === $mode) {
        (new \ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [4 => $first]);
    } else {
        $stack->push($first);
    }
    if ('shared' === $mode) {
        $other = clone $stack;
    }
    if ($first !== $stack->pop() || (isset($other) && $first !== $other->getCurrentRequest())) {
        throw new \LogicException('The first removal changed a shared stack.');
    }
    installPopOverride();
}

// Exercise both the dense and scoped paths after binding the call site.
$stack = new RequestStack([$second]);
$property = new \ReflectionProperty(RequestStack::class, 'requests');
$dense = $stack->pop() === $second;
$property->setValue($stack, [3 => $second]);
$sparse = $stack->pop() === $second;

header('Content-Type: application/json');
echo json_encode([
    'pid' => getmypid(),
    'native' => \extension_loaded('symfony_rust'),
    'authoritative' => $loader->isClassMapAuthoritative(),
    'pops' => $GLOBALS['pops'],
    'removed' => $dense && $sparse && [] === $property->getValue($stack),
], \JSON_THROW_ON_ERROR);
