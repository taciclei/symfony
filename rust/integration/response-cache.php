<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$case = (int) $_SERVER['HTTP_X_CASE'];
$headers = new class(['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Age' => '10', 'Content-Type' => 'text/plain', 'Content-Length' => '4']) extends ResponseHeaderBag {
    public array $frames = [];

    public function get(string $key, ?string $default = null): ?string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::get($key, $default);
    }

    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        parent::set($key, $values, $replace);
    }

    public function getCacheControlDirective(string $key): bool|string|null
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getCacheControlDirective($key);
    }

    public function all(?string $key = null): array
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::all($key);
    }
};
$response = new class('body', 200, $headers) extends Response {
    public array $frames = [];

    public function setEtag(?string $etag, bool $weak = false): static
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::setEtag($etag, $weak);
    }

    public function getEtag(): ?string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getEtag();
    }
};
$response->setCache(['max_age' => 60, 's_maxage' => 90, 'private' => false, 'etag' => 'tag', 'last_modified' => new DateTimeImmutable('2015-10-20 07:28:00 UTC')]);
$response->setClientTtl(50)->setTtl(80);
$response->setVary(['Accept-Encoding, Accept', 'Accept']);
$before = [$response->getMaxAge(), $response->getAge(), $response->getTtl(), $response->isCacheable(), $response->isFresh()];
$vary = $response->getVary();
$request = Request::create('/', 2 === $case ? 'HEAD' : (3 === $case ? 'POST' : 'GET'));
$etag = ['W/"tag"', '"other"', '*', '"tag"', null, '"other"', '"other"', null][$case];
if (null !== $etag) {
    $request->headers->set('If-None-Match', $etag);
}
$request->headers->set('If-Modified-Since', 7 === $case ? 'invalid date' : 'Wed, 21 Oct 2015 07:28:00 GMT');
if (6 === $case) {
    $response->setEtag(null);
}
$matched = $response->isNotModified($request);
if (7 === $case) {
    $response->expire();
}
$after = [$response->getStatusCode(), $response->getContent(), $response->getAge(), $response->getTtl(), $response->isCacheable(), $response->isFresh(), $response->headers->has('Last-Modified')];
$frames = array_merge($response->frames, $headers->frames);
$paths = [];
foreach (['cache_options', 'cache_test', 'cache_change', 'etag', 'ttl', 'set_ttl', 'age', 'max_age', 'date', 'vary'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_http_response_'.$operation, $frames, true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'before' => $before, 'vary' => $vary, 'matched' => $matched, 'after' => $after,
], \JSON_THROW_ON_ERROR);
