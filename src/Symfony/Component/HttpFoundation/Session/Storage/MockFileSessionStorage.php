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
 * MockFileSessionStorage is used to mock sessions for
 * functional testing where you may need to persist session data
 * across separate PHP processes.
 *
 * No PHP session is actually started since a session can be initialized
 * and shutdown only once per PHP execution cycle and this class does
 * not pollute any session related globals, including session_*() functions
 * or session.* PHP ini directives.
 *
 * @author Drak <drak@zikula.org>
 */
class MockFileSessionStorage extends MockArraySessionStorage
{
    private string $savePath;

    /**
     * @param string|null $savePath Path of directory to save session files
     */
    public function __construct(?string $savePath = null, string $name = 'MOCKSESSID', ?MetadataBag $metaBag = null)
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'missing' => static function () use (&$savePath) { return null === $savePath; },
                'default' => static function () use (&$savePath) { $savePath = sys_get_temp_dir(); },
                'directory' => static function () use (&$savePath) { return is_dir($savePath); },
                'mkdir' => static function () use (&$savePath) { return @mkdir($savePath, 0o777, true); },
                'error' => static function () use (&$savePath) { throw new \RuntimeException(\sprintf('Session Storage was not able to create directory "%s".', $savePath)); },
                'publish' => function () use (&$savePath) { $this->savePath = $savePath; },
                'parent' => function () use (&$name, &$metaBag) { parent::__construct($name, $metaBag); },
            ];
            try {
                symfony_rust_mock_file_construct([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        $savePath ??= sys_get_temp_dir();

        if (!is_dir($savePath) && !@mkdir($savePath, 0o777, true) && !is_dir($savePath)) {
            throw new \RuntimeException(\sprintf('Session Storage was not able to create directory "%s".', $savePath));
        }

        $this->savePath = $savePath;

        parent::__construct($name, $metaBag);
    }

    public function start(): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'id' => fn () => $this->id,
                'generate' => function () { $this->id = $this->generateId(); },
                'load' => fn () => $this->read(),
                'started_write' => function () { $this->started = true; },
            ];
            try {
                return symfony_rust_mock_storage_start(true, [&$calls]);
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

        $this->read();

        $this->started = true;

        return true;
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'started' => fn () => $this->started,
                'start' => fn () => $this->start(),
                'destroy' => fn () => $this->destroy(),
                'parent' => function () use (&$destroy, &$lifetime) { return parent::regenerate($destroy, $lifetime); },
            ];
            try {
                return symfony_rust_mock_file_regenerate($destroy, [&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (!$this->started) {
            $this->start();
        }

        if ($destroy) {
            $this->destroy();
        }

        return parent::regenerate($destroy, $lifetime);
    }

    public function setId(string $id): void
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'empty' => static function () use (&$id) { return '' === $id; },
                'valid' => static function () use (&$id) { return preg_match('/^[a-zA-Z0-9,-]{1,246}$/D', $id); },
                'reset' => static function () use (&$id) { $id = ''; },
                'parent' => function () use (&$id) { parent::setId($id); },
            ];
            try {
                symfony_rust_mock_file_id([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        // the id is turned into a file name, so keep it to the charset PHP allows for session ids
        // and to the 255 bytes a file name can hold once the ".mocksess" suffix is added
        if ('' !== $id && !preg_match('/^[a-zA-Z0-9,-]{1,246}$/D', $id)) {
            $id = '';
        }

        parent::setId($id);
    }

    public function save(): void
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            $key = null;
            $data = null;
            $path = null;
            /** @var string|null $tmp */
            $tmp = null;
            $state = [&$bags, &$bag, &$key, &$data, &$path, &$tmp];
            $calls = [
                'started' => fn () => $this->started,
                'error' => static fn () => throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.'),
                'snapshot' => function () use (&$data) { $data = $this->data; },
                'bags' => fn () => $this->bags,
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $item) {
                        yield $item;
                    }
                },
                'key' => static function () use (&$bag) { return $bag->getStorageKey(); },
                'data' => static function () use (&$data) { return $data; },
                'empty' => static function () use (&$data, &$key) { return empty($data[$key]); },
                'unset' => static function () use (&$data, &$key) { unset($data[$key]); },
                'metadata_key' => fn () => $this->metadataBag->getStorageKey(),
                'keys' => static function () use (&$data) { return array_keys($data); },
                'persist' => function () use (&$calls, &$state, &$data) {
                    try {
                        symfony_rust_mock_file_persist([&$calls, &$state]);
                    } finally {
                        $this->data = $data;
                    }
                },
                'path' => function () use (&$path) { $path = $this->getFilePath(); },
                'suffix' => static fn () => ''.bin2hex(random_bytes(6)),
                'write' => static function () use (&$tmp, &$data) { file_put_contents($tmp, serialize($data)); },
                'rename' => static function () use (&$tmp, &$path) { rename($tmp, $path); },
                'destroy' => fn () => $this->destroy(),
                'stopped' => function () { $this->started = false; },
            ];
            try {
                symfony_rust_mock_file_save([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($bags);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($bag);
                        } finally {
                            try {
                                unset($key);
                            } finally {
                                try {
                                    unset($path);
                                } finally {
                                    unset($tmp);
                                }
                            }
                        }
                    }
                }
            }

            return;
        }

        if (!$this->started) {
            throw new \RuntimeException('Trying to save a session that was not started yet or was already closed.');
        }

        $data = $this->data;

        foreach ($this->bags as $bag) {
            if (empty($data[$key = $bag->getStorageKey()])) {
                unset($data[$key]);
            }
        }
        if ([$key = $this->metadataBag->getStorageKey()] === array_keys($data)) {
            unset($data[$key]);
        }

        try {
            if ($data) {
                $path = $this->getFilePath();
                $tmp = $path.bin2hex(random_bytes(6));
                file_put_contents($tmp, serialize($data));
                rename($tmp, $path);
            } else {
                $this->destroy();
            }
        } finally {
            $this->data = $data;
        }

        // this is needed when the session object is reused across multiple requests
        // in functional tests.
        $this->started = false;
    }

    /**
     * Deletes a session from persistent storage.
     * Deliberately leaves session data in memory intact.
     */
    private function destroy(): void
    {
        self::suppressFileErrors();
        try {
            unlink($this->getFilePath());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Calculate path to file.
     */
    private function getFilePath(): string
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'directory' => fn () => $this->savePath,
                'id' => fn () => $this->id,
            ];
            try {
                return symfony_rust_mock_file_path([&$calls]);
            } finally {
                $calls = [];
            }
        }

        return $this->savePath.'/'.$this->id.'.mocksess';
    }

    /**
     * Reads session from storage and loads session.
     */
    private function read(): void
    {
        if (\extension_loaded('symfony_rust')) {
            $data = null;
            $state = [&$data];
            $calls = [
                'read' => function () use (&$data) {
                    self::suppressFileErrors();
                    try {
                        $data = file_get_contents($this->getFilePath());
                    } finally {
                        restore_error_handler();
                    }
                },
                'data' => static function () use (&$data) { return $data; },
                'decode' => function () use (&$data) { $this->data = unserialize($data, ['allowed_classes' => true]); },
                'empty' => function () { $this->data = []; },
                'load' => fn () => $this->loadSession(),
            ];
            try {
                symfony_rust_mock_file_read([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($data);
            }

            return;
        }

        self::suppressFileErrors();
        try {
            $data = file_get_contents($this->getFilePath());
        } finally {
            restore_error_handler();
        }

        $this->data = $data ? unserialize($data, ['allowed_classes' => true]) : [];

        $this->loadSession();
    }

    private static function suppressFileErrors(): void
    {
        set_error_handler(static function () {});
    }
}
