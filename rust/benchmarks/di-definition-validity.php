<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CheckDefinitionValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([CheckDefinitionValidityPass::class, ContainerBuilder::class, Definition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$pass = new CheckDefinitionValidityPass();
$cases = ['private', 'public', 'abstract', 'synthetic', 'locator', 'errored', 'flat', 'nested', 'lists', 'mixed', 'batch'];
foreach ($cases as $case) {
    $container = new ContainerBuilder();
    $size = 'batch' === $case ? 128 : 8;
    $count = max(10, intdiv($iterations, $size));
    $kinds = ['private', 'public', 'abstract', 'synthetic', 'locator', 'errored', 'flat', 'nested', 'lists'];
    for ($index = 0; $index < $size; ++$index) {
        $type = match ($case) {
            'batch', 'mixed' => $kinds[$index % count($kinds)],
            default => $case,
        };
        $item = $container->register('sample.'.$index, stdClass::class);
        match ($type) {
            'public' => $item->setPublic(true),
            'abstract' => $item->setClass(null)->setAbstract(true),
            'synthetic' => $item->setClass(null)->setSynthetic(true),
            'locator' => $item->setClass(null)->addTag('container.service_locator'),
            'errored' => $item->setClass(null)->addError('Deferred service error'),
            'flat' => $item->addTag('registered', ['label' => 'name', 'priority' => $index, 'optional' => false, 'default' => null]),
            'nested' => $item->addTag('registered', ['group' => ['user' => ['labels' => ['red', 'green']], 'value' => 1.5]]),
            'lists' => $item->addTag('registered', ['values' => range(1, 16)])->addTag('registered', ['flag' => true])->addTag('other'),
            default => $item,
        };
    }
    $before = $container->getDefinitions();
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $pass->process($container);
    }
    $results['validity '.$case] = (hrtime(true) - $start) / $count;
    if ($before !== $container->getDefinitions() || $size + 1 !== count($before) || !$item instanceof Definition) {
        throw new LogicException('Unexpected definitions in '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
