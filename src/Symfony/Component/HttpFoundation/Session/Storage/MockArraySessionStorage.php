<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage;

use Symfony\Component\HttpFoundation\Session\SessionBagInterface;

/**
 * MockArraySessionStorage mocks the session for unit tests.
 *
 * No PHP session is actually started since a session can be initialized
 * and shutdown only once per PHP execution cycle.
 *
 * When doing functional testing, you should use MockFileSessionStorage instead.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Bulat Shakirzyanov <mallluhuct@gmail.com>
 * @author Drak <drak@zikula.org>
 */
class MockArraySessionStorage implements SessionStorageInterface
{
    protected string $id = '';
    protected bool $started = false;
    protected bool $closed = false;
    protected array $data = [];
    protected MetadataBag $metadataBag;

    /**
     * @var SessionBagInterface[]
     */
    protected array $bags = [];

    public function __construct(
        protected string $name = 'MOCKSESSID',
        ?MetadataBag $metaBag = null,
    ) {
        $this->setMetadataBag($metaBag);
    }

    public function setSessionData(array $array): void
    {
        $this->data = $array;
    }

    public function start(): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'id' => fn () => $this->id,
                'generate' => function () { $this->id = $this->generateId(); },
                'load' => fn () => $this->loadSession(),
            ];
            try {
                return symfony_rust_mock_storage_start(false, [&$calls]);
            } finally {
                $calls = [];
            }
        }

        if ($this->started) {
            return true;
        }

        if (!$this->id) {
            $this->id = $this->generateId();
        }

        $this->loadSession();

        return true;
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'start' => fn () => $this->start(),
                'stamp' => function () use (&$lifetime) { $this->metadataBag->stampNew($lifetime); },
                'generate' => function () { $this->id = $this->generateId(); },
            ];
            try {
                return symfony_rust_mock_storage_regenerate([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (!$this->started) {
            $this->start();
        }

        $this->metadataBag->stampNew($lifetime);
        $this->id = $this->generateId();

        return true;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): void
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'error' => static fn () => throw new \LogicException('Cannot set session ID after the session has started.'),
                'assign' => function () use (&$id) { $this->id = $id; },
            ];
            try {
                symfony_rust_mock_storage_id([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if ($this->started) {
            throw new \LogicException('Cannot set session ID after the session has started.');
        }

        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function save(): void
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'closed' => fn () => $this->closed,
                'error' => static fn () => throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.'),
                'opened' => function () { $this->closed = false; },
                'stopped' => function () { $this->started = false; },
            ];
            try {
                symfony_rust_mock_storage_save([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if (!$this->started || $this->closed) {
            throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.');
        }
        // nothing to do since we don't persist the session data
        $this->closed = false;
        $this->started = false;
    }

    public function clear(): void
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            $state = [&$bags, &$bag];
            $calls = [
                'bags' => fn () => $this->bags,
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $item) {
                        yield $item;
                    }
                },
                'clear' => static function () use (&$bag) { $bag->clear(); },
                'load' => fn () => $this->loadSession(),
                'reset' => function () { $this->data = []; },
            ];
            try {
                symfony_rust_mock_storage_clear(true, [&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($bags);
                } finally {
                    unset($bag);
                }
            }

            return;
        }

        // clear out the bags
        foreach ($this->bags as $bag) {
            $bag->clear();
        }

        // clear out the session
        $this->data = [];

        // reconnect the bags to the session
        $this->loadSession();
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        $this->bags[$bag->getName()] = $bag;
    }

    public function getBag(string $name): SessionBagInterface
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'present' => function () use (&$name) { return isset($this->bags[$name]); },
                'error' => static function () use (&$name) { throw new \InvalidArgumentException(\sprintf('The SessionBagInterface "%s" is not registered.', $name)); },
                'started' => fn () => $this->started,
                'start' => fn () => $this->start(),
                'read' => function () use (&$name) { return $this->bags[$name]; },
            ];
            try {
                return symfony_rust_mock_storage_bag([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (!isset($this->bags[$name])) {
            throw new \InvalidArgumentException(\sprintf('The SessionBagInterface "%s" is not registered.', $name));
        }

        if (!$this->started) {
            $this->start();
        }

        return $this->bags[$name];
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function setMetadataBag(?MetadataBag $bag): void
    {
        $this->metadataBag = $bag ?? new MetadataBag();
    }

    /**
     * Gets the MetadataBag.
     */
    public function getMetadataBag(): MetadataBag
    {
        return $this->metadataBag;
    }

    /**
     * Generates a session ID.
     *
     * This doesn't need to be particularly cryptographically secure since this is just
     * a mock.
     */
    protected function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function loadSession(): void
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            $key = null;
            $state = [&$bags, &$bag, &$key];
            $calls = [
                'bags' => fn () => array_merge($this->bags, [$this->metadataBag]),
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $item) {
                        yield $item;
                    }
                },
                'key' => static function () use (&$bag) { return $bag->getStorageKey(); },
                'initialize' => function () use (&$bag, &$key) {
                    $this->data[$key] ??= [];
                    $bag->initialize($this->data[$key]);
                },
                'started' => function () { $this->started = true; },
                'opened' => function () { $this->closed = false; },
            ];
            try {
                symfony_rust_mock_storage_load([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($bags);
                } finally {
                    try {
                        unset($bag);
                    } finally {
                        unset($key);
                    }
                }
            }

            return;
        }

        $bags = array_merge($this->bags, [$this->metadataBag]);

        foreach ($bags as $bag) {
            $key = $bag->getStorageKey();
            $this->data[$key] ??= [];
            $bag->initialize($this->data[$key]);
        }

        $this->started = true;
        $this->closed = false;
    }
}
