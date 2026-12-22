<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ProxyCandidates;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_proxy_candidates as proxyCandidates;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_proxy_candidates')) {
    throw new \LogicException('Unexpected proxy backend.');
}

$builder = new ContainerBuilder();
$builder->register('eager', \stdClass::class)->setPublic(true);
$builder->register('deferred', \stdClass::class)->setPublic(true)->setLazy(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['build_time' => 1234567890, 'class' => 'ProxyCandidateContainer'];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options) || !str_contains($code, 'deferred')) {
    throw new \LogicException('Unexpected proxy output.');
}

if ($native) {
    $eager = new Definition();
    $lazy = (new Definition())->setLazy(true);
    $receiver = 'Closure';
    $factory = (new Definition())->setLazy(true)->setFactory([&$receiver, 'fromCallable']);
    $custom = new class extends Definition {
        public function getFactory(): ?array
        {
            throw new \LogicException('Unexpected getter.');
        }
    };
    $reflector = new \ReflectionClass(Definition::class);
    $ghost = $reflector->newLazyGhost(static function () {
        throw new \LogicException('Unexpected initialization.');
    });
    $definitions = ['eager' => $eager, 'factory' => $factory, 'lazy' => $lazy, 'custom' => $custom, 'ghost' => $ghost];
    if (false !== proxyCandidates($eager) || true !== proxyCandidates($lazy) || false !== proxyCandidates($factory)
        || 2 !== proxyCandidates($definitions) || 0 !== proxyCandidates([]) || 1 !== proxyCandidates(['one' => $eager])
        || null !== proxyCandidates($custom) || null !== proxyCandidates(['eager' => $eager, 'custom' => $custom])
        || null !== proxyCandidates($ghost) || !$reflector->isUninitializedLazyObject($ghost)
        || null !== proxyCandidates(new \stdClass()) || null !== proxyCandidates([$eager])
    ) {
        throw new \LogicException('Unexpected proxy decision.');
    }
    $pair = ['removed' => null, 'Closure', 'fromCallable'];
    unset($pair['removed']);
    $sparse = ['gone' => $lazy, 'first' => $eager, 'second' => (new Definition())->setLazy(true)->setFactory($pair), 'last' => $lazy];
    unset($sparse['gone']);
    next($sparse);
    if (false !== proxyCandidates($sparse['second']) || 2 !== proxyCandidates($sparse) || 'second' !== key($sparse)) {
        throw new \LogicException('Unexpected sparse proxy decision.');
    }
    $receiver = 'closure';
    if (1 !== proxyCandidates($definitions) || true !== proxyCandidates($factory)) {
        throw new \LogicException('Unexpected factory decision.');
    }
    $receiver = 'Closure';
    $lazy->setLazy(false);
    if (null !== proxyCandidates($definitions) || !$reflector->isUninitializedLazyObject($ghost)) {
        throw new \LogicException('Unexpected proxy delegation.');
    }
}
