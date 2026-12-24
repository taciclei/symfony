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

$headers = [
    'HTTP_ACCEPT_LANGUAGE' => 'fr-CA, fr;q=0.9, en-US;q=0.8, en;q=0.6',
    'HTTP_PREFER' => 'safe',
    'HTTPS' => 'on',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    'HTTP_IF_NONE_MATCH' => '"one", W/"two", "three"',
    'HTTP_CACHE_CONTROL' => 'private, no-cache',
];
$script = ['HTTP_ACCEPT_LANGUAGE' => 'zh-Hant-TW, zh-Hans;q=0.8, en;q=0.6'];
$plain = new Request();
$rich = new Request(server: $headers);
$asian = new Request(server: $script);
$pragma = new Request(server: ['HTTP_PRAGMA' => 'no-cache']);
$cases = [
    'languagesCached' => [static fn () => $rich->getLanguages(), ['fr_CA', 'fr', 'en_US', 'en']],
    'languagesEmpty' => [static fn () => $plain->getLanguages(), []],
    'languageFirst' => [static fn () => $rich->getPreferredLanguage(), 'fr_CA'],
    'languageAbsent' => [static fn () => $plain->getPreferredLanguage(), null],
    'languageMatch' => [static fn () => $rich->getPreferredLanguage(['en', 'fr_CA']), 'fr_CA'],
    'languageParent' => [static fn () => $rich->getPreferredLanguage(['en', 'fr', 'de']), 'fr'],
    'languageRegion' => [static fn () => $rich->getPreferredLanguage(['en', 'fr_FR']), 'fr_FR'],
    'languageFallback' => [static fn () => $rich->getPreferredLanguage(['it_IT', 'de']), 'it_IT'],
    'languageDefault' => [static fn () => $plain->getPreferredLanguage(['fr-fr', 'en-GB']), 'fr_FR'],
    'languageScript' => [static fn () => $asian->getPreferredLanguage(['en', 'zh-Hant', 'zh-TW']), 'zh_Hant'],
    'languageScriptRegion' => [static fn () => $asian->getPreferredLanguage(['en', 'zh-TW']), 'zh_TW'],
    'languageNewEmpty' => [static fn () => (new Request())->getLanguages(), []],
    'languageNewList' => [static fn () => (new Request(server: $headers))->getLanguages(), ['fr_CA', 'fr', 'en_US', 'en']],
    'languageNewScript' => [static fn () => (new Request(server: $script))->getLanguages(), ['zh_Hant_TW', 'zh_Hans', 'en']],
    'languageNewChoice' => [static fn () => (new Request(server: $headers))->getPreferredLanguage(['en', 'fr']), 'fr'],
    'languageNewDuplicate' => [static fn () => (new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-CA,fr_CA,en']))->getLanguages(), [0 => 'fr_CA', 2 => 'en']],
    'languageNewIana' => [static fn () => (new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'i-cherokee,en-GB']))->getLanguages(), ['cherokee', 'en_GB']],
    'noCacheEmpty' => [static fn () => $plain->isNoCache(), false],
    'noCacheDirective' => [static fn () => $rich->isNoCache(), true],
    'noCachePragma' => [static fn () => $pragma->isNoCache(), true],
    'safeCached' => [static fn () => $rich->preferSafeContent(), true],
    'safePlainCached' => [static fn () => $plain->preferSafeContent(), false],
    'safeNew' => [static fn () => (new Request(server: $headers))->preferSafeContent(), true],
    'safeNewPlain' => [static fn () => (new Request())->preferSafeContent(), false],
    'xmlHttpEmpty' => [static fn () => $plain->isXmlHttpRequest(), false],
    'xmlHttpHeader' => [static fn () => $rich->isXmlHttpRequest(), true],
    'etagsEmpty' => [static fn () => $plain->getETags(), []],
    'etagsPresent' => [static fn () => $rich->getETags(), ['"one"', 'W/"two"', '"three"']],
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

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
