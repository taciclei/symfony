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

use function preg_match as matchPattern;
use function preg_replace as replacePattern;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_validation_pattern')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_validation_builtin')
    || ('preload' === $loading) !== class_exists(UrlGenerator::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$routes = new RouteCollection();
$routes->add('path', new Route('/news/{id}', [], ['id' => '(?!draft)[a-z]+']));
$routes->add('host', new Route('/news', [], ['lang' => '(?<=x)fr|en'], [], '{lang}.example.org'));
$routes->add('both', new Route('/news/{id}', [], ['id' => 'a(?=b)', 'lang' => '(?<!fr)fr'], [], '{lang}.example.org'));
$context = new RequestContext();
$regular = new UrlGenerator($routes, $context);
$compiled = new CompiledUrlGenerator((new Dumper\CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context);

if ('path' === $phase) {
    $regular->generate('path', ['id' => 'draft']);
}
if ('host' === $phase) {
    $compiled->generate('host', ['lang' => 'en']);
}
if ('both' === $phase || 'disabled' === $phase) {
    if ('disabled' === $phase) {
        $compiled->setStrictRequirements(null);
    }
    $compiled->generate('both', ['id' => 'a', 'lang' => 'fr']);
    $compiled->setStrictRequirements(true);
}

$calls = [];
if ('builtin' !== $phase) {
    function preg_replace($pattern, $replacement, $subject)
    {
        $GLOBALS['calls'][] = ['replace', $pattern, $replacement, $subject];

        return replacePattern($pattern, $replacement, $subject);
    }

    function preg_match($pattern, $subject)
    {
        $GLOBALS['calls'][] = ['match', $pattern, $subject];

        return matchPattern($pattern, $subject);
    }
}

foreach ([$regular, $compiled] as $generator) {
    for ($i = 0; $i < 3; ++$i) {
        if ('/news/draft' !== $generator->generate('path', ['id' => 'draft'])
            || '//en.example.org/news' !== $generator->generate('host', ['lang' => 'en'])
            || '//fr.example.org/news/a' !== $generator->generate('both', ['id' => 'a', 'lang' => 'fr'])) {
            throw new \LogicException('A requirement changed during URL generation.');
        }
    }
}

if ('builtin' === $phase && 'rust' === $mode) {
    $token = ['variable', '/', '(?!draft)[a-z]+', 'id', true];
    if (!symfony_rust_route_validation_builtin()
        || '#^(?:[a-z]+)$#iu' !== symfony_rust_route_validation_pattern($token)
        || null !== symfony_rust_route_validation_pattern(['variable', '/', '(?=a', 'id'])
        || null !== symfony_rust_route_validation_pattern(['variable', '/', 'a', 'id', new \stdClass()])
        || null !== symfony_rust_route_validation_pattern(['text', '/news'])) {
        throw new \LogicException('Unexpected validation pattern selection.');
    }

    $limit = ini_set('pcre.backtrack_limit', '37');
    try {
        if (null !== symfony_rust_route_validation_pattern($token)) {
            throw new \LogicException('The custom PCRE limit was ignored.');
        }
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
}

echo json_encode($calls, \JSON_THROW_ON_ERROR);
