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
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class InitialHeadersTest extends TestCase
{
    public function testServerKeepsKeyConversionAndTheFirstPositionOfOverwrittenNames()
    {
        $shared = 'raw';
        $parameters = ['HTTP_CONTENT_TYPE' => 'a', 9 => 'ignore', 'HTTP_42' => 'number', 'CONTENT_TYPE' => 'b', 'HTTP_042' => 'text', 'CONTENT_LENGTH' => null, 'CONTENT_MD5' => '', 'HTTP_' => '', "HTTP_X_\xff\0" => &$shared];
        next($parameters);
        $headers = (new ServerBag($parameters))->getHeaders();
        $shared = 'later';
        self::assertSame(['CONTENT_TYPE' => 'b', 42 => 'number', '042' => 'text', 'CONTENT_LENGTH' => null, '' => '', "X_\xff\0" => 'raw'], $headers);
        self::assertSame(9, key($parameters));
    }

    public function testNormalizedFieldsKeepBinaryBytesAndDetachReferences()
    {
        $value = 'original';
        $name = str_repeat('LONG_', 42)."\xff\0Z";
        $bag = new HeaderBag(['A_B' => 'first', $name => &$value, 'a-b' => null, '_42' => 'index']);
        $value = 'changed';
        self::assertSame(['a-b' => [null], str_repeat('long-', 42)."\xff\0z" => ['original'], -42 => ['index']], $bag->all());
        $bag->__construct(['First' => 'added', 'A-B' => 'overwritten']);
        self::assertSame('original', $bag->get($name));
        self::assertSame('overwritten', $bag->get('a_b'));
        self::assertSame('added', $bag->get('first'));
    }

    public function testSpecialValuesReplayInOrderWithoutDuplicatingWrites()
    {
        $bag = new HeaderBag();
        $value = new class($bag) implements Stringable {
            public array $seen = [];

            public function __construct(private HeaderBag $bag)
            {
            }

            public function __toString(): string
            {
                $this->seen[] = $this->bag->all();

                return 'converted';
            }
        };
        $bag->__construct(['Before' => 'yes', 'Object' => $value, 'Cache_Control' => 'private, max-age=5', 'After' => ['a' => 'b']]);
        self::assertSame([['before' => ['yes']]], $value->seen);
        self::assertSame('converted', $bag->get('object'));
        self::assertSame('5', $bag->getCacheControlDirective('max-age'));
        self::assertSame(['b'], $bag->all('after'));
    }

    public function testBasicCredentialsPreserveEveryByteAndHeaderPrecedence()
    {
        $line = 'BaSiC '.base64_encode("u\xff:p:\0w");
        $server = new ServerBag(['HTTP_AUTHORIZATION' => $line, 'HTTP_X' => 'last']);
        self::assertSame(['AUTHORIZATION' => $line, 'X' => 'last', 'PHP_AUTH_USER' => "u\xff", 'PHP_AUTH_PW' => "p:\0w"], $server->getHeaders());
        $server = new ServerBag(['HTTP_AUTHORIZATION' => $line, 'PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => null]);
        self::assertSame(['AUTHORIZATION' => $line, 'PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => ''], $server->getHeaders());
        $server = new ServerBag(['PHP_AUTH_USER' => "u\xff", 'PHP_AUTH_PW' => "p:\0w"]);
        self::assertSame('Basic '.base64_encode("u\xff:p:\0w"), $server->getHeaders()['AUTHORIZATION']);
    }

    public function testPhpBase64ToleranceAndDigestPublicationSurviveReplay()
    {
        $server = new ServerBag(['HTTP_AUTHORIZATION' => 'Basic dT pw!!']);
        self::assertSame(['AUTHORIZATION' => 'Basic dT pw!!', 'PHP_AUTH_USER' => 'u', 'PHP_AUTH_PW' => 'p'], $server->getHeaders());
        $server = new ServerBag(['HTTP_AUTHORIZATION' => 'Digest test']);
        self::assertSame(['AUTHORIZATION' => 'Digest test', 'PHP_AUTH_DIGEST' => 'Digest test'], $server->getHeaders());
        self::assertSame('Digest test', $server->get('PHP_AUTH_DIGEST'));
        self::assertSame(['AUTHORIZATION' => 'Digest test'], $server->getHeaders());
    }

    public function testEmptyUploadReplacementStillCallsOverridesAndClearsPreviousFiles()
    {
        $files = new class extends FileBag {
            public int $calls = 0;

            public function replace(array $files = []): void
            {
                ++$this->calls;
                parent::replace($files);
            }
        };
        self::assertSame(1, $files->calls);
        $files = new FileBag(['old' => []]);
        self::assertSame(['old' => []], $files->all());
        $files->__construct();
        self::assertSame([], $files->all());
    }

    public function testRequestCreatesIndependentHeadersFromTheCurrentServer()
    {
        $request = Request::create('https://user:p@example.test/', server: ['HTTP_X_EXAMPLE' => 'first', 'HTTP_X-EXAMPLE' => 'second']);
        self::assertSame('second', $request->headers->get('X-Example'));
        self::assertSame('Basic '.base64_encode('user:p'), $request->headers->get('Authorization'));
        $request->server->set('HTTP_X-EXAMPLE', 'later');
        self::assertSame('second', $request->headers->get('X-Example'));
    }
}
