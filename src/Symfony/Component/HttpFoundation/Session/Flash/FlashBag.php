<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Flash;

/**
 * FlashBag flash message container.
 *
 * @author Drak <drak@zikula.org>
 */
class FlashBag implements FlashBagInterface
{
    private string $name = 'flashes';
    private array $flashes = [];

    /**
     * @param string $storageKey The key used to store flashes in the session
     */
    public function __construct(
        private string $storageKey = '_symfony_flashes',
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function initialize(array &$flashes): void
    {
        $this->flashes = &$flashes;
    }

    public function add(string $type, mixed $message): void
    {
        $this->flashes[$type][] = $message;
    }

    public function peek(string $type, array $default = []): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_flash_peek($default, [
                'has' => fn () => $this->has($type),
                'read' => fn () => $this->flashes[$type],
            ]);
        }

        return $this->has($type) ? $this->flashes[$type] : $default;
    }

    public function peekAll(): array
    {
        return $this->flashes;
    }

    public function get(string $type, array $default = []): array
    {
        if (\extension_loaded('symfony_rust')) {
            $return = $default;
            try {
                return symfony_rust_flash_get(false, [&$return], [
                    'has' => fn () => $this->has($type),
                    'isset' => fn () => isset($this->flashes[$type]),
                    'read' => function () use ($type, &$return): void { $return = $this->flashes[$type]; },
                    'remove' => function () use ($type): void { unset($this->flashes[$type]); },
                ]);
            } finally {
                $return = null;
            }
        }

        if (!$this->has($type)) {
            return $default;
        }

        $return = $this->flashes[$type];

        unset($this->flashes[$type]);

        return $return;
    }

    public function all(): array
    {
        if (\extension_loaded('symfony_rust')) {
            $return = null;
            try {
                return symfony_rust_flash_all([&$return], [
                    'read' => function () use (&$return): void { $return = $this->peekAll(); },
                    'clear' => function (): void { $this->flashes = []; },
                ]);
            } finally {
                $return = null;
            }
        }

        $return = $this->peekAll();
        $this->flashes = [];

        return $return;
    }

    public function set(string $type, string|array $messages): void
    {
        $this->flashes[$type] = (array) $messages;
    }

    public function setAll(array $messages): void
    {
        $this->flashes = $messages;
    }

    public function has(string $type): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_flash_has($type, [
                'values' => fn () => $this->flashes,
                'invalid' => static fn ($values) => \array_key_exists($type, $values),
                'read' => fn () => $this->flashes[$type],
            ]);
        }

        return \array_key_exists($type, $this->flashes) && $this->flashes[$type];
    }

    public function keys(): array
    {
        return array_keys($this->flashes);
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function clear(): mixed
    {
        return $this->all();
    }
}
