<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class DirectRequestGlobalsTest extends TestCase
{
    private array $globals;

    protected function setUp(): void
    {
        $this->globals = [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER];
        $_GET = ['q' => 'search'];
        $_POST = ['body' => 'original'];
        $_COOKIE = ['mode' => 'compact'];
        $_FILES = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_X_PAGE' => '1'];
    }

    protected function tearDown(): void
    {
        Request::setFactory(null);
        [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER] = $this->globals;
    }

    public function testEachCallUsesCurrentValuesAndOwnsItsBags()
    {
        $first = Request::createFromGlobals();
        $_GET['q'] = 'updated';
        $_SERVER['HTTP_X_PAGE'] = '2';
        $second = Request::createFromGlobals();
        $first->cookies->set('mode', 'large');

        self::assertSame('search', $first->query->get('q'));
        self::assertSame('updated', $second->query->get('q'));
        self::assertSame('1', $first->headers->get('x-page'));
        self::assertSame('2', $second->headers->get('x-page'));
        self::assertSame('compact', $second->cookies->get('mode'));
        self::assertSame('compact', $_COOKIE['mode']);
        self::assertSame([], $second->attributes->all());
    }

    #[DataProvider('ordinaryMethods')]
    public function testOnlyExactBodyMethodsCanReplacePostAndFiles(mixed $method)
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_FILES = ['file' => ['error' => \UPLOAD_ERR_NO_FILE, 'name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0]];
        $request = Request::createFromGlobals();

        self::assertSame($_POST, $request->request->all());
        self::assertSame(['file' => null], $request->files->all());
        self::assertSame($method, $request->server->get('REQUEST_METHOD'));
    }

    public static function ordinaryMethods(): iterable
    {
        foreach (['GET', 'POST', 'put', 'Query', ' PATCH', "DELETE\0", "PUT\xff", false, 0, null, [], new stdClass()] as $method) {
            yield [$method];
        }
    }

    public function testMissingAndReferencedMethodsAreReadOnEveryCall()
    {
        unset($_SERVER['REQUEST_METHOD']);
        self::assertSame($_POST, Request::createFromGlobals()->request->all());
        $method = 'GET';
        $_SERVER['REQUEST_METHOD'] = &$method;
        $first = Request::createFromGlobals();
        $method = 'POST';

        self::assertSame('POST', $first->server->get('REQUEST_METHOD'));
        self::assertSame('POST', Request::createFromGlobals()->getRealMethod());
    }

    public function testFactoryInstalledAfterDirectConstructionCanRemoveItself()
    {
        $first = Request::createFromGlobals();
        $calls = [];
        Request::setFactory(static function (...$args) use ($first, &$calls) {
            $calls[] = $args;
            Request::setFactory(null);

            return $first;
        });

        self::assertSame($first, Request::createFromGlobals());
        self::assertNotSame($first, Request::createFromGlobals());
        self::assertSame([[$_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER, null]], $calls);
    }

    public function testInheritedRequestKeepsItsConstructor()
    {
        $instance = new class extends Request {
            public array $received;

            public function __construct(...$args)
            {
                $this->received = $args;
                parent::__construct(...$args);
            }
        };
        $copy = $instance::createFromGlobals();

        self::assertSame($instance::class, $copy::class);
        self::assertSame([$_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER, null], $copy->received);
    }

    public function testEmptyUploadsKeepKeysWithoutSkippingRealRows()
    {
        $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0, 'error' => \UPLOAD_ERR_NO_FILE];
        $_FILES = [-2 => $empty, "a\xff\0b" => $empty + ['full_path' => ''], '01' => $empty, 4 => $empty];
        $files = Request::createFromGlobals()->files->all();
        $files[] = 'after';
        self::assertSame([-2 => null, "a\xff\0b" => null, '01' => null, 4 => null, 5 => 'after'], $files);

        $_FILES['partial'] = ['error' => \UPLOAD_ERR_PARTIAL, 'name' => 'demo.txt'] + $empty;
        $_FILES['nested'] = ['field' => $empty];
        $files = Request::createFromGlobals()->files->all();
        self::assertSame(\UPLOAD_ERR_PARTIAL, $files['partial']->getError());
        self::assertSame('demo.txt', $files['partial']->getClientOriginalName());
        self::assertSame(['field' => null], $files['nested']);
    }

    public function testNestedCustomFactoriesDoNotShareArgumentsOrLateStaticScope()
    {
        $prototype = new class extends Request {
        };
        $calls = [];
        Request::setFactory(static function (...$args) use ($prototype, &$calls) {
            $calls[] = $args[0];
            Request::setFactory(static fn (...$nested) => new $prototype(...$nested));
            $_GET = ['inner' => true];
            $inner = $prototype::createFromGlobals();
            $calls[] = [$inner::class, $inner->query->all()];

            return new Request(...$args);
        });
        $outer = Request::createFromGlobals();

        self::assertSame([['q' => 'search'], [$prototype::class, ['inner' => true]]], $calls);
        self::assertSame(['q' => 'search'], $outer->query->all());
    }

    public function testMalformedQueryStillFailsAtTheFactoryBoundary()
    {
        $_GET = 1;
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Request::createRequestFromFactory(): Argument #1 ($query) must be of type array');
        Request::createFromGlobals();
    }

    public function testServerOffsetCallbackCanReplaceTheFactoryAndGlobals()
    {
        $expected = new Request();
        $offsets = new class($expected) extends ArrayObject {
            public int $reads = 0;

            public function __construct(private Request $expected)
            {
                parent::__construct(['REQUEST_METHOD' => 'GET']);
            }

            public function offsetGet(mixed $key): mixed
            {
                ++$this->reads;
                $_SERVER = ['REQUEST_METHOD' => 'POST'];
                Request::setFactory(fn () => $this->expected);

                return parent::offsetGet($key);
            }
        };
        $_SERVER = $offsets;

        self::assertSame($expected, Request::createFromGlobals());
        self::assertSame(1, $offsets->reads);
    }
}
