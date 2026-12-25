<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Route;

// The server embeds this program and runs it with "php -r". It compares the
// routes answered in Rust with the ones of the application.
(static function (string $app, string ...$native): void {
    // A pattern is a list of characters, "one" and "many" wildcards. The second
    // value of a wildcard is an expression for its characters.
    $wildcard = [['one', '~[^/]~'], ['many', '~[^/]~']];
    $meet = static function (array $a, array $b): bool {
        $accepts = static fn ($x, $y): bool => match (true) {
            is_string($x) && is_string($y) => $x === $y,
            is_string($x) => 1 === preg_match($y[1], $x),
            is_string($y) => 1 === preg_match($x[1], $y),
            default => true,
        };
        $todo = [[0, 0]];
        $seen = [];
        while ([$i, $j] = array_pop($todo)) {
            if (isset($seen[$i][$j])) {
                continue;
            }
            $seen[$i][$j] = true;
            $x = $a[$i] ?? null;
            $y = $b[$j] ?? null;
            if (null === $x && null === $y) {
                return true;
            }
            $xMany = is_array($x) && 'many' === $x[0];
            $yMany = is_array($y) && 'many' === $y[0];
            if ($xMany) {
                $todo[] = [$i + 1, $j];
            }
            if ($yMany) {
                $todo[] = [$i, $j + 1];
            }
            if (null !== $x && null !== $y && $accepts($x, $y)) {
                $todo[] = [$xMany ? $i : $i + 1, $yMany ? $j : $j + 1];
            }
        }

        return false;
    };
    // The paths of a Symfony route, with and without its optional end.
    $patterns = static function (Route $route) use ($wildcard): array {
        $tokens = array_reverse($route->compile()->getTokens());
        for ($optional = count($tokens); $optional; --$optional) {
            $token = $tokens[$optional - 1];
            if ('variable' !== $token[0] || ($token[5] ?? false) || !$route->hasDefault($token[3])) {
                break;
            }
        }
        $current = [[]];
        $patterns = [];
        foreach ($tokens as $i => $token) {
            if ($i && $i >= $optional) {
                array_push($patterns, ...$current);
            }
            $text = '' === $token[1] ? [] : str_split($token[1]);
            $ends = [[]];
            if ('variable' === $token[0]) {
                $requirement = $token[2];
                if (!$route->hasRequirement($token[3])) {
                    $ends = [$wildcard];
                } elseif (preg_match('~^[\w-]+(?:\|[\w-]+)*$~D', $requirement)) {
                    $ends = array_map(str_split(...), explode('|', $requirement));
                } elseif (preg_match('~^(\\\\d|\[(?:[\w-]|\\\\[dw])+\])(?:[+*]|\{\d+(?:,\d*)?\})$~D', $requirement, $match)) {
                    $ends = [[['many', '~'.$match[1].'~']]];
                } else {
                    // It can accept a slash, or nothing at all.
                    $ends = [[['many', '~.~s']]];
                }
            }
            if (!$i && !$optional) {
                // Only the slash is required then.
                $ends[] = [];
            }
            $next = [];
            foreach ($current as $start) {
                foreach ($ends as $end) {
                    $next[] = [...$start, ...$text, ...$end];
                }
            }
            $current = $next;
        }

        return [...$patterns, ...$current];
    };

    ob_start(static fn () => '');
    $kernel = require $app;
    if (!$kernel instanceof KernelInterface) {
        fwrite(\STDERR, sprintf("%s must return an instance of %s.\n", $app, KernelInterface::class));
        exit(1);
    }
    $kernel->boot();
    if (!$kernel->getContainer()->has('router')) {
        fwrite(\STDERR, "The application has no public \"router\" service.\n");
        exit(1);
    }
    $routes = $kernel->getContainer()->get('router')->getRouteCollection()->all();
    ob_end_clean();

    $hidden = 0;
    foreach ($native as $line) {
        [$method, $path] = explode(' ', $line, 2);
        $methods = 'GET' === $method ? ['GET', 'HEAD'] : [$method];
        $segments = explode('/', substr($path, 1));
        $pattern = [];
        foreach ($segments as $segment) {
            array_push($pattern, '/', ...(str_starts_with($segment, '{') ? $wildcard : ('' === $segment ? [] : str_split($segment))));
        }
        $rows = [];
        foreach ($routes as $name => $route) {
            if ($route->getMethods() && !$shared = array_intersect($methods, $route->getMethods())) {
                continue;
            }
            if (!array_filter($patterns($route), static fn ($other) => $meet($pattern, $other))) {
                continue;
            }
            // Look for an address that both routes accept.
            $own = explode('/', substr($route->getPath(), 1));
            $example = null;
            foreach ([null, '1', 'a', 'en', 'a-b', 'abc', '2024', '2024-01-31', 'en_US', 'A', '1.0', 'a.html', '01234567-89ab-7def-8123-456789abcdef', '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $value) {
                $try = '';
                foreach ($segments as $i => $segment) {
                    $try .= '/'.(!str_starts_with($segment, '{') ? $segment : ($value ?? preg_replace('/\{!?[^{}]+\}/', '1', ($own[$i] ?? '') ?: '1')));
                }
                if (preg_match($route->compile()->getRegex(), $try)) {
                    $example = $try;
                    break;
                }
            }
            $limits = array_filter([
                $route->getMethods() ? implode('|', $shared) : '',
                $route->getHost() ? 'host '.$route->getHost() : '',
                $route->getSchemes() ? implode('|', $route->getSchemes()) : '',
                $route->getCondition() ? 'with a condition' : '',
            ]);
            $rows[] = sprintf('  %s "%s" %s%s%s', null === $example ? 'may hide' : 'hides', $name, $route->getPath(), $limits ? ' ('.implode(', ', $limits).')' : '', null === $example || $example === $route->getPath() ? '' : ', for example '.$example);
        }
        $hidden += count($rows);
        echo $line, "\n", $rows ? implode("\n", $rows) : '  hides no Symfony route', "\n";
    }
    echo $hidden ? "\nRequests that these Rust routes answer skip the firewall, the access rules and the listeners of the hidden routes.\n" : '';
})(...array_slice($argv, 1));
