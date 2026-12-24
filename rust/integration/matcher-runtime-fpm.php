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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IpsRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PortRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\QueryParameterRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\SchemeRequestMatcher;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$events = $routes = [];
function matcher_fpm_observe(string $name): void
{
    $GLOBALS['events'][] = $name;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_matcher_')) {
            $GLOBALS['routes'][substr($frame['function'], strlen('symfony_rust_matcher_'))] = true;
        }
    }
}
class MatcherFpmRequest extends Request
{
    public InputBag $query {
        get {
            matcher_fpm_observe('query');
            if ('error' === $GLOBALS['mode']) {
                throw new LogicException(message: 'query hook failed');
            }

            return $this->query;
        }
    }

    public function getMethod(): string
    {
        matcher_fpm_observe('method');

        return 'head' === $GLOBALS['mode'] ? 'HEAD' : parent::getMethod();
    }

    public function getScheme(): string
    {
        matcher_fpm_observe('scheme');

        return parent::getScheme();
    }

    public function getPort(): int|string|null
    {
        matcher_fpm_observe('port');

        return 'port' === $GLOBALS['mode'] ? '80' : parent::getPort();
    }

    public function getClientIp(): ?string
    {
        matcher_fpm_observe('ip');

        return parent::getClientIp();
    }
}
class MatcherFpmHeaders extends HeaderBag
{
    public function has(string $key): bool
    {
        matcher_fpm_observe('header');

        return parent::has($key);
    }
}
Request::setTrustedProxies('proxy' === $mode ? ['10.0.0.1'] : [], Request::HEADER_X_FORWARDED_FOR);
$request = new MatcherFpmRequest($_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER);
$request->headers = new MatcherFpmHeaders($request->headers->all());
$chain = new ChainRequestMatcher([
    new MethodRequestMatcher('GET'),
    new SchemeRequestMatcher('http'),
    new PortRequestMatcher(80),
    new HeaderRequestMatcher('x-required'),
    new QueryParameterRequestMatcher('present,0'),
    new IpsRequestMatcher('proxy' === $mode ? '192.0.2.0/24' : '127.0.0.1'),
]);
$events = $routes = [];
$error = $matched = null;
try {
    $matched = $chain->matches($request);
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    unset($exception);
}
$weak = WeakReference::create($request);
unset($chain, $request);
gc_collect_cycles();
$routes = array_keys($routes);
sort($routes);
http_response_code(null !== $error ? 500 : ($matched ? 200 : 403));
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'matched' => $matched, 'error' => $error, 'events' => $events, 'routes' => $routes, 'released' => null === $weak->get()], \JSON_THROW_ON_ERROR);
