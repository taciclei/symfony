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
use Symfony\Component\HttpFoundation\ServerBag;

final class ServerBagBoundaryTest extends TestCase
{
    public function testAuthorizationCoercionUsesNativePolicyAndKeepsTheOriginalValue()
    {
        $value = new class implements Stringable {
            public array $frames = [];

            public function __toString(): string
            {
                $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'Bearer token';
            }
        };
        $bag = new ServerBag(['REDIRECT_HTTP_AUTHORIZATION' => $value]);
        self::assertSame(['AUTHORIZATION' => $value], $bag->getHeaders());
        self::assertCount(3, $value->frames);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_server_headers', $value->frames[0], true));
    }

    public function testHeadersKeepBinaryKeysAndNullContentValues()
    {
        $shared = 'first';
        $bag = new ServerBag(["HTTP_X_\xff\0" => &$shared, 'HTTP_42' => 'numeric', 42 => 'ignored', 'CONTENT_LENGTH' => null, 'CONTENT_TYPE' => '', 'http_lower' => 'ignored']);
        $headers = $bag->getHeaders();
        $shared = 'changed';
        self::assertSame(["X_\xff\0" => 'first', 42 => 'numeric', 'CONTENT_LENGTH' => null], $headers);
    }

    public function testPropertyReadsRemainScopedAndObservable()
    {
        $bag = new class(['PHP_AUTH_USER' => 'name', 'PHP_AUTH_PW' => null]) extends ServerBag {
            public int $reads = 0;
            protected array $parameters = [] {
                &get {
                    ++$this->reads;

                    return $this->parameters;
                }
            }

            public function get(string $key, mixed $default = null): mixed
            {
                throw new LogicException('The server extraction uses properties.');
            }
        };
        self::assertSame(['PHP_AUTH_USER' => 'name', 'PHP_AUTH_PW' => '', 'AUTHORIZATION' => 'Basic bmFtZTo='], $bag->getHeaders());
        self::assertSame(4, $bag->reads);
    }

    public function testDigestIsPublishedAndExistingAuthorizationWins()
    {
        $bag = new ServerBag(['REDIRECT_HTTP_AUTHORIZATION' => 'dIgEsT token']);
        self::assertSame(['PHP_AUTH_DIGEST' => 'dIgEsT token', 'AUTHORIZATION' => 'dIgEsT token'], $bag->getHeaders());
        self::assertSame('dIgEsT token', $bag->all()['PHP_AUTH_DIGEST']);
        self::assertSame([], $bag->getHeaders());
        $bag = new ServerBag(['HTTP_AUTHORIZATION' => '', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ignored', 'PHP_AUTH_USER' => 'name']);
        self::assertSame('', $bag->getHeaders()['AUTHORIZATION']);
    }

    public function testConversionFailureKeepsExceptionIdentity()
    {
        $error = new LogicException('Invalid authorization.');
        $value = new class($error) implements Stringable {
            public function __construct(private LogicException $error)
            {
            }

            public function __toString(): string
            {
                throw $this->error;
            }
        };
        try {
            (new ServerBag(['REDIRECT_HTTP_AUTHORIZATION' => $value]))->getHeaders();
            self::fail('Conversion must throw.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught);
        }
    }

    public function testAuthorizationObjectLivesUntilCredentialsAreEncoded()
    {
        $user = new class implements Stringable {
            public string $name = 'before';

            public function __toString(): string
            {
                return $this->name;
            }
        };
        $bag = new ServerBag();
        $authorization = new class($bag, $user) implements Stringable {
            public function __construct(private ServerBag $bag, private object $user)
            {
            }

            public function __toString(): string
            {
                $this->bag->remove('REDIRECT_HTTP_AUTHORIZATION');

                return 'Basic invalid';
            }

            public function __destruct()
            {
                $this->user->name = 'after';
            }
        };
        $bag->replace(['REDIRECT_HTTP_AUTHORIZATION' => $authorization, 'HTTP_PHP_AUTH_USER' => $user]);
        unset($authorization);
        $headers = $bag->getHeaders();
        self::assertSame('Basic '.base64_encode('before:'), $headers['AUTHORIZATION']);
        self::assertSame('after', $user->name);
    }
}
