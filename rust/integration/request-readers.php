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

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}
$internal = $native && !ini_get('opcache.preload');
foreach ([
    'getMethod', 'getRealMethod', 'isMethod', 'isMethodSafe', 'isMethodIdempotent', 'isMethodCacheable',
    'getPathInfo', 'getRequestUri', 'getBasePath', 'getLanguages', 'getEncodings', 'getCharsets', 'getAcceptableContentTypes',
] as $name) {
    $method = new ReflectionMethod(Request::class, $name);
    if ($method->isInternal() !== $internal || Request::class !== $method->getDeclaringClass()->getName()
        || ('isMethod' === $name ? 1 : 0) !== $method->getNumberOfRequiredParameters()) {
        throw new LogicException('Unexpected request reader '.$name);
    }
}
for ($i = 0; $i < 2; ++$i) {
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestReadMethods.php';
}

$request = new Request();
$language = new ReflectionProperty(Request::class, 'languages');
$path = new ReflectionProperty(Request::class, 'pathInfo');
$prepare = $request->getRequestUri(...);
for ($i = 0; $i < 4096; ++$i) {
    $post = (bool) ($i & 1);
    $uri = '/a%20b/'.$i;
    $request->initialize(server: [
        'REQUEST_URI' => $uri.'?q=test',
        'REQUEST_METHOD' => $post ? 'post' : 'query',
        'HTTP_X_HTTP_METHOD_OVERRIDE' => 'put',
        'HTTP_ACCEPT_LANGUAGE' => $post ? 'en-US' : 'fr-CA',
        'HTTP_ACCEPT_CHARSET' => 'utf-8',
        'HTTP_ACCEPT_ENCODING' => $post ? 'br' : 'gzip',
        'HTTP_ACCEPT' => 'text/html, text/plain;q=0.1',
    ]);
    if (!$request->isMethod(method: $post ? 'pUt' : 'qUeRy') || !$request->isMethodIdempotent()
        || $post === $request->isMethodSafe() || $post === $request->isMethodCacheable()
        || ($post ? 'PUT' : 'QUERY') !== $request->getMethod() || ($post ? 'POST' : 'QUERY') !== $request->getRealMethod()
        || $uri.'?q=test' !== $prepare() || $uri !== $request->getPathInfo() || '' !== $request->getBasePath()
        || ['utf-8'] !== $request->getCharsets() || [$post ? 'br' : 'gzip'] !== $request->getEncodings()
        || [$post ? 'en_US' : 'fr_CA'] !== $request->getLanguages() || ['text/html', 'text/plain'] !== $request->getAcceptableContentTypes()) {
        throw new LogicException('Unexpected request reader result.');
    }

    $language->setValue($request, [2 => (string) $i]);
    $path->setValue($request, '');
    if ([2 => (string) $i] !== $request->getLanguages() || '' !== $request->getPathInfo()) {
        throw new LogicException('A request reader returned stale data.');
    }
}
