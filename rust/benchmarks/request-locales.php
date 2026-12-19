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

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected Request source.');
}

$default = new Request();
$explicit = new Request();
$preserved = new Request();
$preserved->setLocale('it_IT');
$child = new class extends Request {
};
$inherited = new class extends Request {
};
$inherited->setLocale('fr_CA');
$alternating = new Request();
$pair = new Request();
$first = new Request();
$second = new Request();
$active = extension_loaded('intl') ? Locale::getDefault() : null;

$cases = [
    'localeSetDefault' => [static fn () => $default->setDefaultLocale('fr_CA'), null],
    'localeSetExplicit' => [static fn () => $explicit->setLocale('en_US'), null],
    'localeSetPreserved' => [static fn () => $preserved->setDefaultLocale('de_DE'), null],
    'localeChildDefault' => [static function () use ($child) {
        $child->setDefaultLocale('en_US');

        return $child->getLocale();
    }, 'en_US'],
    'localeChildPreserved' => [static function () use ($inherited) {
        $inherited->setDefaultLocale('zh_TW');

        return $inherited->getLocale();
    }, 'fr_CA'],
    'localeChildExplicit' => [static function () use ($inherited) {
        $inherited->setLocale('fr_CA');

        return $inherited->getLocale();
    }, 'fr_CA'],
    'localeChangingDefault' => [static function () use ($alternating) {
        $alternating->setDefaultLocale('en_US');
        $alternating->setDefaultLocale('fr_CA');

        return $alternating->getLocale();
    }, 'fr_CA'],
    'localeChangingExplicit' => [static function () use ($pair) {
        $pair->setLocale('de_DE');
        $pair->setLocale('it_IT');

        return $pair->getLocale();
    }, 'it_IT'],
    'localeTwoRequests' => [static function () use ($first, $second) {
        $first->setDefaultLocale('fr_CA');
        $second->setLocale('it_IT');
        $first->setDefaultLocale('fr_CA');

        return $first->getLocale();
    }, 'fr_CA'],
    'localeClone' => [static function () use ($preserved) {
        $copy = clone $preserved;
        $copy->setLocale('fr_CA');

        return $copy->getLocale();
    }, 'fr_CA'],
    'localeNewExplicit' => [static function () {
        $request = new Request();
        $request->setDefaultLocale('en_US');
        $request->setLocale('de_DE');
        $request->setDefaultLocale('fr_CA');

        return $request->getLocale();
    }, 'de_DE'],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

if ('fr_CA' !== $default->getDefaultLocale() || 'en_US' !== $explicit->getLocale() || 'it_IT' !== $preserved->getLocale()
    || 'de_DE' !== $preserved->getDefaultLocale() || 'zh_TW' !== $inherited->getDefaultLocale()
    || 'it_IT' !== $second->getLocale() || (null !== $active && 'de_DE' !== Locale::getDefault())) {
    throw new LogicException('Unexpected locale state after measurement.');
}
if (null !== $active) {
    Locale::setDefault($active);
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
