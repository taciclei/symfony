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
 * AutoExpireFlashBag flash message container.
 *
 * @author Drak <drak@zikula.org>
 */
class AutoExpireFlashBag implements FlashBagInterface
{
    private string $name = 'flashes';
    private array $flashes = ['display' => [], 'new' => []];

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

        if (\extension_loaded('symfony_rust')) {
            symfony_rust_flash_initialize([
                'values' => fn () => $this->flashes,
                'invalid' => static fn ($values) => \array_key_exists('new', $values),
                'promote' => function (): void { $this->flashes['display'] = $this->flashes['new']; },
                'empty' => function (): void { $this->flashes['display'] = []; },
                'reset' => function (): void { $this->flashes['new'] = []; },
            ]);

            return;
        }

        // The logic: messages from the last request will be stored in new, so we move them to previous
        // This request we will show what is in 'display'.  What is placed into 'new' this time round will
        // be moved to display next time round.
        $this->flashes['display'] = \array_key_exists('new', $this->flashes) ? $this->flashes['new'] : [];
        $this->flashes['new'] = [];
    }

    public function add(string $type, mixed $message): void
    {
        $this->flashes['new'][$type][] = $message;
    }

    public function peek(string $type, array $default = []): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_flash_peek($default, [
                'has' => fn () => $this->has($type),
                'read' => fn () => $this->flashes['display'][$type],
            ]);
        }

        return $this->has($type) ? $this->flashes['display'][$type] : $default;
    }

    public function peekAll(): array
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_flash_peek_all([
                'values' => fn () => $this->flashes,
                'invalid' => static fn ($values) => \array_key_exists('display', $values),
                'read' => fn () => $this->flashes['display'],
            ]);
        }

        return \array_key_exists('display', $this->flashes) ? $this->flashes['display'] : [];
    }

    public function get(string $type, array $default = []): array
    {
        if (\extension_loaded('symfony_rust')) {
            $return = $default;
            try {
                return symfony_rust_flash_get(true, [&$return], [
                    'has' => fn () => $this->has($type),
                    'isset' => fn () => isset($this->flashes['display'][$type]),
                    'read' => function () use ($type, &$return): void { $return = $this->flashes['display'][$type]; },
                    'remove' => function () use ($type): void { unset($this->flashes['display'][$type]); },
                ]);
            } finally {
                $return = null;
            }
        }

        $return = $default;

        if (!$this->has($type)) {
            return $return;
        }

        if (isset($this->flashes['display'][$type])) {
            $return = $this->flashes['display'][$type];
            unset($this->flashes['display'][$type]);
        }

        return $return;
    }

    public function all(): array
    {
        if (\extension_loaded('symfony_rust')) {
            $return = null;
            try {
                return symfony_rust_flash_all([&$return], [
                    'read' => function () use (&$return): void { $return = $this->flashes['display']; },
                    'clear' => function (): void { $this->flashes['display'] = []; },
                ]);
            } finally {
                $return = null;
            }
        }

        $return = $this->flashes['display'];
        $this->flashes['display'] = [];

        return $return;
    }

    public function setAll(array $messages): void
    {
        $this->flashes['new'] = $messages;
    }

    public function set(string $type, string|array $messages): void
    {
        $this->flashes['new'][$type] = (array) $messages;
    }

    public function has(string $type): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_flash_has($type, [
                'values' => fn () => $this->flashes['display'],
                'invalid' => static fn ($values) => \array_key_exists($type, $values),
                'read' => fn () => $this->flashes['display'][$type],
            ]);
        }

        return \array_key_exists($type, $this->flashes['display']) && $this->flashes['display'][$type];
    }

    public function keys(): array
    {
        return array_keys($this->flashes['display']);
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
