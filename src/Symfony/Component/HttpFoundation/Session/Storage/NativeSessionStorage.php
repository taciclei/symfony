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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

// Help opcache.preload discover always-needed symbols
class_exists(MetadataBag::class);
class_exists(StrictSessionHandler::class);
class_exists(SessionHandlerProxy::class);

/**
 * This provides a base class for session attribute storage.
 *
 * @author Drak <drak@zikula.org>
 */
class NativeSessionStorage implements SessionStorageInterface
{
    /**
     * @var SessionBagInterface[]
     */
    protected array $bags = [];
    protected bool $started = false;
    protected bool $closed = false;
    protected AbstractProxy|\SessionHandlerInterface $saveHandler;
    protected MetadataBag $metadataBag;

    private static bool $shutdownRegistered = false;

    /**
     * Depending on how you want the storage driver to behave you probably
     * want to override this constructor entirely.
     *
     * List of options for $options array with their defaults.
     *
     * @see https://php.net/session.configuration for options
     * but we omit 'session.' from the beginning of the keys for convenience.
     *
     * ("auto_start", is not supported as it tells PHP to start a session before
     * PHP starts to execute user-land code. Setting during runtime has no effect).
     *
     * cache_limiter, "" (use "0" to prevent headers from being sent entirely).
     * cache_expire, "0"
     * cookie_domain, ""
     * cookie_httponly, ""
     * cookie_lifetime, "0"
     * cookie_path, "/"
     * cookie_secure, ""
     * cookie_samesite, null
     * gc_divisor, "100"
     * gc_maxlifetime, "1440"
     * gc_probability, "1"
     * lazy_write, "1"
     * name, "PHPSESSID"
     * serialize_handler, "php"
     * use_strict_mode, "1"
     * use_cookies, "1"
     */
    public function __construct(array $options = [], AbstractProxy|\SessionHandlerInterface|null $handler = null, ?MetadataBag $metaBag = null)
    {
        if (!\extension_loaded('session')) {
            throw new \LogicException('PHP extension "session" is required.');
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'registered' => static fn () => self::$shutdownRegistered,
                'shutdown' => static function () { session_register_shutdown(); },
                'mark' => static function () { self::$shutdownRegistered = true; },
                'metadata' => fn () => $this->setMetadataBag($metaBag),
                'options' => function () use (&$options) { $this->setOptions($options); },
                'handler' => fn () => $this->setSaveHandler($handler),
            ];
            try {
                symfony_rust_config_storage_construct([&$calls, &$options]);
            } finally {
                $calls = [];
                $options = [];
            }

            return;
        }

        $options += [
            'cache_limiter' => '',
            'cache_expire' => 0,
            'use_cookies' => 1,
            'lazy_write' => 1,
            'use_strict_mode' => 1,
        ];

        if (!self::$shutdownRegistered) {
            session_register_shutdown();
            self::$shutdownRegistered = true;
        }

