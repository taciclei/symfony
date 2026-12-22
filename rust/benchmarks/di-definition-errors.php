<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\DefinitionErrorExceptionPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ServiceException;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([DefinitionErrorExceptionPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_definition_errors')) {
    throw new LogicException('Missing definition error support.');
}

$results = [];
$pass = new DefinitionErrorExceptionPass();
foreach (['plain', 'chain', 'tagged', 'runtime', 'uninitialized', 'cycle', 'nested', 'mixed', 'wrapper', 'strict'] as $kind) {
    $blocking = in_array($kind, ['mixed', 'wrapper', 'strict'], true);
    foreach ([1, 8, 64] as $size) {
        $container = new ContainerBuilder();
        $target = $container->register('target');
        if ('nested' === $kind) {
            $target->addArgument((new Definition())->addError('unavailable'));
        } elseif ('plain' !== $kind && 'chain' !== $kind) {
            $target->addError('unavailable');
        }
        if ('tagged' === $kind) {
            $target->addTag('container.error');
        }
        $previous = 'target';
        for ($i = 1; $i <= $size; ++$i) {
            $consumer = $container->register('consumer.'.$i);
            $behavior = $i < $size ? ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE : match ($kind) {
                'runtime', 'nested', 'mixed' => ContainerInterface::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE,
                'uninitialized' => ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE,
                default => ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE,
            };
            $reference = new Reference($previous, $behavior);
            if ('plain' !== $kind) {
                $consumer->addArgument('wrapper' === $kind ? new ServiceClosureArgument($reference) : $reference);
            }
            if ('mixed' === $kind && $i === $size) {
                $consumer->setProperty('required', new Reference($previous));
            }
            $previous = 'consumer.'.$i;
        }
        if ('cycle' === $kind) {
            $target->addArgument(new Reference($previous));
        }

        if ('rust' === $mode && symfony_rust_definition_errors($container->getDefinitions()) !== ($blocking ? [$previous, 'target', $target] : $previous)) {
            throw new LogicException('Incorrect native definition error result.');
        }

        $count = max(8, intdiv($iterations, $size));
        $failures = 0;
        $message = null;
        $start = hrtime(true);
        for ($round = 0; $round < $count; ++$round) {
            try {
                $pass->process($container);
            } catch (ServiceException $e) {
                ++$failures;
                $message = $e->getMessage();
            }
        }
        $results['definition error '.$kind.' '.$size] = (hrtime(true) - $start) / $count;
        if ($failures !== ($blocking ? $count : 0) || $message !== ($blocking ? 'unavailable' : null)) {
            throw new LogicException('Incorrect exception count or message.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
