<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use ProxyManager\Proxy\LazyLoadingInterface;
use Symfony\Component\VarExporter\LazyObjectInterface;

use function symfony_rust_reset_call as resetCall;
use function symfony_rust_reset_services as resetServices;
use function symfony_rust_tagged_reset as resetCalls;

/**
 * Resets provided services.
 *
 * @author Alexander M. Turek <me@derrabus.de>
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @final since Symfony 8.2
 */
class ServicesResetter implements ServicesResetterInterface
{
    /**
     * @var array<class-string, \ReflectionClass>
     */
    private static array $reflectors = [];

    /**
     * @param \Traversable<string, object>                                               $resettableServices
     * @param array<string, string|list<string|array{string, bool, 'flag'|'only'|null}>> $resetMethods
     * @param list<array{bool, string, string}>                                          $sources            Where $resettableServices finds its services in $container: whether the service is public, its id, and its key in $resetMethods
     */
    public function __construct(
        private \Traversable $resettableServices,
        private array $resetMethods,
        private ?\WeakMap $resetMap = null,
        private ?Container $container = null,
        private array $sources = [],
    ) {
    }

    /**
     * @param bool $shutdown Whether the services are being shut down
     *
     * @psalm-suppress UndefinedFunction
     */
    public function reset(bool $shutdown = false): void
    {
        $throwable = null;
        $native = \defined('SYMFONY_RUST_ABI_1');
        $single = $native && \function_exists('symfony_rust_reset_call');

        try {
            $services = $this->resettableServices;

            if ($native && !$shutdown && ($sources = $this->sources) && ($container = $this->container) && \function_exists('symfony_rust_reset_services')) {
                // between two requests, a compiled container is read without running its generator
                $current = null;
                $position = 0;
                while (!\is_bool($step = resetServices($this, $container, $sources, $position, $current))) {
                    if (\is_array($step)) {
                        [$step, $e] = $step;
                        $throwable ??= $e;
                        unset($e);
                        if (!isset($sources[$step])) {
                            $step = true;
                            break;
                        }
                    }

                    // the native loop stops on each service that needs PHP, before calling any of its methods
                    $id = $sources[$step][2];
                    $position = $step + 1;
                    if (!$single || null === $calls = resetCall($current, $this->resetMethods[$id] ?? null, false)) {
                        $this->resetInstance($current, (array) $this->resetMethods[$id], $throwable, false, true);
                    } elseif ($calls) {
                        $this->callMethods($current, (array) $calls, $throwable);
                    }
                }
                if ($step) {
                    // as after a loop, but the arguments of an exception can hold the other variable
                    $service = $current;
                    $services = [];
                }
                $current = null;
            }

            foreach ($services as $id => $service) {
                if (!$single || null === $calls = resetCall($service, $this->resetMethods[$id] ?? null, $shutdown)) {
                    $this->resetInstance($service, (array) $this->resetMethods[$id], $throwable, $shutdown, $native);

                    continue;
                }

                // Most services have a single method to call, or none.
                if (\is_string($calls)) {
                    try {
                        $service->$calls();
                    } catch (\Throwable $e) {
                        $throwable ??= $e;
                        unset($e);
                    }
                } elseif ($calls) {
                    $this->callMethods($service, $calls, $throwable);
                }
            }

            if (null !== $this->resetMap) {
                foreach ($this->resetMap as $service => $methods) {
                    $this->resetInstance($service, $methods, $throwable, $shutdown, $native);
                }
            }
        } finally {
            if ($shutdown) {
                $this->resettableServices = new \EmptyIterator();
                $this->resetMethods = [];
                $this->resetMap = $this->container = null;
                $this->sources = [];
            }
        }

        if (null !== $throwable) {
            throw $throwable;
        }
    }

    /**
     * @param list<string|array{string, bool, 'flag'|'only'|null}> $methods
     *
     * @psalm-suppress UndefinedClass
     */
    private function resetInstance(object $service, array $methods, ?\Throwable &$throwable, bool $shutdown, bool $native): void
    {
        // A prepared list contains names for ordinary calls and the original
        // tuples for methods that accept the shutdown argument.
        $calls = $native ? resetCalls($service, $methods, $shutdown) : null;
        if (\is_array($calls)) {
            $this->callMethods($service, $calls, $throwable);

            return;
        }

        // False means the native lazy check passed but some entries require
        // live PHP lookups. Null leaves the lazy check to the proxy itself.
        if (null === $calls && (
            ($service instanceof LazyObjectInterface && !$service->isLazyObjectInitialized(true))
            || ($service instanceof LazyLoadingInterface && !$service->isProxyInitialized())
            || (self::$reflectors[$service::class] ??= new \ReflectionClass($service))->isUninitializedLazyObject($service)
        )) {
            return;
        }

        foreach ($methods as $resetMethod) {
            if (\is_array($resetMethod)) {
                if (!isset($resetMethod[0])) {
                    // a container compiled by an older 8.2-dev lists the methods as [$method => $onShutdown]
                    $resetMethod = [ltrim(key($resetMethod), '?'), '?' === key($resetMethod)[0], current($resetMethod)];
                }

                [$resetMethod, $optional, $onShutdown] = $resetMethod;

                if (!$shutdown && 'only' === $onShutdown) {
                    continue;
                }
            } else {
                $onShutdown = null;
                if ($optional = '?' === $resetMethod[0]) {
                    $resetMethod = substr($resetMethod, 1);
                }
            }

            if ($optional && !method_exists($service, $resetMethod)) {
                continue;
            }

            try {
                if ($shutdown && 'flag' === $onShutdown) {
                    $service->$resetMethod(true);
                } else {
                    $service->$resetMethod();
                }
            } catch (\Throwable $e) {
                // failing to reset one service should not prevent resetting the remaining ones
                $throwable ??= $e;
            }
        }
    }

    /**
     * @param list<string|array{string, bool, 'flag'}> $calls
     */
    private function callMethods(object $service, array $calls, ?\Throwable &$throwable): void
    {
        foreach ($calls as $call) {
            try {
                if (\is_string($call)) {
                    $service->$call();
                } else {
                    $service->{$call[0]}(true);
                }
            } catch (\Throwable $e) {
                $throwable ??= $e;
            }
        }
    }
}

if (!class_exists('Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter', false)) {
    class_alias(ServicesResetter::class, 'Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter');
}
