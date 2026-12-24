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

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;

$cli = 'cli' === \PHP_SAPI;
$loader = require $cli && isset($argv[2]) ? $argv[2] : \dirname(__DIR__, 2).'/vendor/autoload.php';
$case = $cli ? $argv[1] : $_SERVER['HTTP_X_CASE'];
$events = $routes = $result = [];
$error = null;
$failure = new \LogicException('Matcher callback failed.');

function patternEvent(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (\in_array($frame['function'], ['symfony_rust_matcher_attributes', 'symfony_rust_matcher_context'], true)) {
            $GLOBALS['routes'][$frame['function']] = true;
        }
    }
    if ($name.'-error' === $GLOBALS['case']) {
        throw $GLOBALS['failure'];
    }
}

function installPattern(): void
{
    function preg_match($pattern, &$subject)
    {
        patternEvent('preg', [$pattern, $subject]);
        $GLOBALS['alias'] = &$subject;
        $subject = 'changed';

        return match ($GLOBALS['case']) {
            'return-error' => [],
            'false-string' => '0',
            default => 'yes',
        };
    }
}

function installDecoder(): void
{
    function &rawurldecode($path)
    {
        patternEvent('decode', $path);
        $GLOBALS['decoded'] = 'decoded:'.$path;

        return $GLOBALS['decoded'];
    }
}

class PatternBag extends ParameterBag
{
    public function get(string $key, mixed $default = null): mixed
    {
        patternEvent('get', $key);
        if ('declare-get' === $GLOBALS['case'] && 'first' === $key) {
            installPattern();
        }

        return match ($key) {
            'missing' => null,
            'object' => new \stdClass(),
            default => $key.'-value',
        };
    }

    public function all(?string $key = null): array
    {
        patternEvent('attributes');

        return ['route' => 'original'];
    }
}

class PatternRequest extends Request
{
    public string $verb = 'GET';

    public function __construct()
    {
        $this->attributes = new PatternBag();
    }

    public function &getMethod(): string
    {
        patternEvent('method');
        if ('expression-declare' === $GLOBALS['case']) {
            installDecoder();
        }

        return $this->verb;
    }

    public function getHost(): string
    {
        patternEvent('host');
        $GLOBALS['decoded'] = 'later';

        return 'HOST';
    }

    public function getPathInfo(): string
    {
        patternEvent('path');
        $this->verb = 'POST';

        return '/a+%2B%0Ab';
    }

    public function getClientIp(): ?string
    {
        patternEvent('ip');

        return '192.0.2.1';
    }
}

class PatternValue implements \Stringable
{
    public function __toString(): string
    {
        patternEvent('cast');
        if ('declare-cast' === $GLOBALS['case']) {
            installPattern();
        }

        return 'value$';
    }
}

class PatternLanguage extends ExpressionLanguage
{
    public function __construct()
    {
    }

    public function evaluate(Expression|string $expression, array $values = []): mixed
    {
        $values['request'] = $values['request'] === $GLOBALS['request'];
        patternEvent('evaluate', [$expression, $values]);

        return match ($GLOBALS['case']) {
            'expression-null' => null,
            'expression-array' => [],
            default => '0',
        };
    }
}

