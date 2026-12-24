<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Generator;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function explode as splitPath;
use function implode as joinSegments;
use function rawurlencode as encodeBytes;
use function str_contains as containsSegment;
use function strspn as initialSpan;
use function strtr as translateBytes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_encode_path')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_path_sites')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('plain', new Route('/news'));
$routes->add('escaped', new Route('/a b'));
$routes->add('dots', new Route('/a/./..'));
$generator = new UrlGenerator($routes, new RequestContext());
if ('early' !== $phase) {
    $generator->generate('plain');
}
if ('escapes' === $phase || 'both' === $phase) {
    $generator->generate('escaped');
}
if ('segments' === $phase || 'both' === $phase) {
    $generator->generate('dots');
}

$calls = [];
if ('builtin' !== $phase) {
    function strspn(string $path, string $mask): int
    {
        $GLOBALS['calls'][] = 'scan';

        return initialSpan($path, $mask);
    }

    function rawurlencode(string $path): string
    {
        $GLOBALS['calls'][] = 'escape';

        return encodeBytes($path);
    }

    function strtr(string $path, array $map): string
    {
        $GLOBALS['calls'][] = 'translate';

        return translateBytes($path, ['%20' => '~'] + $map);
    }

    function str_contains(string $path, string $needle): bool
    {
        $GLOBALS['calls'][] = 'search';

        return containsSegment($path, $needle);
    }

    function explode(string $delimiter, string $path, int $limit = \PHP_INT_MAX): array
    {
        $GLOBALS['calls'][] = 'split';

        return splitPath($delimiter, $path, $limit);
    }

    function implode(string $delimiter, array $segments): string
    {
        $GLOBALS['calls'][] = 'join';

        return joinSegments($delimiter, $segments).'/extra';
    }
}

$expected = [
    '/news',
    \in_array($phase, ['early', 'plain', 'segments'], true) ? '/a~b' : '/a%20b',
    \in_array($phase, ['early', 'plain', 'escapes'], true) ? '/a/%2E/%2E%2E/extra' : '/a/%2E/%2E%2E',
];
for ($i = 0; $i < 3; ++$i) {
    $actual = [$generator->generate('plain'), $generator->generate('escaped'), $generator->generate('dots')];
    if ($expected !== $actual) {
        throw new \LogicException('The generator ignored the resolved encoding functions.');
    }
}

echo json_encode([$calls, $actual], \JSON_THROW_ON_ERROR);
