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

/**
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class SessionBagProxy implements SessionBagInterface
{
    private array $data;
    private ?int $usageIndex;
    private ?\Closure $usageReporter;

    public function __construct(
        private SessionBagInterface $bag,
        array &$data,
        ?int &$usageIndex,
        ?callable $usageReporter,
    ) {
        $this->bag = $bag;
        $this->data = &$data;
        $this->usageIndex = &$usageIndex;
        if (\extension_loaded('symfony_rust')) {
            $this->usageReporter = symfony_rust_session_reporter($usageReporter, static fn () => $usageReporter(...));

            return;
        }

        $this->usageReporter = null === $usageReporter ? null : $usageReporter(...);
    }

    public function getBag(): SessionBagInterface
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_proxy_get([
                'increment' => function (): void { ++$this->usageIndex; },
                'reporter' => fn () => $this->usageReporter,
                'index' => fn () => $this->usageIndex,
                'report' => function (): void { ($this->usageReporter)(); },
                'bag' => fn () => $this->bag,
            ]);
        }

        ++$this->usageIndex;
        if ($this->usageReporter && 0 <= $this->usageIndex) {
            ($this->usageReporter)();
        }

        return $this->bag;
    }

    public function isEmpty(): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_proxy_empty([
                'isset' => fn () => isset($this->data[$this->bag->getStorageKey()]),
                'increment' => function (): void { ++$this->usageIndex; },
                'reporter' => fn () => $this->usageReporter,
                'index' => fn () => $this->usageIndex,
                'report' => function (): void { ($this->usageReporter)(); },
                'empty' => fn () => empty($this->data[$this->bag->getStorageKey()]),
            ]);
        }

        if (!isset($this->data[$this->bag->getStorageKey()])) {
            return true;
        }
        ++$this->usageIndex;
        if ($this->usageReporter && 0 <= $this->usageIndex) {
            ($this->usageReporter)();
        }

        return empty($this->data[$this->bag->getStorageKey()]);
    }

    public function getName(): string
    {
        return $this->bag->getName();
    }

    public function initialize(array &$array): void
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_proxy_initialize([
                'increment' => function (): void { ++$this->usageIndex; },
                'reporter' => fn () => $this->usageReporter,
                'index' => fn () => $this->usageIndex,
                'report' => function (): void { ($this->usageReporter)(); },
                'bind' => function () use (&$array): void { $this->data[$this->bag->getStorageKey()] = &$array; },
                'initialize' => function () use (&$array): void { $this->bag->initialize($array); },
            ]);

            return;
        }

        ++$this->usageIndex;
        if ($this->usageReporter && 0 <= $this->usageIndex) {
            ($this->usageReporter)();
        }

        $this->data[$this->bag->getStorageKey()] = &$array;

        $this->bag->initialize($array);
    }

    public function getStorageKey(): string
    {
        return $this->bag->getStorageKey();
    }

    public function clear(): mixed
    {
        return $this->bag->clear();
    }
}
