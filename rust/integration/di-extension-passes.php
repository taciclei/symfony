<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ExtensionCompilerPass;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ('override' === $phase) {
    if (function_exists('in_array')) {
        throw new LogicException('The override requires disable_functions=in_array.');
    }
    $GLOBALS['extensionChecks'] = 0;

    function in_array(mixed $needle, array $haystack, bool $strict = false): bool
    {
        if ($needle instanceof CompilerPassInterface) {
            ++$GLOBALS['extensionChecks'];

            return true;
        }

        return false !== array_search($needle, $haystack, $strict);
    }
}

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_extension_passes')) {
    throw new LogicException('Missing extension pass support.');
}

class LocalBundleExtension extends Extension implements CompilerPassInterface
{
    public int $calls = 0;

    public function __construct(private string $alias)
    {
    }

    public function getAlias(): string
    {
        return $this->alias;
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function process(ContainerBuilder $container): void
    {
        ++$this->calls;
    }
}

$pass = new ExtensionCompilerPass();
$builder = new ContainerBuilder();
$config = $builder->getCompilerPassConfig();
$original = $config->getPasses();
$builder->registerExtension($one = new LocalBundleExtension('first'));

if ('override' === $phase) {
    $pass->process($builder);
    if (1 !== $GLOBALS['extensionChecks'] || $one->calls || $native && null !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('The custom identity check must own the decision.');
    }
} elseif ('roots' === $phase) {
    if ($native && [$original, '1'] !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('Wrong single extension plan.');
    }
    $builder->registerExtension($two = new LocalBundleExtension('01'));
    $config->addPass($two, PassConfig::TYPE_REMOVE, -12);
    $config->addPass($two, PassConfig::TYPE_BEFORE_OPTIMIZATION, 5000);
    $builder->registerExtension($merge = new class extends MergeExtensionConfigurationPass implements ExtensionInterface {
        public function getAlias(): string
        {
            return 'merge';
        }

        public function load(array $configs, ContainerBuilder $container): void
        {
        }

        public function process(ContainerBuilder $container): void
        {
            throw new LogicException('The merge pass was scheduled twice.');
        }
    });
    $config->setMergePass($merge);
    if ($native && [$config->getPasses(), '100'] !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('The native snapshot must keep the merge pass and priority order.');
    }
    $pass->process($builder);
    $config->addPass($one);
    if ($native && [] !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('All extensions are explicitly scheduled.');
    }
    $pass->process($builder);
    if (1 !== $one->calls || $two->calls) {
        throw new LogicException('Incorrect extension dispatch.');
    }
    $config->setRemovingPasses([7 => $one]);
    if ($native && null !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('Sparse pass lists belong to PHP.');
    }
} elseif ('live' === $phase) {
    $reflection = new ReflectionClass(LocalBundleExtension::class);
    $lazy = $reflection->newLazyGhost(static function (): never {
        throw new LogicException('A scheduled lazy extension was initialized.');
    });
    $config->addPass($lazy);
    $map = new ReflectionProperty(ContainerBuilder::class, 'extensions');
    $map->setValue($builder, [$lazy, $one]);
    if ($native && [$config->getPasses(), '01'] !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('Wrong lazy extension selection.');
    }
    $pass->process($builder);
    if (1 !== $one->calls || !$reflection->isUninitializedLazyObject($lazy)) {
        throw new LogicException('Unexpected initialization.');
    }
    $map->setValue($builder, [&$one]);
    if ($native && null !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('A mutable slot must use PHP.');
    }

    $padding = [];
    for ($i = 0; $i < 4096; ++$i) {
        $padding[] = new stdClass();
    }
    $distant = new LocalBundleExtension('far');
    $config->addPass($distant);
    $map->setValue($builder, [$one, $distant, clone $distant]);
    if ($native && [$config->getPasses(), '101'] !== symfony_rust_extension_passes($builder)) {
        throw new LogicException('Distant objects lost their identity.');
    }
    $pass->process($builder);
    if (2 !== $one->calls || $distant->calls) {
        throw new LogicException('A reserved extension ran.');
    }
    if ($native && (null !== symfony_rust_extension_passes(null)
        || null !== symfony_rust_extension_passes(new ContainerBuilder())
        || null !== symfony_rust_extension_passes(new class extends ContainerBuilder {}))
    ) {
        throw new LogicException('Unexpected builder selection.');
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $builder->registerExtension($current = new LocalBundleExtension('first'));
        $watch = WeakReference::create($current);
        $pass->process($builder);
        if (1 !== $current->calls) {
            throw new LogicException('An old plan hid a new extension.');
        }
        $config->setRemovingPasses([$current]);
        $pass->process($builder);
        if (1 !== $current->calls) {
            throw new LogicException('An explicitly scheduled extension ran twice.');
        }
        $config->setRemovingPasses([]);
        $builder->registerExtension($one);
        unset($current);
        if (null !== $watch->get()) {
            throw new LogicException('An extension survived its last owner.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown extension pass phase.');
}

echo "Extension pass checks passed ($phase).\n";
