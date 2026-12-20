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

use function strstr as localePrefix;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_localized')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_localized_object')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('entry', new Route('/base'));
foreach (['fr', 'fr_CA', 'en'] as $locale) {
    $routes->add('entry.'.$locale, new Route('/'.$locale, ['_canonical_route' => 'entry', '_locale' => $locale]));
}
$routes->addAlias('alias.fr', 'entry.fr');
$regular = new UrlGenerator($routes, new RequestContext());
$compiled = new CompiledUrlGenerator((new Dumper\CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), new RequestContext());
if ('exact' === $phase) {
    foreach ([$regular, $compiled] as $generator) {
        $generator->generate('entry', ['_locale' => 'fr_CA']);
    }
}
if ('regular' === $phase || 'both' === $phase) {
    $regular->generate('entry', ['_locale' => 'fr_BE']);
    $regular->generate('alias', ['_locale' => 'fr']);
}
if ('compiled' === $phase || 'both' === $phase) {
    $compiled->generate('entry', ['_locale' => 'fr_BE']);
}

$calls = [];
if ('builtin' !== $phase) {
    function strstr(string $value, string $needle, bool $before): string|false
    {
        $GLOBALS['calls'][] = [$value, $needle, $before];

        return 'fr_BE' === $value ? 'en' : localePrefix($value, $needle, $before);
    }
}

namespace Symfony\Component\Routing;

use function array_search as nativeSearch;

if ('builtin' !== $phase) {
    function array_search(string $needle, array $aliases, bool $strict): int|false
    {
        $GLOBALS['calls'][] = [$needle, $aliases, $strict];

        return nativeSearch($needle, $aliases, $strict);
    }
}

$regularBound = \in_array($phase, ['regular', 'both', 'builtin'], true);
$compiledBound = \in_array($phase, ['compiled', 'both', 'builtin'], true);
$expected = [$regularBound ? '/fr' : '/en', $compiledBound ? '/fr' : '/en', '/fr'];
for ($i = 0; $i < 3; ++$i) {
    $actual = [
        $regular->generate('entry', ['_locale' => 'fr_BE']),
        $compiled->generate('entry', ['_locale' => 'fr_BE']),
        $regular->generate('alias', ['_locale' => 'fr']),
    ];
    if ($expected !== $actual) {
        throw new \LogicException('The generator ignored the resolved locale functions.');
    }
}
if (3 * (2 * (int) !$regularBound + (int) !$compiledBound) !== \count($calls)) {
    throw new \LogicException('Unexpected number of locale and alias calls.');
}

echo json_encode([$calls, $actual], \JSON_THROW_ON_ERROR);
