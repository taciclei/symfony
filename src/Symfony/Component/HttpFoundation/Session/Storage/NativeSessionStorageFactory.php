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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

// Help opcache.preload discover always-needed symbols
class_exists(NativeSessionStorage::class);

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class NativeSessionStorageFactory implements SessionStorageFactoryInterface
{
    /**
     * @see NativeSessionStorage constructor.
     */
    public function __construct(
        private array $options = [],
        private AbstractProxy|\SessionHandlerInterface|null $handler = null,
        private ?MetadataBag $metaBag = null,
        private bool $secure = false,
    ) {
    }

    public function createStorage(?Request $request): SessionStorageInterface
    {
        if (\extension_loaded('symfony_rust')) {
            $storage = null;
            $state = [&$storage];
            $calls = [
                'construct' => function () use (&$storage) { $storage = new NativeSessionStorage($this->options, $this->handler, $this->metaBag); },
                'secure' => fn () => $this->secure,
                'request' => static function () use (&$request) { return $request; },
                'https' => static function () use (&$request) { return $request->isSecure(); },
                'options' => static function () use (&$storage) { $storage->setOptions(['cookie_secure' => true]); },
                'storage' => static function () use (&$storage) { return $storage; },
            ];
            try {
                return symfony_rust_factory_storage_create([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($storage);
            }
        }

        $storage = new NativeSessionStorage($this->options, $this->handler, $this->metaBag);
        if ($this->secure && $request?->isSecure()) {
            $storage->setOptions(['cookie_secure' => true]);
        }

        return $storage;
    }
}
