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

final class RequestDataMethodsTest extends TestCase
{
    public function testMethodSignaturesAndArguments()
    {
        $request = new Request(content: "A\0\xff");
        foreach (['getContent' => '', 'preferSafeContent' => 'bool', 'getClientIps' => 'array'] as $name => $return) {
            $method = new ReflectionMethod($request, $name);
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(Request::class, $method->getDeclaringClass()->name);
            self::assertSame($return, (string) $method->getReturnType());
            self::assertSame(0, $method->getNumberOfRequiredParameters());
            self::assertCount('getContent' === $name ? 1 : 0, $method->getParameters());
            self::assertSame($request->$name(), $request->$name(false, 1));
        }
        $flag = new ReflectionMethod($request, 'getContent')->getParameters()[0];
        self::assertSame('asResource', $flag->name);
        self::assertSame('bool', (string) $flag->getType());
        self::assertFalse($flag->getDefaultValue());
        self::assertFalse($flag->isPassedByReference());
        self::assertSame("A\0\xff", $request->getContent(asResource: '0'));

        try {
            eval('declare(strict_types=1); $request->getContent(1);');
            self::fail('A strict call should reject an integer flag.');
        } catch (TypeError $error) {
            self::assertStringContainsString(Request::class.'::getContent(): Argument #1 ($asResource) must be of type bool, int given, called in '.__FILE__, $error->getMessage());
        }
    }

    public function testLiveBodyReferenceChangesBetweenStringAndHandle()
    {
        $request = new Request();
        $body = '0';
        (function () use (&$body) { $this->content = &$body; })->call($request);
        self::assertSame('0', $request->getContent());
        $body = fopen('php://temp', 'r+');
        try {
            fwrite($body, "x\0\xff");
            self::assertSame($body, $request->getContent(asResource: true));
            self::assertSame(0, ftell($body));
            self::assertSame("x\0\xff", $request->getContent());
            self::assertSame(3, ftell($body));
            self::assertSame("x\0\xff", $request->getContent());
        } finally {
            fclose($body);
        }
        $body = '';
        self::assertSame('', $request->getContent());
    }

    public function testPreferenceCacheDistinguishesFalseFromAnUninitializedSlot()
    {
        $server = ['HTTPS' => 'on', 'HTTP_PREFER' => 'safe'];
        $request = new Request(server: $server);
        self::assertTrue($request->preferSafeContent());
        $request->headers->remove('Prefer');
        self::assertTrue($request->preferSafeContent());
        $decision = false;
        (function () use (&$decision) { $this->isSafeContentPreferred = &$decision; })->call($request);
        self::assertFalse($request->preferSafeContent());
        $decision = true;
        self::assertTrue($request->preferSafeContent());
        (function () { unset($this->isSafeContentPreferred); })->call($request);
        self::assertFalse($request->preferSafeContent());
        self::assertTrue($decision);
    }

    public function testPrivateMethodsAndCachedValuesStayInTheParentScope()
    {
        $request = new class(server: ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_PREFER' => 'safe'], content: 'first') extends Request {
            public int $calls = 0;
            private bool $isSafeContentPreferred = true;

            public function isSecure(): bool
            {
                ++$this->calls;

                return false;
            }

            public function isFromTrustedProxy(): bool
            {
                $this->server->set('REMOTE_ADDR', '192.0.2.2');

                return false;
            }

            private function readClientIpsScoped(): never
            {
                throw new LogicException('A private address read was intercepted.');
            }

            private function readContentScoped(): never
            {
                throw new LogicException('A private body read was intercepted.');
            }
        };
        self::assertFalse($request->preferSafeContent());
        self::assertFalse($request->preferSafeContent());
        self::assertSame(1, $request->calls);
        self::assertSame(['192.0.2.1'], $request->getClientIps());
        self::assertSame(['192.0.2.2'], $request->getClientIps());
        self::assertSame('first', $request->getContent());
    }

    public function testAddressResultsRemainIndependentOfLaterReads()
    {
        $request = new Request();
        $ips = $request->getClientIps();
        self::assertSame([null], $ips);
        $address = '192.0.2.1';
        $request->server->replace(['REMOTE_ADDR' => &$address]);
        $first = $request->getClientIps();
        $address = '2001:db8::1';
        self::assertSame(['2001:db8::1'], $request->getClientIps());
        self::assertSame(['192.0.2.1'], $first);
        $request->server->remove('REMOTE_ADDR');
        self::assertSame($ips, $request->getClientIps());
    }

    public function testLazyRequestInitializesOnlyOnceAcrossReaders()
    {
        $calls = 0;
        $request = new ReflectionClass(Request::class)->newLazyGhost(static function (Request $request) use (&$calls) {
            ++$calls;
            $request->__construct(server: ['HTTPS' => 'on', 'HTTP_PREFER' => 'safe', 'REMOTE_ADDR' => '192.0.2.1'], content: 'from initializer');
        });
        self::assertSame('from initializer', $request->getContent());
        self::assertTrue($request->preferSafeContent());
        self::assertSame(['192.0.2.1'], $request->getClientIps());
        self::assertSame(1, $calls);
    }
}
