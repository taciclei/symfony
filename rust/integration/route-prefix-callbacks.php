<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_static_prefix')
    || ('preload' === $loading) !== class_exists(Route::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$calls = [];
$route = new class('/news.{format}', [], [], [], 'api.{region}.example.org') extends Route {
    public string $phase = '';
    public int $reads = 0;

    public function hasDefault(string $name): bool
    {
        $GLOBALS['calls'][] = [++$this->reads, $name];
        if (3 === $this->reads) {
            if ('throw' === $this->phase) {
                throw new \LogicException('Default read failed.');
            }
            if ('mutation' === $this->phase) {
                $this->setDefault($name, null);
            }
            if ('reentry' === $this->phase) {
                $GLOBALS['calls'][] = RouteCompiler::compile(new Route('/feed-{topic}'))->getStaticPrefix();
            }
        }

        return parent::hasDefault($name);
    }
};
$route->phase = $phase;
for ($i = 0; $i < 3; ++$i) {
    $route->reads = 0;
    try {
        $compiled = RouteCompiler::compile($route);
        $calls[] = [$compiled->getStaticPrefix(), $compiled->getRegex(), $compiled->getHostRegex()];
    } catch (\LogicException $e) {
        $calls[] = $e->getMessage();
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    $plain = new Route('/news.{format}');
    $text = ['text', '/news'];
    $variable = ['variable', '.', '.+', 'format'];
    $tokens = [$text, $variable];
    if ('/news.' !== symfony_rust_route_static_prefix($plain, $tokens)
        || '.' !== symfony_rust_route_static_prefix($plain, [$variable])
        || null !== symfony_rust_route_static_prefix($route, $tokens)
        || null !== symfony_rust_route_static_prefix($plain, [2 => $variable])
        || null !== symfony_rust_route_static_prefix($plain, [['variable', '/']])
        || null !== symfony_rust_route_static_prefix($plain, [['text', false], $variable])
        || null !== symfony_rust_route_static_prefix(null, $tokens)
        || null !== symfony_rust_route_static_prefix($plain, null)) {
        throw new \LogicException('Unexpected prefix or missing fallback.');
    }
    $plain->setDefault('format', null);
    if ('/news' !== symfony_rust_route_static_prefix($plain, $tokens)
        || '' !== symfony_rust_route_static_prefix($plain, [$variable])) {
        throw new \LogicException('Null default was ignored.');
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
