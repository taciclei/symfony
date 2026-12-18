<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

final class SessionObjectTest extends TestCase
{
    public function testSessionCanCastToFalse()
    {
        $session = new EmptyXmlSession('<session/>');
        self::assertFalse((bool) $session);
        $request = new Request();
        $request->setSession($session);
        $stack = new RequestStack([$request]);
        self::assertSame($session, $request->getSession());
        self::assertSame($session, $stack->getSession());
        $request->setSessionFactory(static fn () => $session);
        self::assertSame($session, $stack->getSession());
        self::assertSame($session, $stack->getSession());
    }
}

// An empty SimpleXMLElement casts to false. Neither getter should call a session method.
final class EmptyXmlSession extends SimpleXMLElement implements SessionInterface
{
    public function start(): bool
    {
        throw new BadMethodCallException();
    }

    public function getId(): string
    {
        throw new BadMethodCallException();
    }

    public function setId(string $id): void
    {
        throw new BadMethodCallException();
    }

    public function setName(string $name): void
    {
        throw new BadMethodCallException();
    }

    public function invalidate(?int $lifetime = null): bool
    {
        throw new BadMethodCallException();
    }

    public function migrate(bool $destroy = false, ?int $lifetime = null): bool
    {
        throw new BadMethodCallException();
    }

    public function save(): void
    {
        throw new BadMethodCallException();
    }

    public function has(string $name): bool
    {
        throw new BadMethodCallException();
    }

    public function get(string $name, mixed $default = null): mixed
    {
        throw new BadMethodCallException();
    }

    public function set(string $name, mixed $value): void
    {
        throw new BadMethodCallException();
    }

    public function all(): array
    {
        throw new BadMethodCallException();
    }

    public function replace(array $attributes): void
    {
        throw new BadMethodCallException();
    }

    public function remove(string $name): mixed
    {
        throw new BadMethodCallException();
    }

    public function clear(): void
    {
        throw new BadMethodCallException();
    }

    public function isStarted(): bool
    {
        throw new BadMethodCallException();
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        throw new BadMethodCallException();
    }

    public function getBag(string $name): SessionBagInterface
    {
        throw new BadMethodCallException();
    }

    public function getMetadataBag(): MetadataBag
    {
        throw new BadMethodCallException();
    }
}
