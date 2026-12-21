<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\ResolveParameterPlaceHoldersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ParameterCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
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

foreach ([ParameterBag::class, FrozenParameterBag::class, EnvPlaceholderParameterBag::class, ContainerBuilder::class, ResolveParameterPlaceHoldersPass::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$parameters = [
    'host' => 'db.local',
    'port' => 3306,
    'enabled' => false,
    'nothing' => null,
    'server' => '%host%:%port%',
    'url' => 'tcp://%server%',
    'root' => '/var',
    'path' => '%root%/cache',
    'percent' => '100%%',
    'binary' => "x\0\xff",
    'one' => '%two%',
    'two' => '%one%',
];
$bag = new ParameterBag($parameters);
$environment = new EnvPlaceholderParameterBag($parameters);
$token = $environment->get('env(APP_VERSION)');
$frozen = new FrozenParameterBag(['percent' => '100%', 'host' => 'db.local']);
$cases = [
    'whole' => [$bag, '%host%', 'db.local'],
    'typed' => [$bag, '%port%', 3306],
    'false' => [$bag, '%enabled%', false],
    'null' => [$bag, '%nothing%', null],
    'single' => [$bag, '/%host%/', '/db.local/'],
    'pair' => [$bag, '%host%:%port%', 'db.local:3306'],
    'newline' => [$bag, "%port%\n", "3306\n"],
    'chain' => [$bag, '%url%', 'tcp://db.local:3306'],
    'escaped' => [$bag, '%%host%%/%%%host%%%', '%%host%%/%%db.local%%'],
    'repeated' => [$bag, str_repeat('%host%', 10), str_repeat('db.local', 10)],
    'template' => [$bag, '{% block body %} 50% of 100%', '{% block body %} 50% of 100%'],
    'binary' => [$bag, "\xff%binary%\0", "\xffx\0\xff\0"],
    'long' => [$bag, str_repeat('a', 4096).'%host%', str_repeat('a', 4096).'db.local'],
    'environment' => [$environment, '%env(APP_VERSION)%', $token],
    'frozen' => [$frozen, '%host%-%percent%', 'db.local-100%%'],
    'keys' => [$bag, ['%host%' => ['dsn' => '%url%', 'port' => '%port%']], ['db.local' => ['dsn' => 'tcp://db.local:3306', 'port' => 3306]]],
];
$results = [];
foreach (['plain' => 'Service', 'long plain' => str_repeat('a', 4096)] as $case => $input) {
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $value = $bag->resolveString($input);
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($value !== $input) {
        throw new LogicException('Plain string changed.');
    }
}
foreach ($cases as $case => [$owner, $input, $expected]) {
    $first = $owner->resolveValue($input);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $value = $owner->resolveValue($input);
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($first !== $expected || $value !== $expected) {
        throw new LogicException('Parameter mismatch for '.$case);
    }
}
foreach (['cycle' => '%one%', 'missing' => 'host=%missing%'] as $case => $input) {
    $failures = 0;
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        try {
            $bag->resolveValue($input);
        } catch (ParameterCircularReferenceException|ParameterNotFoundException $e) {
            ++$failures;
        }
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($failures !== $iterations + 100 || ('cycle' === $case) !== ($e instanceof ParameterCircularReferenceException)) {
        throw new LogicException('Unexpected resolution failure.');
    }
}

unset($parameters['one'], $parameters['two']);
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $resolved = new ParameterBag($parameters);
    $resolved->resolve();
}
$results['resolve bag'] = (hrtime(true) - $start) / $iterations;
if ('tcp://db.local:3306' !== $resolved->get('url') || '100%' !== $resolved->get('percent')) {
    throw new LogicException('Unexpected resolved bag.');
}

$iterations = max(10, intdiv($iterations, 50));
$pass = new ResolveParameterPlaceHoldersPass();
for ($i = -5; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $container = new ContainerBuilder(new EnvPlaceholderParameterBag($parameters));
    for ($j = 0; $j < 12; ++$j) {
        $definition = $container->register('client.'.$j, stdClass::class)
            ->setArguments(['%url%', '%host%:%port%', '%path%/client', '%port%']);
    }
    $pass->process($container);
}
$results['compiler pass'] = (hrtime(true) - $start) / $iterations;
if (['tcp://db.local:3306', 'db.local:3306', '/var/cache/client', 3306] !== $definition->getArguments()) {
    throw new LogicException('Unexpected compiled arguments.');
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
