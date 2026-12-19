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

require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Request.php';
$mode = $argv[1];
$calls = $autoload = $paths = [];
$error = null;
spl_autoload_register(static function (string $class) use (&$autoload) { $autoload[] = $class; });
if ('absent' !== $mode) {
    class Locale
    {
        public static function setDefault(string $value): bool
        {
            global $calls, $mode, $paths;
            $calls[] = $value;
            $paths[] = in_array('symfony_rust_request_php_locale', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
            if ('exception' === $mode) {
                throw new RuntimeException('Locale failed.');
            }
            if ('error' === $mode) {
                throw new Error('Locale error.');
            }

            return true;
        }
    }
}
$request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
try {
    $request->setDefaultLocale('fr');
    $request->setLocale('en');
    $request->setDefaultLocale('de');
} catch (Throwable $failure) {
    $error = [$failure::class, $failure->getMessage()];
}
echo json_encode([
    'native' => extension_loaded('symfony_rust'), 'calls' => $calls, 'autoload' => $autoload,
    'paths' => $paths, 'locale' => $request->getLocale(), 'default' => $request->getDefaultLocale(), 'error' => $error,
], \JSON_THROW_ON_ERROR);
