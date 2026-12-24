<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $backend, $scenario] = $argv;
$native = 'rust' === $backend;
if ($native !== \extension_loaded('symfony_rust') || !class_exists(Request::class)) {
    throw new \LogicException('Unexpected locale backend.');
}

$internal = $native && !\ini_get('opcache.preload');
if ($internal !== (new \ReflectionMethod(Request::class, 'setLocale'))->isInternal()) {
    throw new \LogicException('Unexpected locale method origin.');
}
require \dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestLocaleMethods.php';

final class ApplicationLocale
{
    public static string $last = 'en';

    public static function setDefault(string $locale): bool
    {
        self::$last = $locale;

        return true;
    }
}

$autoload = $calls = [];
spl_autoload_register(static function (string $class) use (&$autoload) {
    if ('Locale' === $class) {
        $autoload[] = $class;
    }
}, true, true);
$request = (new \ReflectionClass(Request::class))->newInstanceWithoutConstructor();
$late = 'late' === $scenario;
if ($late) {
    $request->setDefaultLocale('fr_CA');
    if ('fr_CA' !== $request->getLocale() || $autoload) {
        throw new \LogicException('A locale lookup triggered autoload.');
    }
}

if (!class_exists(\Locale::class, false)) {
    class_alias(ApplicationLocale::class, 'Locale');
}
if (\in_array($scenario, ['override', 'late'], true)) {
    function class_exists(string $class, bool $autoload = true): bool
    {
        global $calls;
        $calls[] = [$class, $autoload];

        return match (\count($calls)) {
            1 => false,
            2 => throw new \RuntimeException('Lookup failed.'),
            3 => true,
            default => throw new \Error('Lookup error.'),
        };
    }
} else {
    throw new \LogicException('Unknown locale scenario.');
}

$active = static fn () => \extension_loaded('intl') ? \Locale::getDefault() : ApplicationLocale::$last;
$before = $active();
$request->setDefaultLocale('pt_BR');
if ('pt_BR' !== $request->getDefaultLocale() || ($late ? 'pt_BR' : $before) !== $active()) {
    throw new \LogicException('The first lookup did not keep its original resolution.');
}
$request->setLocale('it_IT');
if ('it_IT' !== $request->getLocale() || ($late ? 'it_IT' : $before) !== $active()) {
    throw new \LogicException('The exception changed the explicit locale.');
}
$request->setDefaultLocale('nl_NL');
$request->setLocale('de_DE');
if ('de_DE' !== $active() || 'nl_NL' !== $request->getDefaultLocale()) {
    throw new \LogicException('Late locale registration or explicit precedence failed.');
}
$failure = null;
try {
    $request->setLocale('en_US');
} catch (\Error $e) {
    $failure = $e->getMessage();
}
if (($late ? null : 'Lookup error.') !== $failure || 'en_US' !== $request->getLocale()
    || ($late ? 'en_US' : 'de_DE') !== $active() || $autoload || ($late ? [] : array_fill(0, 4, ['Locale', false])) !== $calls) {
    throw new \LogicException('The lookup changed order or swallowed an error.');
}

echo "Locale dispatch passed.\n";
