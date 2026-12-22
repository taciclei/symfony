<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([RegisterEnvVarProcessorsPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_processor_types')) {
    throw new LogicException('Missing processor type parser.');
}

final class BenchmarkTypeProvider implements EnvVarProcessorInterface
{
    public static array $types;

    public static function getProvidedTypes(): array
    {
        return self::$types;
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): mixed
    {
        throw new LogicException('Unexpected value lookup.');
    }
}

$results = [];
$pass = new RegisterEnvVarProcessorsPass();
$defaults = EnvVarProcessor::getProvidedTypes();
foreach (['plain', 'defaults', 'single', 'override', 'builtins', 'invalid', 'scalar', 'union', 'compile'] as $kind) {
    $sizes = match ($kind) {
        'scalar', 'union' => [4, 64, 256],
        'compile' => [0, 4, 64],
        default => [0],
    };
    foreach ($sizes as $size) {
        $types = match ($kind) {
            'plain', 'defaults' => [],
            'single' => ['extra' => 'string'],
            'override' => ['default' => 'bool|float', 'base64' => 'int', '01' => 'BackedEnum'],
            'builtins' => $defaults,
            'invalid' => ['first' => 'bool', 'invalid' => 'int|bad'],
            default => $size ? array_fill_keys(array_map(static fn ($i) => 'custom.'.$i, range(1, $size)), 'scalar' === $kind ? 'bool' : 'array|int|string|bool') : [],
        };
        BenchmarkTypeProvider::$types = $types;
        $expected = array_map(static fn ($type) => explode('|', $type), $types + $defaults);
        $count = match ($kind) {
            'plain', 'defaults' => $iterations,
            'compile' => max(4, intdiv($iterations, 256)),
            default => max(8, intdiv($iterations, 8 + $size)),
        };
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            $builder = new ContainerBuilder('plain' === $kind ? new ParameterBag() : null);
            $bag = $builder->getParameterBag();
            if ($types) {
                $builder->register('processor', BenchmarkTypeProvider::class)->addTag('container.env_var_processor');
            }
            $start = hrtime(true);
            if ('compile' === $kind) {
                $builder->compile();
            } else {
                try {
                    $pass->process($builder);
                } catch (InvalidArgumentException $e) {
                    $elapsed += hrtime(true) - $start;
                    if ('invalid' !== $kind || !str_contains($e->getMessage(), 'Invalid type "bad"') || $bag->getProvidedTypes()) {
                        throw $e;
                    }
                    continue;
                }
            }
            $duration = hrtime(true) - $start;
            $elapsed += $duration;
            if ('compile' === $kind && !$size && !$i) {
                $first = $duration;
            }
            if ('plain' !== $kind && $bag->getProvidedTypes() !== $expected) {
                throw new LogicException('Incorrect prefix list for '.$kind);
            }
            if ('invalid' === $kind || (bool) $types !== $builder->has('container.env_var_processors_locator')) {
                throw new LogicException('Incorrect processor locator for '.$kind);
            }
        }
        if ('compile' === $kind && !$size) {
            $results['processors first compile'] = $first;
            $results['processors repeated compile'] = ($elapsed - $first) / ($count - 1);
        }
        $results['processors '.$kind.($size || 'compile' === $kind ? ' '.$size : '')] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
