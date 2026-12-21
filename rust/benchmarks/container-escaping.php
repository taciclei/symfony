<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([ParameterBag::class, FrozenParameterBag::class, EnvPlaceholderParameterBag::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$bag = new ParameterBag();
$frozen = new FrozenParameterBag();
$env = new EnvPlaceholderParameterBag();
$results = [];
$cases = [
    'empty' => [$bag, ''],
    'plain' => [$bag, 'service.id'],
    'single' => [$bag, '%'],
    'pair' => [$bag, '%%'],
    'odd' => [$bag, "%%%\xFF%\0%%%%%"],
    'host' => [$bag, 'tcp://%host%:%port%'],
    'frozen' => [$frozen, 'path/%%project%%/cache'],
    'env' => [$env, '%env(string:APP_NAME)%'],
    'literal' => [$bag, str_repeat('a', 4096)],
    'sparse' => [$bag, str_repeat('a', 3000).'%%'.str_repeat('b', 1094)],
    'run' => [$bag, str_repeat('%', 2048)],
    'dense' => [$bag, str_repeat('%a', 1024)],
    'many' => [$bag, str_repeat('%host%:', 96)],
    'pairs' => [$bag, str_repeat('%%ab', 256)],
    'list' => [$bag, ['%host%', '%port%', 'app', 42, false, null]],
    'map' => [$bag, ['%url%' => '%host%', 'args' => ['%path%', [5 => '%date%%', '%%', new stdClass()]]]],
    'inherited' => [$env, ['id' => ['%host%', '%port%', 'app'], 'dsn' => '%%env%%']],
];
foreach ($cases as $case => [$source, $input]) {
    $count = is_string($input) && strlen($input) > 100 ? max(10, intdiv($iterations, 12)) : $iterations;
    for ($i = -100; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $escaped = $source->escapeValue($input);
    }
    $results['escape '.$case] = (hrtime(true) - $start) / $count;

    for ($i = -100; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $unescaped = $source->unescapeValue($input);
    }
    $results['unescape '.$case] = (hrtime(true) - $start) / $count;
    if ($input !== $source->unescapeValue($escaped) || (is_string($input) && str_replace('%%', '%', $input) !== $unescaped)) {
        throw new LogicException('Unexpected quoting for '.$case);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
