<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
Request::setFactory(static fn (...$arguments) => new class(...$arguments) extends Request {
    public static array $frames = [];

    protected static function initializeFormats(): void
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        parent::initializeFormats();
    }

    public function getRequestFormat(?string $default = 'html'): ?string
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getRequestFormat($default);
    }

    public function getLanguages(): array
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getLanguages();
    }

    public function isSecure(): bool
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::isSecure();
    }
});
$request = Request::createFromGlobals();
Request::setFactory(null);
$headers = new class($request->headers->all()) extends HeaderBag {
    public array $frames = [];

    public function get(string $key, ?string $default = null): ?string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::get($key, $default);
    }

    public function hasCacheControlDirective(string $key): bool
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::hasCacheControlDirective($key);
    }
};
(new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
$formats = new ReflectionProperty(Request::class, 'formats');
$initial = $formats->getValue();
$missing = $request->getFormat('application/custom');
$formats->setValue(null, null);
$mime = $request->getMimeType('json');
$formats->setValue(null, null);
$request->setFormat('custom', 'application/custom');
$format = $request->getPreferredFormat('fallback');
$safe = $request->preferSafeContent();
$values = [
    $initial, $missing, $mime, $format, $request->getLanguages(),
    $request->getPreferredLanguage(['fr_CA', 'fr_Latn_BE', 'zh_TW', 'en']),
    $request->getCharsets(), $request->getEncodings(), $safe, $request->isNoCache(),
];
$request->headers->set('Accept', 'text/plain');
$request->headers->set('Prefer', 'changed');
$values[] = $request->getPreferredFormat('changed');
$values[] = $request->preferSafeContent();
$paths = [];
foreach (['format', 'mime', 'set_format', 'preferred_format', 'languages', 'preferred_language', 'accept_values', 'safe_content', 'no_cache'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_request_'.$operation, [...$headers->frames, ...$request::$frames], true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'paths' => $paths,
    'authoritative' => $loader->isClassMapAuthoritative(), 'values' => $values,
], \JSON_THROW_ON_ERROR);
