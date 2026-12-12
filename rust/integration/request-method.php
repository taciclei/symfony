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

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$case = (int) $_SERVER['HTTP_X_CASE'];
Request::setAllowedHttpMethodOverride(match ($case) {
    4 => ['PUT'], 5 => ['CUSTOM'], 7 => [], default => null
});
if (2 !== $case) {
    Request::enableHttpMethodParameterOverride();
}
Request::setFactory(static fn (...$arguments) => new class(...$arguments) extends Request {
    public bool $methodNative = false;
    public static bool $publicationNative = false;
    protected ?string $method = null {
        set {
            $this->methodNative = in_array('symfony_rust_request_method', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
            $this->method = $value;
        }
    }

    public static function normalizeQueryString(?string $qs): string
    {
        self::$publicationNative = in_array('symfony_rust_request_publish', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

        return parent::normalizeQueryString($qs);
    }
});
$request = Request::createFromGlobals();
Request::setFactory(null);
$request->headers->set('X-Test', ['one', 'two']);
$_FILES = ['marker' => 'untouched'];
$error = null;
try {
    $method = $request->getMethod();
} catch (Throwable $caught) {
    $error = [$caught::class, $caught->getMessage()];
    $method = $request->getMethod();
}
$real = $request->getRealMethod();
$predicates = [$request->isMethodSafe(), $request->isMethodIdempotent(), $request->isMethodCacheable()];
$request->overrideGlobals();
echo json_encode([
    'pid' => getmypid(),
    'native' => extension_loaded('symfony_rust'),
    'method_native' => $request->methodNative,
    'publication_native' => $request::$publicationNative,
    'authoritative' => $loader->isClassMapAuthoritative(),
    'method' => $method,
    'real' => $real,
    'predicates' => $predicates,
    'error' => $error,
    'request' => $_REQUEST,
    'files' => $_FILES,
    'query_string' => $_SERVER['QUERY_STRING'],
    'header' => $_SERVER['HTTP_X_TEST'],
    'content_type' => $_SERVER['CONTENT_TYPE'],
], \JSON_THROW_ON_ERROR);
