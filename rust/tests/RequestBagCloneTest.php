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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RequestBagCloneTest extends TestCase
{
    public function testAllBagsAreCopiedAndTheSessionStaysShared()
    {
        $object = new stdClass();
        $session = new Session(new MockArraySessionStorage());
        $original = new Request(['q' => 'query'], ['p' => 'body'], ['object' => $object], ['cookie' => 'value'], [], ['HTTP_EXAMPLE' => 'original'], 'payload');
        $original->setSession($session);
        $copy = clone $original;
        foreach (['query', 'request', 'attributes', 'cookies', 'files', 'server', 'headers'] as $name) {
            self::assertNotSame($original->$name, $copy->$name);
            self::assertSame($original->$name->all(), $copy->$name->all());
        }
        $copy->query->set('q', 'changed');
        $copy->headers->set('Example', 'changed');
        self::assertSame('query', $original->query->get('q'));
        self::assertSame('original', $original->headers->get('Example'));
        self::assertSame($session, $copy->getSession());
        self::assertSame($object, $copy->attributes->get('object'));
        self::assertSame('payload', $copy->getContent());
    }

    public function testTwoPropertiesPointingAtTheSameBagGetIndependentCopies()
    {
        $original = new Request(['same' => 'value']);
        new ReflectionProperty(Request::class, 'request')->setRawValue($original, $original->query);
        $copy = clone $original;
        self::assertSame($original->query, $original->request);
        self::assertNotSame($original->query, $copy->query);
        self::assertNotSame($original->request, $copy->request);
        self::assertNotSame($copy->request, $copy->query);
        $copy->request->remove('same');
        self::assertSame('value', $copy->query->get('same'));
    }

    public function testAnOverriddenHeaderCloneCanThrowAfterEarlierWrites()
    {
        $original = new Request();
        $original = clone $original;
        $first = $original->query;
        $last = $original->server;
        $headers = new class extends HeaderBag {
            public int $calls = 0;

            public function __clone()
            {
                ++$this->calls;
                throw new LogicException('stop at headers');
            }
        };
        new ReflectionProperty(Request::class, 'headers')->setRawValue($original, $headers);
        try {
            $original->__clone();
            self::fail('The header clone should fail.');
        } catch (LogicException $error) {
            self::assertSame('stop at headers', $error->getMessage());
        }
        self::assertNotSame($first, $original->query);
        self::assertNotSame($last, $original->server);
        self::assertSame($headers, $original->headers);
        self::assertSame(0, $headers->calls);
        self::assertFalse(new ReflectionProperty(Request::class, 'writingBags')->getValue());
    }

    public function testInheritedPropertyHooksObserveTheOriginalOrder()
    {
        $original = new class extends Request {
            public array $writes = [];

            public InputBag $query {
                set {
                    $this->writes[] = 'query';
                    $this->query = $value;
                }
            }

            public InputBag $request {
                set {
                    $this->writes[] = 'request';
                    $this->request = $value;
                }
            }
        };
        $original->writes = [];
        $copy = clone $original;
        self::assertSame(['query', 'request'], $copy->writes);
        self::assertSame([], $original->writes);
        self::assertNotSame($original->query, $copy->query);
        self::assertNotSame($original->request, $copy->request);
    }
}
