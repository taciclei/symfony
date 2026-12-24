<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use function array_unique as uniqueValues;
use function symfony_rust_listed_service_ids as listedServiceIds;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== \function_exists('symfony_rust_listed_service_ids')) {
    throw new \LogicException('Unexpected service ID backend.');
}

if ('early' === ($argv[2] ?? null)) {
    if ('rust' === $argv[1] && ['service_container'] !== listedServiceIds(new ContainerBuilder(), true)) {
        throw new \LogicException('Expected a read-only probe before the first method call.');
    }
    function array_unique(array $values): array
    {
        ++$GLOBALS['uniqueCalls'];

        return uniqueValues($values);
    }

    $GLOBALS['uniqueCalls'] = 0;
    $builder = new ContainerBuilder();
    $GLOBALS['uniqueCalls'] = 0;
    $builder->getServiceIds();
    $builder->getServiceIds();
    if (4 !== $GLOBALS['uniqueCalls'] || ('rust' === $argv[1] && null !== listedServiceIds($builder, true))) {
        throw new \LogicException('Both methods must keep calling the local array_unique.');
    }

    return;
}

$builder = new ContainerBuilder();
if (!\function_exists('strval')) {
    if ('rust' === $argv[1] && null !== listedServiceIds($builder, true)) {
        throw new \LogicException('Missing string conversion must keep the original callback error.');
    }
    for ($i = 0; $i < 2; ++$i) {
        try {
            $builder->getServiceIds();
            throw new \LogicException('Expected an unavailable strval callback.');
        } catch (\TypeError $e) {
            if (!str_contains($e->getMessage(), 'strval')) {
                throw $e;
            }
        }
    }

    return;
}

$builder->register('foo', \stdClass::class)->setPublic(true);
$builder->setAlias('link', 'foo')->setPublic(true);
$builder->set('Bar', new \stdClass());
$expected = [0 => 'service_container', 1 => 'foo', 2 => 'link', 4 => 'Bar'];
for ($i = 0; $i < 100; ++$i) {
    if ($expected !== $builder->getServiceIds()) {
        throw new \LogicException('The first duplicate must leave a gap.');
    }
}

if ('late' === ($argv[2] ?? null)) {
    function array_keys(array $values): array
    {
        throw new \LogicException('An already bound array_keys call must keep using the global builtin.');
    }

    if ($expected !== $builder->getServiceIds()) {
        throw new \LogicException('Adding a local function changed the service list.');
    }

    $custom = new class extends ContainerBuilder {
        public function getDefinitions(): array
        {
            return ['custom' => new Definition()];
        }
    };
    $hooked = new class extends Container {
        protected array $services = [] {
            get {
                return ['hook' => new \stdClass()] + $this->services;
            }
        }
    };
    if (['custom', 'service_container'] !== $custom->getServiceIds() || ['service_container', 'hook'] !== $hooked->getServiceIds()) {
        throw new \LogicException('A fallback after native enumeration must keep the existing bindings.');
    }

    return;
}

if ('rust' !== $argv[1]) {
    return;
}

if ($expected !== listedServiceIds($builder, true) || ['service_container', 'Bar'] !== listedServiceIds($builder, false)) {
    throw new \LogicException('Both service lists must be available natively.');
}
$builder->set('Bar', null);
$builder->compile();
foreach ([false, true] as $initialize) {
    if ($initialize) {
        $builder->get('link');
    }
    if ($builder->getServiceIds() !== listedServiceIds($builder, true)) {
        throw new \LogicException('The compiled service list must reflect live maps.');
    }
}

$custom = new class extends ContainerBuilder {
    public function getDefinitions(): array
    {
        throw new \LogicException('Do not call overridden methods from the helper.');
    }
};
$hooked = new class extends Container {
    protected array $services = [] {
        get {
            throw new \LogicException('Do not read hooks from the helper.');
        }
        set {
            $this->services = $value;
        }
    }
};
$ghost = (new \ReflectionClass(Container::class))->newLazyGhost(static function () {
    throw new \LogicException('Do not initialize a lazy container.');
});
if (null !== listedServiceIds($custom, true) || null !== listedServiceIds($hooked, false)
    || null !== listedServiceIds($ghost, false) || null !== listedServiceIds(null, false)
    || null !== listedServiceIds(new Container(), true) || null !== listedServiceIds($builder, null)) {
    throw new \LogicException('Unexpected service ID selection for a custom layout or invalid arguments.');
}
