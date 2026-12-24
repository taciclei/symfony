<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Predis {
    // The isolated boundary runtime has no Predis dependency.
    if (!interface_exists(ClientInterface::class)) {
        interface ClientInterface
        {
        }
    }
}

namespace Predis\Response {
    if (!interface_exists(ErrorInterface::class)) {
        interface ErrorInterface
        {
        }
    }
}

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function redis_policy_event(string $name, mixed ...$arguments): void
    {
        if (!isset($GLOBALS['redis_policy'])) {
            return;
        }
        $state = &$GLOBALS['redis_policy'];
        $state['events'][] = [$name, $arguments];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $state['target']) {
                $state['observed'] = true;
                $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
            }
        }
    }
    function array_diff($array, ...$others)
    {
        redis_policy_event('difference', $array, ...$others);

        return ('array_diff')($array, ...$others);
    }
}

namespace {
    class RedisPolicyClient implements Predis\ClientInterface
    {
        public array $responses = [];

        public function getCommandFactory()
        {
        }

        public function getProfile()
        {
        }

        public function getOptions()
        {
        }

        public function connect()
        {
        }

        public function disconnect()
        {
        }

        public function getConnection()
        {
        }

        public function createCommand($method, $arguments = [])
        {
        }

        public function executeCommand(Predis\Command\CommandInterface $command)
        {
        }

        public function __call($method, $arguments)
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\redis_policy_event($method, ...$arguments);
            $value = $this->responses[$method] ?? null;

            return $value instanceof Closure ? $value(...$arguments) : $value;
        }
    }
    class RedisPolicyResetClient extends RedisPolicyClient implements Symfony\Contracts\Service\ResetInterface
    {
        public function reset(): void
        {
            $this->__call('reset', []);
        }
    }
    class RedisPolicyError implements Predis\Response\ErrorInterface
    {
        public function getMessage()
        {
            return 'error';
        }

        public function getErrorType()
        {
            return 'ERR';
        }

        public function __toString(): string
        {
            return 'ERR error';
        }
    }
    class RedisPolicyHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler
    {
        public function readRaw(string $id): string|false
        {
            return $this->doRead($id);
        }

        public function writeRaw(string $id, string $value): bool
        {
            return $this->doWrite($id, $value);
        }

        public function destroyRaw(string $id): bool
        {
            return $this->doDestroy($id);
        }

        public function destroy(#[SensitiveParameter] string $id): bool
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\redis_policy_event('destroy', $id);

            return false;
        }
    }
}
