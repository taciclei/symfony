<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function array_pop as popLastStackRequest;
use function symfony_rust_stack_head as firstStackRequest;
use function symfony_rust_stack_lookup as lookupStackRequest;
use function symfony_rust_stack_pop as popStackRequest;
use function symfony_rust_stack_seed as seedStackRequests;
use function symfony_rust_stack_session_target as stackSessionTarget;

/**
 * Gives access to the current, main and parent requests, and to the session.
 *
 * @author Benjamin Eberlei <kontakt@beberlei.de>
 */
class RequestStack
{
    /**
     * @var Request[]
     */
    private array $requests = [];

    /**
     * @param Request[] $requests
     */
    public function __construct(array $requests = [])
    {
        if (\extension_loaded('symfony_rust')) {
            if (!$requests || seedStackRequests($this, $requests)) {
                return;
            }

            /** @var Request|null $request */
            $request = null;
            try {
                symfony_rust_stack_initialize($requests, [&$request], function () use (&$request): void { $this->push($request); });
            } finally {
                $request = null;
            }

            return;
        }

        foreach ($requests as $request) {
            $this->push($request);
        }
    }

    /**
     * Pushes a Request on the stack.
     *
     * This method should generally not be called directly as the stack
     * management should be taken care of by the application itself.
     */
    public function push(Request $request): void
    {
        $this->requests[] = $request;
    }

    /**
     * Pops the current request from the stack.
     *
     * This operation lets the current request go out of scope.
     *
     * This method should generally not be called directly as the stack
     * management should be taken care of by the application itself.
     */
    public function pop(): ?Request
    {
        if (\extension_loaded('symfony_rust')) {
            if (false !== $request = popStackRequest($this)) {
                return $request;
            }

            return symfony_rust_stack_nonempty([
                'requests' => fn () => $this->requests,
                'builtin' => fn () => popLastStackRequest($this->requests),
                'read' => fn () => array_pop($this->requests),
            ]);
        }

        if (!$this->requests) {
            return null;
        }

        return array_pop($this->requests);
    }

    public function getCurrentRequest(): ?Request
    {
        if (\extension_loaded('symfony_rust')) {
            if (self::class === static::class) {
                return lookupStackRequest($this->requests, 1);
            }

            return symfony_rust_stack_offset(1, [
                'requests' => fn () => $this->requests,
                'read' => fn ($position) => $this->requests[$position] ?? null,
            ]);
        }

        return $this->requests[\count($this->requests) - 1] ?? null;
    }

    /**
     * Gets the main request.
     *
     * Be warned that making your code aware of the main request
     * might make it un-compatible with other features of your framework
     * like ESI support.
     */
    public function getMainRequest(): ?Request
    {
        if (\extension_loaded('symfony_rust')) {
            if (self::class === static::class) {
                return firstStackRequest($this->requests);
            }

            return symfony_rust_stack_nonempty([
                'requests' => fn () => $this->requests,
                'read' => fn () => $this->requests[0],
            ]);
        }

        if (!$this->requests) {
            return null;
        }

        return $this->requests[0];
    }

    /**
     * Returns the parent request of the current.
     *
     * Be warned that making your code aware of the parent request
     * might make it un-compatible with other features of your framework
     * like ESI support.
     *
     * If current Request is the main request, it returns null.
     */
    public function getParentRequest(): ?Request
    {
        if (\extension_loaded('symfony_rust')) {
            if (self::class === static::class) {
                return lookupStackRequest($this->requests, 2);
            }

            return symfony_rust_stack_offset(2, [
                'requests' => fn () => $this->requests,
                'read' => fn ($position) => $this->requests[$position] ?? null,
            ]);
        }

        $pos = \count($this->requests) - 2;

        return $this->requests[$pos] ?? null;
    }

    /**
     * Gets the current session.
     *
     * @throws SessionNotFoundException
     */
    public function getSession(): SessionInterface
    {
        if (\extension_loaded('symfony_rust')) {
            if (false === $session = stackSessionTarget($this)) {
                throw new SessionNotFoundException();
            }
            if (null !== $session) {
                return $session instanceof SessionInterface ? $session : $session->getSession();
            }

            $request = null;
            try {
                return symfony_rust_stack_session([&$request], [
                    'requests' => fn () => $this->requests,
                    'read' => function ($position) use (&$request): void { $request = $this->requests[$position] ?? null; },
                    'has' => static function () use (&$request) { return $request->hasSession(); },
                    'session' => static function () use (&$request) { return $request->getSession(); },
                    'missing' => static fn () => throw new SessionNotFoundException(),
                ]);
            } finally {
                $request = null;
            }
        }

        $request = $this->requests[\count($this->requests) - 1] ?? null;
        if (null !== $request && $request->hasSession()) {
            return $request->getSession();
        }

        throw new SessionNotFoundException();
    }

    public function resetRequestFormats(): void
    {
        static $resetRequestFormats;
        $resetRequestFormats ??= \Closure::bind(static fn () => self::$formats = null, null, Request::class);
        $resetRequestFormats();
    }
}
