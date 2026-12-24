<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

use function symfony_rust_active_session_bag as activeSessionBag;

// Help opcache.preload discover always-needed symbols
class_exists(AttributeBag::class);
class_exists(FlashBag::class);
class_exists(SessionBagProxy::class);

/**
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Drak <drak@zikula.org>
 *
 * @implements \IteratorAggregate<string, mixed>
 */
class Session implements FlashBagAwareSessionInterface, \IteratorAggregate, \Countable
{
    protected SessionStorageInterface $storage;

    private string $flashName;
    private string $attributeName;
    private AttributeBagInterface $attributeBag;
    private array $data = [];
    private int $usageIndex = 0;
    private ?\Closure $usageReporter;

    public function __construct(?SessionStorageInterface $storage = null, ?AttributeBagInterface $attributes = null, ?FlashBagInterface $flashes = null, ?callable $usageReporter = null)
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'empty_storage' => static fn () => null === $storage,
                'default_storage' => function () { $this->storage = new NativeSessionStorage(); },
                'provided_storage' => function () use ($storage) { $this->storage = $storage; },
                'reporter' => function () use ($usageReporter) { $this->usageReporter = symfony_rust_session_reporter($usageReporter, static fn () => $usageReporter(...)); },
                'empty_attributes' => static function () use (&$attributes) { return null === $attributes; },
                'default_attributes' => static function () use (&$attributes) { $attributes = new AttributeBag(); },
                'attribute' => function () use (&$attributes) { $this->attributeBag = $attributes; },
                'attribute_name' => function () use (&$attributes) { $this->attributeName = $attributes->getName(); },
                'register_attributes' => function () use (&$attributes) { $this->registerBag($attributes); },
                'empty_flashes' => static function () use (&$flashes) { return null === $flashes; },
                'default_flashes' => static function () use (&$flashes) { $flashes = new FlashBag(); },
                'flash_name' => function () use (&$flashes) { $this->flashName = $flashes->getName(); },
                'register_flashes' => function () use (&$flashes) { $this->registerBag($flashes); },
            ];
            try {
                symfony_rust_session_construct([&$calls]);
            } finally {
                // Exception traces must not extend the lifetime of omitted default arguments.
                $calls = [];
            }

            return;
        }

        $this->storage = $storage ?? new NativeSessionStorage();
        $this->usageReporter = null === $usageReporter ? null : $usageReporter(...);

        $this->attributeBag = $attributes ??= new AttributeBag();
        $this->attributeName = $attributes->getName();
        $this->registerBag($attributes);

        $flashes ??= new FlashBag();
        $this->flashName = $flashes->getName();
        $this->registerBag($flashes);
    }

    public function start(): bool
    {
        return $this->storage->start();
    }

    public function has(string $name): bool
    {
        return $this->getAttributeBag()->has($name);
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->getAttributeBag()->get($name, $default);
    }

    public function set(string $name, mixed $value): void
    {
        $this->getAttributeBag()->set($name, $value);
    }

    public function all(): array
    {
        return $this->getAttributeBag()->all();
    }

    public function replace(array $attributes): void
    {
        $this->getAttributeBag()->replace($attributes);
    }

    public function remove(string $name): mixed
    {
        return $this->getAttributeBag()->remove($name);
    }

    public function clear(): void
    {
        $this->getAttributeBag()->clear();
    }

    public function isStarted(): bool
    {
        return $this->storage->isStarted();
    }

    /**
     * Returns an iterator for attributes.
     *
     * @return \ArrayIterator<string, mixed>
     */
    public function getIterator(): \ArrayIterator
    {
        return new
            /** @extends \ArrayIterator<string, mixed> */
            class($this->getAttributeBag()->all()) extends \ArrayIterator {
                public function key(): string
                {
                    return (string) parent::key();
                }
            };
    }

    /**
     * Returns the number of attributes.
     */
    public function count(): int
    {
        return \count($this->getAttributeBag()->all());
    }

    public function &getUsageIndex(): int
    {
        return $this->usageIndex;
    }

    /**
     * @internal
     */
    public function isEmpty(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_session_empty([
                'started' => fn () => $this->isStarted(),
                'increment' => function () { ++$this->usageIndex; },
                'reporter' => fn () => $this->usageReporter,
                'index' => fn () => $this->usageIndex,
                'report' => function () { ($this->usageReporter)(); },
                'data' => fn &() => $this->data,
            ]);
        }

        if ($this->isStarted()) {
            ++$this->usageIndex;
            if ($this->usageReporter && 0 <= $this->usageIndex) {
                ($this->usageReporter)();
            }
        }
        foreach ($this->data as &$data) {
            if ($data) {
                return false;
            }
        }

        return true;
    }

    public function invalidate(?int $lifetime = null): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_session_invalidate([
                'clear' => function () { $this->storage->clear(); },
                'migrate' => fn () => $this->migrate(true, $lifetime),
            ]);
        }

        $this->storage->clear();

        return $this->migrate(true, $lifetime);
    }

    public function migrate(bool $destroy = false, ?int $lifetime = null): bool
    {
        return $this->storage->regenerate($destroy, $lifetime);
    }

    public function save(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $attributeBag = $this->readAttributeBag();
            symfony_rust_session_save([
                'attribute' => static fn () => $attributeBag() instanceof AttributeBag,
                'report' => static function () use ($attributeBag) { $attributeBag()->reportChangesWithoutSet(); },
                'save' => function () { $this->storage->save(); },
            ]);

            return;
        }

        if ($this->attributeBag instanceof AttributeBag) {
            $this->attributeBag->reportChangesWithoutSet();
        }

        $this->storage->save();
    }

    public function getId(): string
    {
        return $this->storage->getId();
    }

    public function setId(string $id): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_session_set_id($id, [
                'current' => fn () => $this->storage->getId(),
                'set' => function () use ($id) { $this->storage->setId($id); },
            ]);

            return;
        }

        if ($this->storage->getId() !== $id) {
            $this->storage->setId($id);
        }
    }

    public function getName(): string
    {
        return $this->storage->getName();
    }

    public function setName(string $name): void
    {
        $this->storage->setName($name);
    }

    public function getMetadataBag(): MetadataBag
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_session_metadata([
                'increment' => function () { ++$this->usageIndex; },
                'reporter' => fn () => $this->usageReporter,
                'index' => fn () => $this->usageIndex,
                'report' => function () { ($this->usageReporter)(); },
                'metadata' => fn () => $this->storage->getMetadataBag(),
            ]);
        }

        ++$this->usageIndex;
        if ($this->usageReporter && 0 <= $this->usageIndex) {
            ($this->usageReporter)();
        }

        return $this->storage->getMetadataBag();
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        $this->storage->registerBag(new SessionBagProxy($bag, $this->data, $this->usageIndex, $this->usageReporter));
    }

    public function getBag(string $name): SessionBagInterface
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $bag = null;
            $calls = [
                'lookup' => function () use ($name, &$bag) { $bag = $this->storage->getBag($name); },
                'wrapped' => static function () use (&$bag) { return method_exists($bag, 'getBag'); },
                'current' => &$bag,
                'unwrap' => self::bagUnwrapper($bag),
            ];
            try {
                return symfony_rust_session_bag([&$calls]);
            } finally {
                $calls = [];
            }
        }

        $bag = $this->storage->getBag($name);

        return method_exists($bag, 'getBag') ? $bag->getBag() : $bag;
    }

    // The namespace hook can replace the receiver. Capture the live slot
    // without passing the wrapper as an argument in exception traces.
    private static function bagUnwrapper(mixed &$bag): \Closure
    {
        return static function () use (&$bag) { return $bag->getBag(); };
    }

    /**
     * Gets the flashbag interface.
     */
    public function getFlashBag(): FlashBagInterface
    {
        return $this->getBag($this->flashName);
    }

    /**
     * Gets the attributebag interface.
     *
     * Note that this method was added to help with IDE autocompletion.
     */
    private function getAttributeBag(): AttributeBagInterface
    {
        static $direct = \defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_active_session_bag')
            && \function_exists('method_exists') && !\function_exists(__NAMESPACE__.'\\method_exists');

        if ($direct && self::class === static::class && ($bag = activeSessionBag($this->attributeName, $this->storage, $this)) instanceof AttributeBagInterface) {
            ++$this->usageIndex;

            return $bag;
        }

        return $this->getBag($this->attributeName);
    }

    // Keep the receiver live until the current PHP operation completes.
    private function readAttributeBag(): \Closure
    {
        return fn () => $this->attributeBag;
    }
}
