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

use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_diff_key as compareKeys;
use function array_flip as flipKeys;
use function array_replace as mergeParameters;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_static_url')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_parameter_slot')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('entry', new Route('/news'));
$routes->add('page', new Route('/news/{id}'));
$context = new class extends RequestContext {
    public function getParameters(): array
    {
        $GLOBALS['calls'][] = 'context';

        return parent::getParameters();
    }
};
$regular = new UrlGenerator($routes, $context);
$compiled = new CompiledUrlGenerator((new Dumper\CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);
$calls = [];
if ('regular' === $phase) {
    $regular->generate('entry');
}
if ('compiled' === $phase) {
    $compiled->generate('entry');
}
if ('parameter' === $phase) {
    $regular->generate('page', ['id' => 4]);
}
if ('invalid' === $phase) {
    try {
        $compiled->generate('page', ['id' => '/']);
        throw new \LogicException('Expected an invalid parameter.');
    } catch (InvalidParameterException) {
    }
}
if ('missing' === $phase) {
    try {
        $compiled->generate('page');
        throw new \LogicException('Expected a missing parameter.');
    } catch (MissingMandatoryParametersException) {
    }
}

$calls = [];
if ('builtin' !== $phase) {
    function array_flip(array $input): array
    {
        $GLOBALS['calls'][] = ['flip', $input];

        return flipKeys($input);
    }

    function array_replace(array $first, array ...$rest): array
    {
        $GLOBALS['calls'][] = ['replace', $first, $rest];

        return mergeParameters($first, ...$rest);
    }

    function array_diff_key(array $first, array ...$rest): array
    {
        $GLOBALS['calls'][] = ['diff', $first, $rest];

        return compareKeys($first, ...$rest);
    }
}

$urls = [];
for ($i = 0; $i < 3; ++$i) {
    foreach ([$regular, $compiled] as $generator) {
        $urls[] = $generator->generate('entry');
        $urls[] = $generator->generate('page', ['id' => 1]);
        $context->setParameter('id', 2);
        $urls[] = $generator->generate('page');
        $urls[] = $generator->generate('page', ['id' => 3]);
        $context->setParameters([]);
    }
}
if (24 !== \count(array_keys($calls, 'context', true)) || array_merge(...array_fill(0, 6, ['/news', '/news/1', '/news/2', '/news/3'])) !== $urls) {
    throw new \LogicException('Unexpected context reads or generated URLs.');
}

echo json_encode([$calls, $urls], \JSON_THROW_ON_ERROR);
