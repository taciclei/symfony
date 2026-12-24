<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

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
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class, PhpDumper::class] as $class) {
    if (PhpDumper::class !== $class && $preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_container_header')) {
    throw new LogicException('Missing native container header.');
}

$setup = Closure::bind(static function ($dumper, $layout) {
    $dumper->asFiles = 'single' !== $layout;
    $dumper->inlineFactories = 'inline' === $layout;
    $dumper->targetDirRegex = 'target' === $layout ? '#^/app/#' : null;
}, null, PhpDumper::class);
$render = Closure::bind(static fn ($d) => $d->startClass('Catalog', 'Container', false), null, PhpDumper::class);
$template = <<<'PHP'
        private const DEPRECATED_PARAMETERS = [];

        private const NONEMPTY_PARAMETERS = [];

        protected $parameters = [];

        public function __construct()
        {

    PHP;

$results = [];
foreach (['empty', 'deprecated', 'required', 'both', 'escaped', 'lines', 'tokens', 'eight', 'large'] as $kind) {
    $size = match ($kind) {
        'empty' => 0,
        'eight' => 8,
        'large' => 64,
        default => 1,
    };
    $builder = new ContainerBuilder();
    for ($i = $size - 1; $i >= 0; --$i) {
        $key = 'item.'.$i;
        $message = match ($kind) {
            'escaped' => "Shop\\Owner's %s",
            'lines' => "Line %s\nnext\0value",
            'tokens' => 'Replace __construct() and $parameters = [] for %s',
            default => 'Please update %s.',
        };
        $builder->setParameter($key, 'sku'.$i);
        if ('required' !== $kind) {
            $builder->deprecateParameter($key, 'shop/catalog', '1.0', $message);
        }
        if ('deprecated' !== $kind) {
            $builder->parameterCannotBeEmpty($key, $message);
        }
    }
    $builder->register('controller', stdClass::class)->setPublic(true);
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $dumper->dump(['namespace' => 'App', 'debug' => false, 'build_time' => 1]);
    foreach (['single', 'files', 'inline', 'target'] as $layout) {
        $setup($dumper, $layout);
        $expected = $render($dumper);
        if ('rust' === $mode) {
            $bindings = (new ReflectionMethod($dumper, 'startClass'))->getStaticVariables()['bound'];
            $header = symfony_rust_container_header($dumper, $template, $bindings);
            if (!is_string($header) || '' === $header || !str_contains($expected, $header)) {
                throw new LogicException('Unexpected header for '.$kind.' '.$layout);
            }
        }
        $count = max(1, intdiv($iterations, 1 + $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = $render($dumper);
        }
        $results['header '.$kind.' '.$layout] = (hrtime(true) - $start) / $count;
        if ($expected !== $code || ('target' === $layout) !== str_contains($code, 'protected $targetDir;')) {
            throw new LogicException('Unexpected repeated header.');
        }
    }
}

foreach ([0, 1, 8, 64] as $size) {
    $container = new ContainerBuilder();
    for ($i = $size - 1; $i >= 0; --$i) {
        $key = 'item.'.$i;
        $container->setParameter($key, 'product');
        $container->deprecateParameter($key, 'vendor/catalog', '1.2');
        $container->parameterCannotBeEmpty($key, 'Please supply a value for "%s".');
    }
    $container->register('controller', stdClass::class)->setPublic(true);
    $container->compile();
    $count = max(1, intdiv($iterations, 32 + 4 * $size));
    foreach (['single', 'files', 'target'] as $layout) {
        $options = ['as_files' => 'single' !== $layout, 'debug' => false, 'build_time' => 1];
        if ('target' === $layout) {
            $options['file'] = __DIR__.'/Catalog.php';
        }
        $expected = (new PhpDumper($container))->dump($options);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $code = (new PhpDumper($container))->dump($options);
        }
        $results['container dump '.$size.' '.$layout] = (hrtime(true) - $start) / $count;
        $source = implode('', (array) $code);
        if ($expected !== $code || (bool) $size !== str_contains($source, 'private const NONEMPTY_PARAMETERS')
            || ('target' === $layout) !== str_contains($source, 'protected $targetDir;')
        ) {
            throw new LogicException('Unexpected container layout.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
