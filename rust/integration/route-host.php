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

use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;

use function preg_match as matchPattern;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $loading, $phase] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_host_selection')
    || ('rust' === $mode) !== \function_exists('symfony_rust_route_path_selection')
    || ('preload' === $loading) !== class_exists(CompiledUrlMatcher::class, false)) {
    throw new \RuntimeException('Unexpected routing backend or preload state.');
}

$pattern = '{^(?P<tenant>[^.]++)\.example\.org$}D';
$rows = [
    [['_route' => 'entry'], $pattern, null, null, false, false, null],
    [['_route' => 'fallback'], null, null, null, false, false, null],
];
$context = new RequestContext('', 'GET', 'first.example.org');
$matcher = new CompiledUrlMatcher([true, ['/a' => $rows], [], [], null], $context);
if ('cached' === $phase) {
    // The global function populates the PCRE cache without binding the trait.
    matchPattern($pattern, $context->getHost());
} elseif ('miss' === $phase || 'hit' === $phase) {
    if ('miss' === $phase) {
        $context->setHost('other.org');
    }
    $matcher->match('/a');
}

$calls = [];
if ('builtin' !== $phase) {
    function preg_match(string $pattern, string $subject, ?array &$matches = null): int|false
    {
        $GLOBALS['calls'][] = $subject;
        $matched = matchPattern($pattern, $subject, $matches);
        if ($matched) {
            $matches['tenant'] = 'custom';
            $matches['_route'] = 'ignored';
        }

        return $matched;
    }
}

$selected = [];
foreach (['one', 'two', 'one'] as $tenant) {
    $context->setHost($tenant.'.example.org');
    $selected[] = $matcher->match('/a');
}
$custom = 'early' === $phase || 'cached' === $phase;
foreach ($selected as $i => $attributes) {
    if (['_route' => 'entry', 'tenant' => $custom ? 'custom' : ['one', 'two', 'one'][$i]] !== $attributes) {
        throw new \LogicException('The compiled matcher ignored the resolved host function.');
    }
}

echo json_encode([$calls, $selected], \JSON_THROW_ON_ERROR);
