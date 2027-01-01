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
use Symfony\Component\HttpFoundation\Internal\RequestStackReset;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function symfony_rust_stack_seed as seedStackRequests;
use function symfony_rust_stack_session_target as stackSessionTarget;

if (!\defined('SYMFONY_RUST_TRAITS_1')) {
    if (\defined('SYMFONY_RUST_ABI_1')) {
        require_once __DIR__.'/Internal/RequestStackMethods.php';
        require_once __DIR__.'/Internal/RequestStackReset.php';
    } else {
        require_once __DIR__.'/Internal/PhpMethods.php';
    }
}

/**
 * Gives access to the current, main and parent requests, and to the session.
 *
 * @author Benjamin Eberlei <kontakt@beberlei.de>
 */
class RequestStack
{
    // Import the reset last to preserve the original public method order.
    use RequestStackMethods;
    use RequestStackReset;

    /**
     * @var Request[]
     */
    private array $requests = [];

    /**
     * @param Request[] $requests
     */
    public function __construct(array $requests = [])
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (!$requests || seedStackRequests($this, $requests)) {
                return;
            }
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

    private function popWithOverride(): mixed
    {
        return array_pop($this->requests);
    }

    private function readStack(int $offset): mixed
    {
        return match ($offset) {
            -1 => $this->requests ? $this->popWithOverride() : null,
            0 => $this->requests ? $this->requests[0] : null,
            default => $this->requests[\count($this->requests) - $offset] ?? null,
        };
    }

    private function readStackSession(): SessionInterface
    {
        if (false === $session = stackSessionTarget($this)) {
            throw new SessionNotFoundException();
        }
        if (null !== $session) {
            return $session instanceof SessionInterface ? $session : $session->getSession();
        }

        $request = $this->requests[\count($this->requests) - 1] ?? null;
        if (null !== $request && $request->hasSession()) {
            return $request->getSession();
        }

        throw new SessionNotFoundException();
    }
}
