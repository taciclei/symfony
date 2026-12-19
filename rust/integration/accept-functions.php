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

use function addcslashes as escapeValue;
use function array_change_key_case as normalizeKeys;
use function array_map as mapValues;
use function implode as joinParts;
use function preg_quote as quotePattern;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

$phase = $argv[2];
$field = 'text/plain;Note="a,b";q=0.1, text/html';
$request = new Request(server: ['HTTP_ACCEPT' => $field, 'HTTP_ACCEPT_ENCODING' => 'gzip']);
$expected = ['text/html', 'text/plain;note="a,b"'];
if ('partial' === $phase) {
    // Bind only the functions used by a plain item. A direct helper call
    // must leave the public Request methods free to choose their functions.
    AcceptHeader::fromString('a,b');
    if ($native && $expected !== symfony_rust_accept_read($request, 'accept')) {
        throw new \LogicException('The standalone parser did not run.');
    }
} elseif ('native' === $phase || 'fallback' === $phase) {
    if ($expected !== (clone $request)->getAcceptableContentTypes()) {
        throw new \LogicException('Unexpected warmup result.');
    }
    if ('fallback' === $phase) {
        $request->headers->set('Accept', $field.',');
    }
}

// Declare these at runtime. PHP resolves each function when the call site
// is first reached. Each public list reader has its own array_map call.
if ($phase) {
    function preg_quote(...$args)
    {
        ++$GLOBALS['quotes'];

        return quotePattern(...$args);
    }

    function array_change_key_case(...$args)
    {
        ++$GLOBALS['keys'];

        return normalizeKeys(...$args);
    }

    function addcslashes(...$args)
    {
        ++$GLOBALS['escapes'];

        return escapeValue(...$args);
    }

    function implode(...$args)
    {
        return 'override='.joinParts(...$args);
    }

    function array_map(...$args)
    {
        return [...mapValues(...$args), 'mapped'];
    }
}

$quotes = $keys = $escapes = 0;
$first = 'early' === $phase;
$custom = $first || 'partial' === $phase;
if ($custom) {
    $expected = ['text/html', 'text/plain;override=note="a,b"', 'mapped'];
}
if ($expected !== $request->getAcceptableContentTypes() || $expected !== $request->getAcceptableContentTypes()) {
    throw new \LogicException('Unexpected list or cached value.');
}
if ([$first ? 1 : 0, $first ? 2 : 0, $custom ? 1 : 0] !== [$quotes, $keys, $escapes]) {
    throw new \LogicException('Unexpected callback counts.');
}
if (['gzip', 'mapped'] !== $request->getEncodings() || ['mapped'] !== $request->getCharsets()) {
    throw new \LogicException('Independent list readers shared a function binding.');
}

echo "Accept function checks passed.\n";
