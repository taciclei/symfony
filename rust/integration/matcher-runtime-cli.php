<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IpsRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\QueryParameterRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\SchemeRequestMatcher;

require $argv[2] ?? dirname(__DIR__, 2).'/vendor/autoload.php';
$case = $argv[1];
$events = $routes = $warnings = [];
$error = $result = null;
function matcher_cli_event(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_matcher_')) {
            $GLOBALS['routes'][substr($frame['function'], strlen('symfony_rust_matcher_'))] = true;
        }
    }
}
function matcher_cli_normalize(mixed $value): mixed
{
    if (is_string($value)) {
        return ['bytes' => bin2hex($value)];
    }
    if (is_array($value)) {
        return array_map(matcher_cli_normalize(...), $value);
    }

    return $value;
}
set_error_handler(static function (int $severity, string $message) {
    $GLOBALS['warnings'][] = [$severity, $message];

    return true;
});
class MatcherCliQuery extends Request
{
    public InputBag $query {
        get {
            matcher_cli_event('query');

            return $this->query;
        }
    }
}
class MatcherCliMethod extends Request
{
    public string $value = 'GET';

    public function &getMethod(): string
    {
        matcher_cli_event('method');

        return $this->value;
    }

    public function &getScheme(): string
    {
        matcher_cli_event('scheme');

        return $this->value;
    }

    public function &getClientIp(): ?string
    {
        matcher_cli_event('ip');

        return $this->value;
    }
}
class MatcherCliRule extends MethodRequestMatcher
{
    public int $reads = 0;

    public function __construct(private MatcherCliMethod $request, private bool $invalid)
    {
        parent::__construct([]);
        Closure::bind(function () { unset($this->methods); }, $this, MethodRequestMatcher::class)();
    }

    public function __get(string $name): mixed
    {
        matcher_cli_event('methods', ++$this->reads);
        if (1 === $this->reads) {
            return ['GET'];
        }
        $this->request->value = 'POST';

        return $this->invalid ? 'GET' : ['POST'];
    }
}
class MatcherCliChain extends ChainRequestMatcher
{
    public function __construct(public mixed $source)
    {
        parent::__construct([]);
        Closure::bind(function () { unset($this->matchers); }, $this, ChainRequestMatcher::class)();
    }

