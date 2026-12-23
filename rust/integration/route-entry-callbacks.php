<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher\Dumper;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_flip as flip;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_entry')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$dumper = new CompiledUrlMatcherDumper(new RouteCollection());
$compile = (new \ReflectionMethod($dumper, 'compileRoute'))->getClosure($dumper);
$route = new Route('/news', ['_canonical_route' => 'news'], schemes: ['https'], methods: ['GET']);
$conditions = ['' => null];
$calls = [];
if ('late' === $phase) {
    $compile($route, 'news.fr', null, false, false, $conditions);
}
if ('builtin' !== $phase) {
    function array_flip($values)
    {
        $GLOBALS['calls'][] = $values;
        if ('throw' === $GLOBALS['phase'] && 2 === \count($GLOBALS['calls'])) {
            throw new \RuntimeException(message: 'scheme error');
        }
        if (['GET'] === $values) {
            $GLOBALS['route']->setSchemes('http');
        }

        return flip($values) + ['custom' => true];
    }
}

$rows = [];
for ($i = 0; $i < 3; ++$i) {
    try {
        $rows[] = $compile($route, 'news.fr', null, false, false, $conditions);
    } catch (\RuntimeException $exception) {
        $rows[] = $exception->getMessage();
    }
}

if ('early' === $phase && (6 !== \count($calls) || ['http'] !== $calls[1])) {
    throw new \LogicException('The scheme must be read after flipping methods.');
}
if ('throw' === $phase && 'scheme error' !== $rows[0]) {
    throw new \LogicException('Missing scheme exception.');
}
if ('builtin' === $phase && 'rust' === $mode) {
    $child = new class('/') extends Route {};
    $lazy = (new \ReflectionClass(Route::class))->newLazyGhost(static function () {
        throw new \LogicException('The native probe initialized a route.');
    });
    if ($rows[0] !== symfony_rust_route_entry($route, 'news.fr', null, false, false)
        || null !== symfony_rust_route_entry($child, 'news.fr', null, false, false)
        || null !== symfony_rust_route_entry($lazy, 'news.fr', null, false, false)
        || null !== symfony_rust_route_entry(new Route('/', condition: 'true'), 'page', null, false, false)
        || null !== symfony_rust_route_entry($route, 'news.fr', null, 0, true)
        || null !== symfony_rust_route_entry(null, 'news.fr', null, false, false)) {
        throw new \LogicException('Unexpected native matcher entry.');
    }
}

echo json_encode([$calls, $rows], \JSON_THROW_ON_ERROR);
