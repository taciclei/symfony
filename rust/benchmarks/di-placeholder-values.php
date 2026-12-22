<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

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
foreach ([ValidateEnvPlaceholdersPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_placeholder_values')) {
    throw new LogicException('Missing placeholder value builder.');
}

final class BenchmarkPlaceholderExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        throw new LogicException('Validation should not load the extension.');
    }
}

$results = [];
$pass = new ValidateEnvPlaceholdersPass();
$storage = new ReflectionProperty(BaseNode::class, 'placeholders');
foreach (['raw', 'typed', 'default', 'nested', 'mixed'] as $kind) {
    foreach ([1, 16, 256] as $size) {
        $builder = new ContainerBuilder();
        $builder->registerExtension(new BenchmarkPlaceholderExtension());
        $bag = $builder->getParameterBag();
        $bag->add(['flag' => true, 'number' => 42, 'items' => [2, 3]]);
        if ('mixed' === $kind) {
            $bag->set('env(NAME_0)', null);
        }
        $bag->setProvidedTypes(['custom' => ['string', 'float', 'bool', 'BackedEnum']]);
        $expected = [];
        for ($i = 0; $i < $size; ++$i) {
            $case = 'mixed' === $kind ? ['raw', 'typed', 'default', 'nested'][$i % 4] : $kind;
            [$prefix, $values] = match ($case) {
                'raw' => ['', ['string' => 'mixed' === $kind && !$i ? null : '']],
                'typed' => ['custom:', ['string' => '', 'float' => 0.0, 'bool' => false, 'BackedEnum' => null]],
                'default' => ['default:flag:', ['bool' => true, 'string' => '']],
                'nested' => ['default:items:default:number:default:flag:custom:', ['array' => [2, 3], 'int' => 42, 'bool' => false, 'string' => '', 'float' => 0.0, 'BackedEnum' => null]],
            };
            $expected[$bag->get('env('.$prefix.'NAME_'.$i.')')] = $values;
        }

        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($i = 0; $i < $count; ++$i) {
            BaseNode::resetPlaceholders();
            $start = hrtime(true);
            $pass->process($builder);
            $elapsed += hrtime(true) - $start;
            if ($storage->getValue() !== $expected) {
                throw new LogicException('Incorrect placeholder values for '.$kind);
            }
        }
        $results['placeholders '.$kind.' '.$size] = $elapsed / $count;
    }
}
BaseNode::resetPlaceholders();

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