$request = new PatternRequest();
set_error_handler(static function (int $level, string $message) {
    patternEvent('warning', [$level, $message]);

    return true;
});
try {
    switch ($case) {
        case 'attributes':
        case 'get-error':
        case 'cast-error':
        case 'preg-error':
            installPattern();
            $result[] = (new AttributesRequestMatcher([12 => new PatternValue(), 'x' => 'end']))->matches($request);
            break;

        case 'declare-get':
        case 'declare-cast':
            $result[] = (new AttributesRequestMatcher(['first' => new PatternValue()]))->matches($request);
            $result[] = (new AttributesRequestMatcher(['second' => 'miss']))->matches($request);
            break;

        case 'warm':
        case 'cold':
            $result[] = (new AttributesRequestMatcher(['warm' === $case ? 'first' : 'missing' => 'value']))->matches($request);
            installPattern();
            $result[] = (new AttributesRequestMatcher(['second' => 'miss']))->matches($request);
            $result[] = (new HostRequestMatcher('miss'))->matches($request);
            break;

        case 'attribute-invalid':
        case 'warning-error':
            $result[] = (new AttributesRequestMatcher(['first' => '[', 'ignored' => '.']))->matches($request);
            $result[] = preg_last_error();
            break;

        case 'non-string':
            $result[] = (new AttributesRequestMatcher(['object' => new PatternValue(), 'ignored' => '.']))->matches($request);
            break;

        case 'early-exit':
            $result[] = (new AttributesRequestMatcher(['x' => 'no', 'ignored' => new PatternValue()]))->matches($request);
            break;

        case 'attribute-array':
            $result[] = (new AttributesRequestMatcher(['x' => []]))->matches($request);
            break;

        case 'host':
        case 'false-string':
        case 'return-error':
            installPattern();
            $result[] = (new HostRequestMatcher('Host'))->matches($request);
            break;

        case 'path':
            installPattern();
            installDecoder();
            $result[] = (new PathRequestMatcher('^/path$'))->matches($request);
            break;

        case 'host-reference':
        case 'path-reference':
        case 'attribute-reference':
            function preg_match(&$pattern, $subject)
            {
                patternEvent('unexpected');

                return true;
            }
            $matcher = match ($case) {
                'host-reference' => new HostRequestMatcher('h'),
                'path-reference' => new PathRequestMatcher('p'),
                default => new AttributesRequestMatcher(['a' => 'x']),
            };
            $result[] = $matcher->matches($request);
            break;

        case 'invalid':
            $result[] = (new HostRequestMatcher('['))->matches($request);
            $result[] = (new PathRequestMatcher('('))->matches($request);
            break;

        case 'expression-warm':
        case 'expression-declare':
            $matcher = new ExpressionRequestMatcher(new PatternLanguage(), 'late');
            $result[] = $matcher->matches($request);
            if ('expression-warm' === $case) {
                installDecoder();
                $result[] = $matcher->matches($request);
                $result[] = (new PathRequestMatcher('^decoded:'))->matches($request);
            }
            break;

        case 'expression':
        case 'expression-array':
        case 'expression-null':
        case 'method-error':
        case 'path-error':
        case 'decode-error':
        case 'host-error':
        case 'ip-error':
        case 'attributes-error':
        case 'evaluate-error':
            installDecoder();
            $result[] = (new ExpressionRequestMatcher(new PatternLanguage(), 'test'))->matches($request);
            break;

        case 'recovery':
            $result[] = (new AttributesRequestMatcher(['first' => new PatternValue()]))->matches($request);
            $result[] = (new HostRequestMatcher('^host$'))->matches($request);
            $result[] = (new PathRequestMatcher('^/a\+\+.b$'))->matches($request);
            $result[] = (new ExpressionRequestMatcher(new PatternLanguage(), 'ok'))->matches($request);
            break;

        default:
            throw new \LogicException('Unknown pattern case.');
    }
} catch (\Throwable $caught) {
    $error = [$caught::class, $caught->getMessage(), $caught === $failure];
} finally {
    restore_error_handler();
}
$native = \extension_loaded('symfony_rust');
$sensitive = true;
if ($native) {
    foreach (['pattern', 'attributes', 'context'] as $name) {
        $sensitive = $sensitive && 1 === \count((new \ReflectionFunction('symfony_rust_matcher_'.$name))->getParameters()[0]->getAttributes(\SensitiveParameter::class));
    }
}
$output = ['native' => $native, 'sensitive' => $sensitive, 'routes' => array_keys($routes), 'result' => $result, 'events' => $events, 'error' => $error, 'alias' => $alias ?? null, 'decoded' => $decoded ?? null];
if (!$cli) {
    $output += ['pid' => getmypid(), 'authoritative' => $loader->isClassMapAuthoritative()];
}
echo json_encode($output, \JSON_THROW_ON_ERROR);
