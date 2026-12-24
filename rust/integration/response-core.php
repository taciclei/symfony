<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$initialMime = ini_get('default_mimetype');
$case = (int) $_SERVER['HTTP_X_CASE'];
$secure = in_array($case, [5, 6], true);
$request = Request::create(($secure ? 'https' : 'http').'://example.test/', 1 === $case ? 'HEAD' : 'GET');
$request->server->set('SERVER_PROTOCOL', 7 === $case ? 'HTTP/1.0' : 'HTTP/1.1');
$request->server->set('HTTP_USER_AGENT', 5 === $case ? 'MSIE 8.0;' : 'msie 11.0;');
$headers = new class(['Content-Type' => 'text/plain', 'Content-Length' => '4', 'Location' => '/next', 'Cache-Control' => 7 === $case ? 'no-cache, private' : 'private', 'Preference-Applied' => 'safe']) extends ResponseHeaderBag {
    public array $frames = [];

    public function get(string $key, ?string $default = null): ?string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::get($key, $default);
    }
};
if ($secure) {
    $headers->set('Content-Disposition', 'attachment');
}
$response = new class('body', 200, $headers) extends Response {
    public array $frames = [];
    protected int $statusCode {
        get {
            $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

            return $this->statusCode;
        }
    }

    public function setContent(?string $content): static
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::setContent($content);
    }

    public function isInvalid(): bool
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::isInvalid();
    }

    public function getContent(): string|false
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getContent();
    }

    public function setVary(string|array $headers, bool $replace = true): static
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::setVary($headers, $replace);
    }
};
try {
    $response->setStatusCode(99);
} catch (InvalidArgumentException $error) {
    $invalid = [$error->getMessage(), $response->getStatusCode(), (new ReflectionProperty(Response::class, 'statusText'))->getValue($response)];
}
$response->setStatusCode([200, 200, 204, 205, 301, 200, 200, 200][$case]);
$cookie = Cookie::create('probe', 'value');
$headers->setCookie($cookie);
$response->setContentSafe(0 === $case % 2);
$response->prepare($request);
$rendered = (string) $response;
$redirect = $response->isRedirect('/next');
$frames = array_merge($response->frames, $headers->frames);
$paths = [];
foreach (['initialize', 'status', 'matches', 'prepare', 'ie', 'render', 'safe'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_http_response_'.$operation, $frames, true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'initial_mime' => $initialMime, 'mime' => ini_get('default_mimetype'), 'invalid' => $invalid,
    'status' => $response->getStatusCode(), 'version' => $response->getProtocolVersion(), 'content' => $response->getContent(),
    'type' => $headers->get('Content-Type'), 'length' => $headers->get('Content-Length'), 'cache' => $headers->get('Cache-Control'),
    'pragma' => $headers->get('pragma'), 'expires' => $headers->get('expires'),
    'safe' => $headers->get('Preference-Applied'), 'vary' => $response->getVary(), 'secure' => $cookie->isSecure(), 'redirect' => $redirect,
    'render' => [str_starts_with($rendered, 'HTTP/'.$response->getProtocolVersion().' '.$response->getStatusCode().' '), str_ends_with($rendered, "\r\n\r\n".$response->getContent())],
], \JSON_THROW_ON_ERROR);
