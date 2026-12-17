<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

$cli = 'cli' === \PHP_SAPI;
$loader = require $cli && isset($argv[2]) ? $argv[2] : \dirname(__DIR__, 2).'/vendor/autoload.php';
$case = $cli ? $argv[1] : $_SERVER['HTTP_X_CASE'];
$events = $routes = $warnings = $result = [];
$error = null;
$failure = new \LogicException('matcher conversion failed');

function observeList(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (\in_array($frame['function'], ['symfony_rust_matcher_list', 'symfony_rust_matcher_head'], true)) {
            $GLOBALS['routes'][$frame['function']] = true;
        }
    }
}

function installSplit(): void
{
    function preg_split($pattern, &$value)
    {
        observeList('split', [$pattern, $value]);
        if ('split-error' === $GLOBALS['case']) {
            throw $GLOBALS['failure'];
        }
        if ('split-keyed' === $GLOBALS['case']) {
            return ['route' => $value, 7 => 'copy-'.$value];
        }
        $GLOBALS['alias'] = &$value;

        return ['split-'.$value];
    }
}

function installMerge(): void
{
    function array_merge(&$left, $right)
    {
        observeList('merge', [$left, $right]);
        $GLOBALS['carry'] = &$left;
        if ('merge-null' === $GLOBALS['case']) {
            return null;
        }
        $left[] = 'marker';

        return [...$left, ...$right];
    }
}

function installMap(): void
{
    function array_map($callback, $values)
    {
        observeList('map', [$callback, $values]);

        return ['get', 'post,patch'];
    }
}

function installReduce(): void
{
    function array_reduce($values, $callback, $initial)
    {
        observeList('reduce', [$values, $initial, (new \ReflectionFunction($callback))->getParameters()[1]->getName()]);

        return $callback(['before'], 'GET');
    }
}

class ListInput implements \Stringable
{
    public function __construct(private string $value)
    {
    }

    public function __toString(): string
    {
        observeList('string', $this->value);
        if ('declare-in-map' === $GLOBALS['case'] && 'a' === $this->value) {
            installSplit();
            installReduce();
        }
        if ('conversion-error' === $GLOBALS['case'] && 'b' === $this->value) {
            throw $GLOBALS['failure'];
        }

        return $this->value;
    }
}

class OverloadedList extends MethodRequestMatcher
{
    public array $values = [];
    public int $reads = 0;

    public function reset(): void
    {
        \Closure::bind(function () { unset($this->methods); }, $this, MethodRequestMatcher::class)();
    }

    public function __set(string $name, mixed $value): void
    {
        observeList('write', $value);
        $this->values = $value;
    }

    public function &__get(string $name): mixed
    {
        observeList('read', ++$this->reads);
        if ('fresh-head' === $GLOBALS['case'] && 2 === $this->reads) {
            $this->values = ['HEAD', 'GET'];
        }
        if ('strict-get' === $GLOBALS['case']) {
            $this->values = [true, 1];
        }
        if ('strict-head' === $GLOBALS['case'] && 2 === $this->reads) {
            $this->values = [true, 'GET'];
        }
        if ('read-error' === $GLOBALS['case'] && 2 === $this->reads) {
            throw $GLOBALS['failure'];
        }

        return $this->values;
    }
}

function listRules(object $matcher): array
{
    return array_values((array) $matcher)[0];
}

