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

use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function array_diff_key as compareKeys;
use function array_flip as flipKeys;
use function array_replace as mergeParameters;
use function str_replace as replaceBytes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_optional_path')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_parameter_slot')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('entry', new Route('/news/{a}/{b}', ['a' => 1, 'b' => 2]));
$routes->add('page', new Route('/pages/{id}/{a}/{b}', ['a' => 1, 'b' => 2]));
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
if ('explicit' === $phase) {
    $regular->generate('page', ['id' => 9]);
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

    function str_replace($search, $replace, $input)
    {
        $GLOBALS['calls'][] = ['cast', $input];

        return replaceBytes($search, $replace, $input);
    }
}

$urls = [];
$expected = [];
foreach ([$regular, $compiled] as $generator) {
    for ($i = 0; $i < 3; ++$i) {
        $context->setParameters([]);
        $urls[] = $generator->generate('entry');
        $urls[] = $generator->generate('page', ['id' => 'news']);
        $context->setParameters(['b' => 3]);
        $urls[] = $generator->generate('entry');
        $expected[] = '/news';
        $expected[] = '/pages/news';
        $expected[] = '/news/1/3';
    }
}
if ($urls !== $expected || 18 !== array_count_values(array_filter($calls, 'is_string'))['context']) {
    throw new \LogicException('A context read or generated URL changed.');
}

if ('builtin' === $phase && 'rust' === $mode) {
    $names = ['a', 'b', 'c'];
    $parameters = ['a' => 1];
    $defaults = ['b' => 2, 'c' => 3];
    if (null !== symfony_rust_route_parameter_slot($names, $parameters)
        || false !== symfony_rust_route_parameter_slot($names, $parameters, $defaults)
        || null !== symfony_rust_route_parameter_slot(['a', 'a', 'b', 'c'], ['a' => 1, 'extra' => 2], $defaults)
        || null !== symfony_rust_route_parameter_slot($names, $parameters, ['b' => 2])) {
        throw new \LogicException('Invalid default coverage.');
    }
    $first = ['variable', '/', '\d+', 'c'];
    $second = ['variable', '/', '\d+', 'b'];
    $prefix = [['variable', '/', '\d+', 'a'], ['text', '/news']];
    if ('' !== symfony_rust_route_optional_path([$first, $second], $defaults, $defaults)
        || '/news' !== symfony_rust_route_optional_path([$first, $second, ['text', '/news']], $defaults, $defaults)
        || $prefix !== symfony_rust_route_optional_path([$first, $second, ...$prefix], $defaults, $defaults + $parameters)
        || null !== symfony_rust_route_optional_path([$first, $second], $defaults, ['c' => '03', 'b' => 2])) {
        throw new \LogicException('Invalid optional segment selection.');
    }
}

echo json_encode([$calls, $urls], \JSON_THROW_ON_ERROR);
