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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestConstructionBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setFactory(null);
    }

    public function testInitializationKeepsPropertyHooksAndNativeOrdering()
    {
        $request = new class(['q' => 'v'], ['body' => 'value']) extends Request {
            public array $frames = [];
            public array $seen = [];
            public InputBag $query {
                set {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->seen = $this->request->all();
                    $this->query = $value;
                }
            }
        };
        self::assertSame(['body' => 'value'], $request->seen);
        self::assertSame(['q' => 'v'], $request->query->all());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_initialize', $request->frames, true));
    }

    public function testFailedInitializationKeepsPartialWritesAndRestoresTheGuard()
    {
        $request = new Request(['old' => 'query'], [], [], [], [], ['REQUEST_METHOD' => 'GET']);
        self::assertSame('GET', $request->getMethod());
        try {
            $request->initialize(['new' => 'query'], ['new' => 'body'], [], [], ['invalid' => false], ['REQUEST_METHOD' => 'POST']);
            self::fail('File validation must fail.');
        } catch (InvalidArgumentException) {
            self::assertSame(['new' => 'query'], $request->query->all());
            self::assertSame(['new' => 'body'], $request->request->all());
            self::assertSame('GET', $request->getMethod());
        }
        $messages = [];
        set_error_handler(static function ($level, $message) use (&$messages) {
            $messages[] = $message;

            return true;
        }, \E_USER_DEPRECATED);
        try {
            $request->query = new InputBag();
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $messages);
        self::assertStringContainsString('Directly setting property "query"', $messages[0]);
    }

    public function testDuplicateKeepsCloneHooksBeforeReplacingBags()
    {
        $request = new class(['old' => 'query']) extends Request {
            public array $frames = [];
            public array $cloned = [];
            public InputBag $query {
                set {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->query = $value;
                }
            }

            public function __clone()
            {
                parent::__clone();
                $this->cloned = $this->query->all();
            }
        };
        $dup = $request->duplicate(['new' => 'query']);
        self::assertSame(['old' => 'query'], $dup->cloned);
        self::assertSame(['new' => 'query'], $dup->query->all());
        self::assertSame(['old' => 'query'], $request->query->all());
        self::assertNotSame($request->query, $dup->query);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_duplicate_bags', $dup->frames, true));
    }

    public function testDuplicateKeepsVirtualFormatCallsAndExplicitNullArguments()
    {
        $request = new class extends Request {
            public array $frames = [];
            public array $arguments = [];

            public function getRequestFormat(?string $default = 'html'): ?string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments[] = func_get_args();

                return parent::getRequestFormat($default);
            }
        };
        $request->setRequestFormat('xml');
        $dup = $request->duplicate();
        self::assertSame([[null]], $request->arguments);
        self::assertSame([[null]], $dup->arguments);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_duplicate_format', $dup->frames, true));
        self::assertSame('xml', $dup->getRequestFormat());
    }

    public function testDuplicateRetainsFormatAttributeAndDoesNotShareBags()
    {
        $request = new Request([], [], ['_format' => 'json', 'old' => true], [], [], ['HTTP_X_TEST' => 'old'], 'body');
        $dup = $request->duplicate([], null, ['new' => true], null, null, ['HTTP_X_TEST' => 'new']);
        self::assertSame(['new' => true, '_format' => 'json'], $dup->attributes->all());
        self::assertSame('new', $dup->headers->get('x-test'));
        self::assertSame('old', $request->headers->get('x-test'));
        self::assertSame('body', $dup->getContent());
        foreach (['query', 'request', 'attributes', 'cookies', 'files', 'server', 'headers'] as $property) {
            self::assertNotSame($request->$property, $dup->$property);
        }
    }

    public function testFactoryKeepsArgumentOrderIdentityAndNativeSelection()
    {
        $frames = [];
        $arguments = [];
        $instance = new Request();
        Request::setFactory(static function (...$args) use (&$frames, &$arguments, $instance) {
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            $arguments = $args;

            return $instance;
        });
        $actual = Request::create('/path?query=value', 'POST', ['body' => 'value'], ['cookie' => 'value'], [], [], 'content');
        self::assertSame($instance, $actual);
        self::assertCount(7, $arguments);
        self::assertSame([['query' => 'value'], ['body' => 'value'], [], ['cookie' => 'value'], []], array_slice($arguments, 0, 5));
        self::assertSame('content', $arguments[6]);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_factory', $frames, true));
    }

    public function testFactoryRejectsWrongObjectsAndPreservesExceptions()
    {
        Request::setFactory(static fn () => new stdClass());
        try {
            Request::create('/');
            self::fail('Invalid factory output must throw.');
        } catch (LogicException $error) {
            self::assertSame('The Request factory must return an instance of Symfony\\Component\\HttpFoundation\\Request.', $error->getMessage());
        }
        $error = new LogicException('Factory failed.');
        Request::setFactory(static fn () => throw $error);
        try {
            Request::create('/');
            self::fail('The factory must throw.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught);
        }
    }

    public function testFactoryDefaultKeepsLateStaticBinding()
    {
        $prototype = new class extends Request {
        };
        $request = $prototype::create('/');
        self::assertSame($prototype::class, $request::class);
    }

    public function testFactoryReleasesItsCallableBeforeValidatingTheResult()
    {
        $error = new LogicException('Factory cleanup failed.');
        Request::setFactory(new class($error) {
            public function __construct(private LogicException $error)
            {
            }

            public function __invoke(): object
            {
                Request::setFactory(null);

                return new stdClass();
            }

            public function __destruct()
            {
                throw $this->error;
            }
        });
        try {
            Request::create('/');
            self::fail('Cleanup must throw.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught);
            self::assertNull($caught->getPrevious());
        }
    }
}