set_error_handler(static function (int $severity, string $message) {
    $GLOBALS['warnings'][] = [$severity, $message];

    return true;
});
try {
    switch ($case) {
        case 'split':
        case 'split-keyed':
        case 'split-error':
        case 'merge':
        case 'merge-null':
        case 'both':
            if ('both' === $case || str_starts_with($case, 'split')) {
                installSplit();
            }
            if ('both' === $case || str_starts_with($case, 'merge')) {
                installMerge();
            }
            $result[] = listRules(new HeaderRequestMatcher(['a, b', 'c']));
            break;

        case 'map':
        case 'reduce':
        case 'outer':
            if ('reduce' !== $case) {
                installMap();
            }
            if ('map' !== $case) {
                installReduce();
            }
            $result[] = listRules(new MethodRequestMatcher(['PATCH', 'get']));
            $result[] = listRules(new SchemeRequestMatcher(['HTTP', 'Ws']));
            break;

        case 'reduce-reference':
            function array_reduce($values, &$callback, $initial)
            {
                observeList('unexpected');

                return [];
            }
            $result[] = listRules(new HeaderRequestMatcher('a,b'));
            break;

        case 'warm':
        case 'empty-warm':
            $result[] = listRules(new MethodRequestMatcher('warm' === $case ? 'Get' : []));
            installReduce();
            installMap();
            installSplit();
            installMerge();
            $result[] = listRules(new MethodRequestMatcher(['post', 'get']));
            $result[] = listRules(new SchemeRequestMatcher('https'));
            break;

        case 'declare-in-map':
        case 'map-order':
        case 'conversion-error':
        case 'reduce-order':
            if ('declare-in-map' !== $case) {
                installSplit();
            }
            $input = [new ListInput('a'), new ListInput('b')];
            $result[] = listRules('reduce-order' === $case ? new IpsRequestMatcher($input) : new MethodRequestMatcher($input));
            break;

        case 'invalid-header':
            $result[] = listRules(new HeaderRequestMatcher(['ok', null]));
            break;

        case 'invalid-query':
            $result[] = listRules(new QueryParameterRequestMatcher([[]]));
            break;

        case 'invalid-ip':
            $result[] = listRules(new IpsRequestMatcher([new \stdClass()]));
            break;

        case 'invalid-method':
            $result[] = listRules(new MethodRequestMatcher([null, []]));
            break;

        case 'invalid-scheme':
            $result[] = listRules(new SchemeRequestMatcher([null, new \stdClass()]));
            break;

        case 'pcre-limit':
            ini_set('pcre.backtrack_limit', '0');
            $result[] = listRules(new HeaderRequestMatcher(['a, b', 'c']));
            break;

        case 'fresh-head':
        case 'strict-get':
        case 'strict-head':
        case 'read-error':
        case 'append':
            $matcher = new OverloadedList('old');
            $matcher->reset();
            $matcher->__construct('get');
            $result[] = $matcher->values;
            break;

        case 'recovery':
            $result[] = listRules(new MethodRequestMatcher(['Get, post', 'PUT']));
            $result[] = listRules(new SchemeRequestMatcher('HTTPS, HTTP'));
            $result[] = listRules(new HeaderRequestMatcher(['A, B', 'C']));
            $result[] = listRules(new QueryParameterRequestMatcher('Key, 0'));
            $result[] = listRules(new IpsRequestMatcher('::1, 127.0.0.1'));
            break;

        default:
            throw new \LogicException('Unknown matcher list case.');
    }
} catch (\Throwable $caught) {
    $message = $caught->getMessage();
    if (str_contains($message, '__construct():')) {
        $message = preg_replace('/(__construct\(\):)\d+/', '$1LINE', $message);
    }
    $error = [$caught::class, $message, $caught === $failure];
}
restore_error_handler();
$sensitive = true;
$native = \extension_loaded('symfony_rust');
if ($native) {
    foreach (['list', 'head'] as $name) {
        $sensitive = $sensitive && 1 === \count((new \ReflectionFunction('symfony_rust_matcher_'.$name))->getParameters()[0]->getAttributes(\SensitiveParameter::class));
    }
}
$output = ['native' => $native, 'sensitive' => $sensitive, 'routes' => array_keys($routes), 'result' => $result, 'error' => $error, 'events' => $events, 'warnings' => $warnings, 'alias' => $alias ?? null, 'carry' => $carry ?? null];
if (!$cli) {
    $output += ['pid' => getmypid(), 'authoritative' => $loader->isClassMapAuthoritative()];
}
echo json_encode($output, \JSON_THROW_ON_ERROR);