    public function __get(string $name): mixed
    {
        matcher_cli_event('source');

        return $this->source;
    }
}
$failure = new LogicException('matcher callback failed');
$observations = [];
try {
    if (str_starts_with($case, 'query-')) {
        $parameters = ['key'];
        if ('query-value-object' === $case) {
            $parameters = [new class implements Stringable {
                public function __toString(): string
                {
                    matcher_cli_event('string');

                    return 'key';
                }
            }];
        } elseif ('query-value-array' === $case) {
            $parameters = [[]];
        } elseif ('query-ref-orphan' === $case) {
            $temporary = 'key';
            $parameters = [&$temporary];
            unset($temporary);
        }
        $matcher = new QueryParameterRequestMatcher([]);
        (new ReflectionProperty($matcher, 'parameters'))->setValue($matcher, $parameters);
        $request = new MatcherCliQuery(['key' => true]);
        if ('query-late' === $case) {
            $observations['warm'] = $matcher->matches($request);
        }
        if (in_array($case, ['query-hook', 'query-hook-reference', 'query-hook-error', 'query-hook-object', 'query-late'], true)) {
            $references = 'query-hook-reference' === $case ? '&' : '';
            eval('namespace Symfony\\Component\\HttpFoundation\\RequestMatcher; function array_diff('.$references.'$left, '.$references.'$right) { \\matcher_cli_event("diff", [$left, $right]); if ("query-hook-reference" === $GLOBALS["case"]) { $GLOBALS["alias"] = &$left; $left[] = "hook"; } if ("query-hook-error" === $GLOBALS["case"]) { throw $GLOBALS["failure"]; } if ("query-hook-object" === $GLOBALS["case"]) { return new class { public function __destruct() { \\matcher_cli_event("result released"); } }; } return []; }');
        }
        $result = $matcher->matches($request);
        if (isset($alias)) {
            $alias[] = 'retained';
        }
        $stored = (new ReflectionProperty($matcher, 'parameters'))->getValue($matcher);
        $observations['reference'] = null !== ReflectionReference::fromArrayElement($stored, 0);
        $observations['parameters'] = array_map(static fn ($value) => is_object($value) ? $value::class : $value, $stored);
        if ('query-value-object' === $case) {
            $observations['parameters'] = ['Stringable'];
        }
    } elseif ('scheme-reference' === $case || 'ips-reference' === $case) {
        $request = new MatcherCliMethod();
        if ('scheme-reference' === $case) {
            $request->value = 'http';
            $matcher = new class($request) extends SchemeRequestMatcher {
                private int $reads = 0;

                public function __construct(private MatcherCliMethod $request)
                {
                    parent::__construct([]);
                    Closure::bind(function () { unset($this->schemes); }, $this, SchemeRequestMatcher::class)();
                }

                public function __get(string $name): mixed
                {
                    matcher_cli_event('schemes', ++$this->reads);
                    if (1 === $this->reads) {
                        return ['http'];
                    }
                    $this->request->value = 'https';

                    return ['https'];
                }
            };
        } else {
            $request->value = '127.0.0.1';
            $matcher = new class($request) extends IpsRequestMatcher {
                private int $reads = 0;

                public function __construct(private MatcherCliMethod $request)
                {
                    parent::__construct([]);
                    Closure::bind(function () { unset($this->ips); }, $this, IpsRequestMatcher::class)();
                }

                public function __get(string $name): mixed
                {
                    matcher_cli_event('ips', ++$this->reads);
                    if (1 === $this->reads) {
                        return ['127.0.0.1'];
                    }
                    $this->request->value = '192.0.2.1';

                    return ['192.0.2.1'];
                }
            };
        }
        $result = $matcher->matches($request);
        $observations['request'] = $request->value;
    } elseif (str_starts_with($case, 'member-')) {
        $request = new MatcherCliMethod();
        $matcher = new MatcherCliRule($request, 'member-invalid' === $case);
        $result = $matcher->matches($request);
        $observations['request'] = $request->value;
    } else {
        $request = new Request();
        if ('chain-invalid' === $case) {
            $source = [null];
        } elseif ('chain-object' === $case) {
            $source = new class {
                private mixed $hidden = null;
                public object $visible;

                public function __construct()
                {
                    $this->visible = new class {
                        public function matches(Request $request): bool
                        {
                            matcher_cli_event('visible');

                            return true;
                        }
                    };
                }
            };
        } elseif ('chain-warning' === $case) {
            $source = 123;
        } elseif ('chain-result-destruction' === $case || 'chain-result-error' === $case) {
            $source = [new class {
                public function matches(Request $request): mixed
                {
                    matcher_cli_event('matches');

                    return new class {
                        public function __destruct()
                        {
                            matcher_cli_event('result released');
                            if ('chain-result-error' === $GLOBALS['case']) {
                                throw $GLOBALS['failure'];
                            }
                        }
                    };
                }
            }];
        } elseif ('chain-next-error' === $case) {
            $source = (static function () {
                try {
                    yield new class {
                        public function matches(Request $request): bool
                        {
                            matcher_cli_event('matches');

                            return true;
                        }
                    };
                    throw $GLOBALS['failure'];
                } finally {
                    matcher_cli_event('generator released');
                }
            })();
        } else {
            throw new LogicException(message: 'Unknown scenario');
        }
        $matcher = new MatcherCliChain($source);
        $result = $matcher->matches($request);
    }
} catch (Throwable $caught) {
    $error = [$caught::class, preg_replace('/, called in .*/s', '', $caught->getMessage()), $caught === $failure];
}
restore_error_handler();
$routes = array_keys($routes);
sort($routes);
$sensitive = true;
if (extension_loaded('symfony_rust')) {
    foreach (['chain', 'member', 'port', 'headers', 'query', 'ips'] as $name) {
        $sensitive = $sensitive && 1 === count((new ReflectionFunction('symfony_rust_matcher_'.$name))->getParameters()[0]->getAttributes(SensitiveParameter::class));
    }
}
echo json_encode(['native' => extension_loaded('symfony_rust'), 'sensitive' => $sensitive, 'routes' => $routes, 'result' => $result, 'error' => matcher_cli_normalize($error), 'events' => matcher_cli_normalize($events), 'warnings' => matcher_cli_normalize($warnings), 'observations' => matcher_cli_normalize($observations)], \JSON_THROW_ON_ERROR);
