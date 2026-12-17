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
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

/**
 * Allows session to be started by PHP and managed by Symfony.
 *
 * @author Drak <drak@zikula.org>
 */
class PhpBridgeSessionStorage extends NativeSessionStorage
{
    public function __construct(AbstractProxy|\SessionHandlerInterface|null $handler = null, ?MetadataBag $metaBag = null)
    {
        if (!\extension_loaded('session')) {
            throw new \LogicException('PHP extension "session" is required.');
        }

        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'metadata' => function () use (&$metaBag) { $this->setMetadataBag($metaBag); },
                'handler' => function () use (&$handler) { $this->setSaveHandler($handler); },
            ];
            try {
                symfony_rust_bridge_storage_construct([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        $this->setMetadataBag($metaBag);
        $this->setSaveHandler($handler);
    }

    public function start(): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'load' => fn () => $this->loadSession(),
            ];
            try {
                return symfony_rust_bridge_storage_start([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if ($this->started) {
            return true;
        }

        $this->loadSession();

        return true;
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
            ];
            try {
                symfony_rust_mock_storage_clear(false, [&$calls, &$state]);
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

        // clear out the bags and nothing else that may be set
        // since the purpose of this driver is to share a handler
        foreach ($this->bags as $bag) {
            $bag->clear();
        }

        // reconnect the bags to the session
        $this->loadSession();
    }
}
