<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher;

use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function strrpos as lastIndex;
use function substr_replace as replaceBytes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_slash')
    || ('preload' === $loading) !== class_exists(UrlMatcher::class, false)
    || ('preload' === $loading) !== class_exists(TraceableUrlMatcher::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

// Record the exact bytes passed to PCRE, even for custom compiler results.
function preg_match(string $pattern, string $input, ?array &$matches = null): int
{
    $GLOBALS['expressions'][] = bin2hex($pattern);
    $matches = [$input];

    return 1;
}

$routes = new RouteCollection();
$route = new class('/') extends Route {
    public string $regex = '~^/$~D';

    public function compile(): CompiledRoute
    {
        return new CompiledRoute('', $this->regex, [], []);
    }
};
$routes->add('test', $route);
$normal = new UrlMatcher($routes, new RequestContext());
$trace = new TraceableUrlMatcher($routes, new RequestContext());
if ('normal' === $phase || 'full' === $phase) {
    $normal->match('/');
}
if ('trace' === $phase || 'full' === $phase) {
    $trace->getTraces('/');
}

$calls = $expressions = [];
if ('replace' !== $phase) {
    function strrpos(string $pattern, string $needle): int|false
    {
        $GLOBALS['calls'][] = ['position', bin2hex($pattern), $needle];

        return lastIndex($pattern, $needle);
    }
}
if ('position' !== $phase) {
    function substr_replace(string $pattern, string $value, int $offset, int $length): string
    {
        $GLOBALS['calls'][] = ['replace', bin2hex($pattern), $value, $offset, $length];

        return replaceBytes($pattern, $value, $offset, $length);
    }
}

$expected = [];
foreach (['~^/$~D', '~^/item$~i', '$first', 'unanchored', 'trailing/', '#^/[$]usd//$#', "a\0\xff$/"] as $regex) {
    $route->regex = $regex;
    $end = lastIndex($regex, '$');
    $slash = '/' === $regex[$end - 1];
    $bytes = bin2hex(replaceBytes($regex, '/?$', $end - $slash, 1 + $slash));
    $expected[] = $bytes;
    $expected[] = $bytes;
    $normal->match('/');
    $trace->getTraces('/');
}
$expectedCalls = match ($phase) {
    'early' => 28,
    'normal', 'trace', 'position', 'replace' => 14,
    'full' => 0,
};
if ($expected !== $expressions || $expectedCalls !== \count($calls)) {
    throw new \LogicException('The optional slash changed a function binding or expression.');
}

echo json_encode([$calls, $expressions], \JSON_THROW_ON_ERROR);
