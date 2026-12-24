<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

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

foreach ([PassConfig::class, CompilerPassInterface::class, ContainerBuilder::class, FileResource::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['public', 'custom', 'pairs'] as $case) {
    foreach ([4, 64] as $size) {
        $reference = new ContainerBuilder();
        $expected = [];
        $timing = 0;
        $count = max(3, intdiv($iterations, $size < 64 ? 32 : 128));
        for ($round = -1; $round < $count; ++$round) {
            $builder = new ContainerBuilder();
            if ('custom' === $case) {
                $custom = new class implements CompilerPassInterface {
                    public function process(ContainerBuilder $container): void
                    {
                        $container->setParameter('app.count', count($container->getDefinitions()));
                    }
                };
                $builder->addCompilerPass($custom);
                if ($round < 0) {
                    $reference->addObjectResource($custom);
                }
            }
            for ($i = 0; $i < $size; ++$i) {
                if ('pairs' === $case) {
                    $builder->register('line.'.$i, stdClass::class)->setShared(false)->addTag('container.do_not_inline');
                    $builder->register('page.'.$i, ArrayObject::class)->setPublic(true)->setShared(false)->setArguments([new Reference('line.'.$i)]);
                    ++$i;
                } else {
                    $builder->register('page.'.$i, stdClass::class)->setPublic(true);
                }
            }

            if ($round < 0) {
                foreach ($builder->getCompilerPassConfig()->getPasses() as $pass) {
                    $reference->addObjectResource($pass);
                }
                $expected = array_map('strval', $reference->getResources());
                if (!$expected || !in_array((new ReflectionClass(CompilerPassInterface::class))->getFileName(), $expected, true)) {
                    throw new LogicException('Expected compiler source files.');
                }
            }
            $start = hrtime(true);
            $builder->compile();
            $duration = hrtime(true) - $start;
            if ($round >= 0) {
                $timing += $duration;
            }
            $resources = array_map('strval', $builder->getResources());
            if (array_values(array_intersect($resources, $expected)) !== $expected
                || !$builder->hasDefinition('page.0')
                || ('custom' === $case && $size + 1 !== $builder->getParameter('app.count'))
                || ('pairs' === $case && !$builder->hasDefinition('line.0'))
            ) {
                throw new LogicException('Unexpected compiler resources or services for '.$case.'.');
            }
        }
        $results[$case.' '.$size] = $timing / $count;
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
