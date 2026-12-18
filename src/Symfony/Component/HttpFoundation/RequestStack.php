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
use Symfony\Component\HttpFoundation\Internal\RequestStackMethods;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function array_pop as popLastStackRequest;
use function symfony_rust_stack_seed as seedStackRequests;
use function symfony_rust_stack_session_target as stackSessionTarget;

if (!\extension_loaded('symfony_rust') || !trait_exists(RequestStackMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestStackMethods.php';
}

/**
 * Gives access to the current, main and parent requests, and to the session.
 *
 * @author Benjamin Eberlei <kontakt@beberlei.de>
 */
class RequestStack
{
    use RequestStackMethods;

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

    // Keep private property reads in named methods. Under tracing JIT a
    // closure can otherwise select a child's public $requests property.
    private function stackRequests(): array
    {
        return $this->requests;
    }

    private function readMainRequest(): mixed
    {
        return $this->requests[0];
    }

    private function readRequestAt(int $position): mixed
    {
        return $this->requests[$position] ?? null;
    }

    private function popLastRequest(): mixed
    {
        return popLastStackRequest($this->requests);
    }

    private function popWithOverride(): mixed
    {
        return array_pop($this->requests);
    }

    private function readStack(int $offset): mixed
    {
        if (-1 === $offset) {
            if (!\extension_loaded('symfony_rust')) {
                return $this->popWithOverride();
            }

            return symfony_rust_stack_nonempty([
                'requests' => $this->stackRequests(...),
                'builtin' => $this->popLastRequest(...),
                'read' => $this->popWithOverride(...),
            ]);
        }
        if (0 === $offset) {
            return symfony_rust_stack_nonempty([
                'requests' => $this->stackRequests(...),
                'read' => $this->readMainRequest(...),
            ]);
        }

        return symfony_rust_stack_offset($offset, [
            'requests' => $this->stackRequests(...),
            'read' => $this->readRequestAt(...),
        ]);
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
                    'requests' => $this->stackRequests(...),
                    'read' => function ($position) use (&$request): void { $request = $this->readRequestAt($position); },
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