        $this->setMetadataBag($metaBag);
        $this->setOptions($options);
        $this->setSaveHandler($handler);
    }

    /**
     * Gets the save handler instance.
     */
    public function getSaveHandler(): AbstractProxy|\SessionHandlerInterface
    {
        return $this->saveHandler;
    }

    public function start(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $sessionId */
            $sessionId = null;
            $file = null;
            $line = null;
            $calls = [
                'started' => fn () => $this->started,
                'status' => static fn () => session_status(),
                'active_error' => static fn () => throw new \RuntimeException('Failed to start the session: already started by PHP.'),
                'cookies' => static fn () => filter_var(\ini_get('session.use_cookies'), \FILTER_VALIDATE_BOOL),
                'headers' => static function () use (&$file, &$line) { return headers_sent($file, $line); },
                'headers_error' => static function () use (&$file, &$line) { throw new \RuntimeException(\sprintf('Failed to start the session because headers have already been sent by "%s" at line %d.', $file, $line)); },
                'cookie' => static fn () => $_COOKIE[session_name()] ?? null,
                'proxy' => fn () => $this->saveHandler instanceof AbstractProxy,
                'handler_name' => fn () => $this->saveHandler->getSaveHandlerName(),
                'valid' => static function () use (&$sessionId) { return preg_match('/^[a-zA-Z0-9,-]{22,250}$/', $sessionId); },
                'new_id' => static function () { session_id(session_create_id()); },
                'start' => static fn () => session_start(),
                'start_error' => static fn () => throw new \RuntimeException('Failed to start the session.'),
                'load' => fn () => $this->loadSession(),
            ];
            try {
                return symfony_rust_storage_start([&$calls, &$sessionId]);
            } finally {
                $calls = [];
                try {
                    $file = null;
                } finally {
                    try {
                        $line = null;
                    } finally {
                        $sessionId = null;
                    }
                }
            }
        }

        if ($this->started) {
            return true;
        }

        if (\PHP_SESSION_ACTIVE === session_status()) {
            throw new \RuntimeException('Failed to start the session: already started by PHP.');
        }

        if (filter_var(\ini_get('session.use_cookies'), \FILTER_VALIDATE_BOOL) && headers_sent($file, $line)) {
            throw new \RuntimeException(\sprintf('Failed to start the session because headers have already been sent by "%s" at line %d.', $file, $line));
        }

        $sessionId = $_COOKIE[session_name()] ?? null;
        /*
         * Explanation of the session ID regular expression: `/^[a-zA-Z0-9,-]{22,250}$/`.
         *
         * ---------- Part 1
         *
         * The part `[a-zA-Z0-9,-]` corresponds to the character range when PHP's `session.sid_bits_per_character` is set to 6.
         * See https://php.net/session.configuration#ini.session.sid-bits-per-character
         *
         * ---------- Part 2
         *
         * The part `{22,250}` defines the acceptable length range for session IDs.
         * See https://php.net/session.configuration#ini.session.sid-length
         * Allowed values are integers between 22 and 256, but we use 250 for the max.
         *
         * Where does the 250 come from?
         * - The length of Windows and Linux filenames is limited to 255 bytes. Then the max must not exceed 255.
         * - The session filename prefix is `sess_`, a 5 bytes string. Then the max must not exceed 255 - 5 = 250.
         *
         * ---------- Conclusion
         *
         * The parts 1 and 2 prevent the warning below:
         * `PHP Warning: SessionHandler::read(): Session ID is too long or contains illegal characters. Only the A-Z, a-z, 0-9, "-", and "," characters are allowed.`
         *
         * The part 2 prevents the warning below:
         * `PHP Warning: SessionHandler::read(): open(filepath, O_RDWR) failed: No such file or directory (2).`
         */
        if ($sessionId && $this->saveHandler instanceof AbstractProxy && 'files' === $this->saveHandler->getSaveHandlerName() && !preg_match('/^[a-zA-Z0-9,-]{22,250}$/', $sessionId)) {
            // the session ID in the header is invalid, create a new one
            session_id(session_create_id());
        }

        // ok to try and start the session
        if (!session_start()) {
            throw new \RuntimeException('Failed to start the session.');
        }

        $this->loadSession();

        return true;
    }

    public function getId(): string
    {
        return $this->saveHandler->getId();
    }

    public function setId(string $id): void
    {
        $this->saveHandler->setId($id);
    }

    public function getName(): string
    {
        return $this->saveHandler->getName();
    }

    public function setName(string $name): void
    {
        $this->saveHandler->setName($name);
    }

    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'status' => static fn () => session_status(),
                'headers' => static fn () => headers_sent(),
                'lifetime_changed' => static fn () => $lifetime != \ini_get('session.cookie_lifetime'),
                'save' => fn () => $this->save(),
                'lifetime' => static function () use ($lifetime) { ini_set('session.cookie_lifetime', $lifetime); },
                'start' => fn () => $this->start(),
                'stamp' => fn () => $this->metadataBag->stampNew(),
                'regenerate' => static fn () => session_regenerate_id($destroy),
            ];
            try {
                return symfony_rust_storage_regenerate($destroy, $lifetime, [&$calls]);
            } finally {
                $calls = [];
            }
        }

        // Cannot regenerate the session ID for non-active sessions.
        if (\PHP_SESSION_ACTIVE !== session_status()) {
            return false;
        }

        if (headers_sent()) {
            return false;
        }

        if (null !== $lifetime && $lifetime != \ini_get('session.cookie_lifetime')) {
            $this->save();
            ini_set('session.cookie_lifetime', $lifetime);
            $this->start();
        }

        if ($destroy) {
            $this->metadataBag->stampNew();
        }

        return session_regenerate_id($destroy);
    }

    public function save(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $session = $_SESSION;
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            // The native iterator writes getStorageKey() before invoking any offset callback.
            /** @var string|null $key */
            $key = null;
            $previousHandler = null;
            $calls = [
                'bags' => fn () => $this->bags,
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $value) {
                        yield $value;
                    }
                },
                'key' => static function () use (&$bag) { return $bag->getStorageKey(); },
                'data' => static fn () => $_SESSION ?? null,
                'empty' => static function () use (&$key) { return empty($_SESSION[$key]); },
                'unset' => static function () use (&$key) { unset($_SESSION[$key]); },
                'session' => static fn () => $_SESSION,
                'metadata_key' => fn () => $this->metadataBag->getStorageKey(),
                'keys' => static fn () => array_keys($_SESSION),
                'restore' => static function () use (&$session) { $_SESSION = $session; },
                'closed' => function () { $this->closed = true; },
                'stopped' => function () { $this->started = false; },
                'write' => function () use (&$previousHandler, &$calls) {
                    // Register error handler to add information about the current save handler
                    $previousHandler = set_error_handler(function ($type, $msg, $file, $line) use (&$previousHandler) {
                        if (\E_WARNING === $type && str_starts_with($msg, 'session_write_close():')) {
                            $handler = $this->saveHandler instanceof SessionHandlerProxy ? $this->saveHandler->getHandler() : $this->saveHandler;
                            $msg = \sprintf('session_write_close(): Failed to write session data with "%s" handler', $handler::class);
                        }

                        return $previousHandler ? $previousHandler($type, $msg, $file, $line) : false;
                    });

                    try {
                        session_write_close();
                    } finally {
                        restore_error_handler();

                        symfony_rust_bag_storage_restore([&$calls]);
                    }
                },
            ];
            try {
                symfony_rust_bag_storage_save([&$calls, &$bags, &$bag, &$key]);
            } finally {
                $calls = [];
                try {
                    $session = null;
                } finally {
                    try {
                        $bags = null;
                    } finally {
                        try {
                            $bag = null;
                        } finally {
                            try {
                                $key = null;
                            } finally {
                                $previousHandler = null;
                            }
                        }
                    }
                }
            }

            return;
        }

        // Store a copy so we can restore the bags in case the session was not left empty
        $session = $_SESSION;

        foreach ($this->bags as $bag) {
            if (empty($_SESSION[$key = $bag->getStorageKey()])) {
                unset($_SESSION[$key]);
            }
        }
        if ($_SESSION && [$key = $this->metadataBag->getStorageKey()] === array_keys($_SESSION)) {
            unset($_SESSION[$key]);
        }

        // Register error handler to add information about the current save handler
        $previousHandler = set_error_handler(function ($type, $msg, $file, $line) use (&$previousHandler) {
            if (\E_WARNING === $type && str_starts_with($msg, 'session_write_close():')) {
                $handler = $this->saveHandler instanceof SessionHandlerProxy ? $this->saveHandler->getHandler() : $this->saveHandler;
                $msg = \sprintf('session_write_close(): Failed to write session data with "%s" handler', $handler::class);
            }

            return $previousHandler ? $previousHandler($type, $msg, $file, $line) : false;
        });

        try {
            session_write_close();
        } finally {
            restore_error_handler();

            // Restore only if not empty
            if ($_SESSION) {
                $_SESSION = $session;
            }
        }

        $this->closed = true;
        $this->started = false;
    }

    public function clear(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            $calls = [
                'bags' => fn () => $this->bags,
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $value) {
                        yield $value;
                    }
                },
                'clear' => static function () use (&$bag) { $bag->clear(); },
                'reset' => static function () { $_SESSION = []; },
                'load' => fn () => $this->loadSession(),
            ];
            try {
                symfony_rust_bag_storage_clear([&$calls, &$bags, &$bag]);
            } finally {
                $calls = [];
                try {
                    $bags = null;
                } finally {
                    $bag = null;
                }
            }

            return;
        }

        // clear out the bags
        foreach ($this->bags as $bag) {
            $bag->clear();
        }

        // clear out the session
        $_SESSION = [];

        // reconnect the bags to the session
        $this->loadSession();
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'started' => fn () => $this->started,
                'error' => static fn () => throw new \LogicException('Cannot register a bag when the session is already started.'),
                'assign' => function () use ($bag) { $this->bags[$bag->getName()] = $bag; },
            ];
            try {
                symfony_rust_bag_storage_register([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if ($this->started) {
            throw new \LogicException('Cannot register a bag when the session is already started.');
        }

        $this->bags[$bag->getName()] = $bag;
    }

    public function getBag(string $name): SessionBagInterface
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'present' => fn () => isset($this->bags[$name]),
                'error' => static fn () => throw new \InvalidArgumentException(\sprintf('The SessionBagInterface "%s" is not registered.', $name)),
                'started' => fn () => $this->started,
                'active' => fn () => $this->saveHandler->isActive(),
                'load' => fn () => $this->loadSession(),
                'start' => fn () => $this->start(),
                'read' => fn () => $this->bags[$name],
            ];
            try {
                return symfony_rust_bag_storage_bag([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (!isset($this->bags[$name])) {
            throw new \InvalidArgumentException(\sprintf('The SessionBagInterface "%s" is not registered.', $name));
        }

        if (!$this->started && $this->saveHandler->isActive()) {
            $this->loadSession();
        } elseif (!$this->started) {
            $this->start();
        }

        return $this->bags[$name];
    }

    public function setMetadataBag(?MetadataBag $metaBag): void
    {
        $this->metadataBag = $metaBag ?? new MetadataBag();
    }

    /**
     * Gets the MetadataBag.
     */
    public function getMetadataBag(): MetadataBag
    {
        return $this->metadataBag;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * Sets session.* ini variables.
     *
     * For convenience we omit 'session.' from the beginning of the keys.
     * Explicitly ignores other ini keys.
     *
     * @param array $options Session ini directives [key => value]
     *
     * @see https://php.net/session.configuration
     */
    public function setOptions(array $options): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var array|null $validOptions */
            $validOptions = null;
            $key = null;
            $value = null;
            $directive = null;
            // Detach native traces without changing references retained by PHP callbacks.
            $state = [&$validOptions, &$key, &$value, &$directive];
            $calls = [
                'headers' => static fn () => headers_sent(),
                'status' => static fn () => session_status(),
                // Keep temporary arguments non-referenceable by namespace overrides.
                'valid' => static fn (array $names) => array_flip([...$names]),
                'options' => static function () use (&$options) { return $options; },
                'present' => static function () use (&$validOptions, &$key) { return isset($validOptions[$key]); },
                'write' => static function () use (&$directive, &$value) { ini_set(''.$directive, $value); },
            ];
            try {
                symfony_rust_config_storage_options([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    $options = [];
                } finally {
                    try {
                        unset($validOptions);
                    } finally {
                        try {
                            unset($key);
                        } finally {
                            try {
                                unset($value);
                            } finally {
                                unset($directive);
                            }
                        }
                    }
                }
            }

            return;
        }

        if (headers_sent() || \PHP_SESSION_ACTIVE === session_status()) {
            return;
        }

        $validOptions = array_flip([
            'cache_expire', 'cache_limiter', 'cookie_domain', 'cookie_httponly',
            'cookie_lifetime', 'cookie_path', 'cookie_secure', 'cookie_samesite',
            'gc_divisor', 'gc_maxlifetime', 'gc_probability',
            'lazy_write', 'name',
            'serialize_handler', 'use_strict_mode', 'use_cookies',
        ]);

        foreach ($options as $key => $value) {
            if (isset($validOptions[$key])) {
                if ('cookie_secure' === $key && 'auto' === $value) {
                    continue;
                }
                ini_set('session.'.$key, $value);
            }
        }
    }

    /**
     * Registers session save handler as a PHP session handler.
     *
     * To use internal PHP session save handlers, override this method using ini_set with
     * session.save_handler and session.save_path e.g.
     *
     *     ini_set('session.save_handler', 'files');
     *     ini_set('session.save_path', '/tmp');
     *
     * or pass in a \SessionHandler instance which configures session.save_handler in the
     * constructor, for a template see NativeFileSessionHandler.
     *
     * @see https://php.net/session-set-save-handler
     * @see https://php.net/sessionhandlerinterface
     * @see https://php.net/sessionhandler
     *
     * @throws \InvalidArgumentException
     */
    public function setSaveHandler(AbstractProxy|\SessionHandlerInterface|null $saveHandler): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'proxy' => static function () use (&$saveHandler) { return $saveHandler instanceof AbstractProxy; },
                'interface' => static function () use (&$saveHandler) { return $saveHandler instanceof \SessionHandlerInterface; },
                'wrap' => static function () use (&$saveHandler) { $saveHandler = new SessionHandlerProxy($saveHandler); },
                'default' => static function () use (&$saveHandler) { $saveHandler = new SessionHandlerProxy(new StrictSessionHandler(new \SessionHandler())); },
                'publish' => function () use (&$saveHandler) { $this->saveHandler = $saveHandler; },
                'headers' => static fn () => headers_sent(),
                'status' => static fn () => session_status(),
                'current_proxy' => fn () => $this->saveHandler instanceof SessionHandlerProxy,
                'register' => function () { session_set_save_handler($this->saveHandler, false); },
            ];
            try {
                symfony_rust_config_storage_handler([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        // Wrap $saveHandler in proxy and prevent double wrapping of proxy
        if (!$saveHandler instanceof AbstractProxy && $saveHandler instanceof \SessionHandlerInterface) {
            $saveHandler = new SessionHandlerProxy($saveHandler);
        } elseif (!$saveHandler instanceof AbstractProxy) {
            $saveHandler = new SessionHandlerProxy(new StrictSessionHandler(new \SessionHandler()));
        }
        $this->saveHandler = $saveHandler;

        if (headers_sent() || \PHP_SESSION_ACTIVE === session_status()) {
            return;
        }

        if ($this->saveHandler instanceof SessionHandlerProxy) {
            session_set_save_handler($this->saveHandler, false);
        }
    }

    /**
     * Load the session with attributes.
     *
     * After starting the session, PHP retrieves the session from whatever handlers
     * are set to (either PHP's internal, or a custom save handler set with session_set_save_handler()).
     * PHP takes the return value from the read() handler, unserializes it
     * and populates $_SESSION with the result automatically.
     */
    protected function loadSession(?array &$session = null): void
    {
        if (null === $session) {
            $session = &$_SESSION;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var SessionBagInterface[]|null $bags */
            $bags = null;
            /** @var SessionBagInterface|null $bag */
            $bag = null;
            // The native iterator writes getStorageKey() before invoking any offset callback.
            /** @var string|null $key */
            $key = null;
            $calls = [
                'bags' => fn () => array_merge($this->bags, [$this->metadataBag]),
                'iterate' => static function () use (&$bags) {
                    foreach ($bags as $value) {
                        yield $value;
                    }
                },
                'key' => static function () use (&$bag) { return $bag->getStorageKey(); },
                'data' => static function &() use (&$session) { return $session; },
                'keep' => static function () use (&$session, &$key) { $session[$key] = $session[$key]; },
                'empty' => static function () use (&$session, &$key) { $session[$key] = []; },
                'normalize' => static function () use (&$session, &$key) { $session[$key] = isset($session[$key]) && \is_array($session[$key]) ? $session[$key] : []; },
                'initialize' => static function () use (&$bag, &$session, &$key) { $bag->initialize($session[$key]); },
                'started' => function () { $this->started = true; },
                'opened' => function () { $this->closed = false; },
            ];
            try {
                symfony_rust_bag_storage_load([&$calls, &$bags, &$bag, &$key]);
            } finally {
                $calls = [];
                try {
                    $bags = null;
                } finally {
                    try {
                        $bag = null;
                    } finally {
                        $key = null;
                    }
                }
            }

            return;
        }

        $bags = array_merge($this->bags, [$this->metadataBag]);

        foreach ($bags as $bag) {
            $key = $bag->getStorageKey();
            $session[$key] = isset($session[$key]) && \is_array($session[$key]) ? $session[$key] : [];
            $bag->initialize($session[$key]);
        }

        $this->started = true;
        $this->closed = false;
    }
}
