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

final class RequestStackFormatsTest extends TestCase
{
    private ReflectionProperty $property;
    private ?array $original;

    protected function setUp(): void
    {
        $this->property = new ReflectionProperty(Request::class, 'formats');
        $this->original = $this->property->getValue();
        $this->property->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->property->setValue(null, $this->original);
    }

    public function testResetFollowsTheSessionMethodInReflection()
    {
        $names = ['__construct', 'push', 'pop', 'getCurrentRequest', 'getMainRequest', 'getParentRequest', 'getSession', 'resetRequestFormats'];
        foreach ([new RequestStack(), new class extends RequestStack {}] as $stack) {
            $methods = (new ReflectionClass($stack))->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED);
            self::assertSame($names, array_column($methods, 'name'));
        }
    }

    public function testBinaryStringsNumericKeysAndReferencesSurviveRepeatedWrites()
    {
        $request = new Request();
        $request->setFormat(mimeTypes: "text/\xFF\0", format: '1');
        $first = $this->property->getValue();
        self::assertSame(["text/\xFF\0"], $first[1]);
        self::assertSame('application/json', $first['json'][0]);
        $mime = 'application/old';
        $row = [2 => &$mime, 'other' => 'text/unchanged'];
        $request->setFormat('01', $row);
        $request->setFormat('1', []);
        $request->setFormat("test\0\xFE", 'text/other');
        $mime = 'application/new';
        $row['other'] = 'text/changed';
        $map = $this->property->getValue();
        self::assertSame([2 => 'application/new', 'other' => 'text/unchanged'], $map['01']);
        self::assertSame([], $map[1]);
        self::assertSame(['text/other'], $map["test\0\xFE"]);
        self::assertSame(["text/\xFF\0"], $first[1]);
    }

    public function testResetOnlyAffectsTheMapDeclaredByRequest()
    {
        $child = new class extends Request {
            public static ?array $formats = [];
        };
        $child->setFormat('child', 'application/child');
        $request = new Request();
        $request->setFormat('main', 'text/main');
        $stack = new class extends RequestStack {};
        $reset = $stack->resetRequestFormats(...);
        $reset();
        self::assertNull($this->property->getValue());
        self::assertSame(['child' => ['application/child']], $child::$formats);
        self::assertSame('text/html', $request->getMimeType('html'));
        self::assertNull($request->getMimeType('main'));
        (new ReflectionMethod(RequestStack::class, 'resetRequestFormats'))->invoke($stack);
        $reset();
        self::assertNull($this->property->getValue());
    }

    public function testDestructorCanRebuildTheMapBeforeThrowing()
    {
        $exception = new RuntimeException('Released the format map.');
        $this->property->setValue(null, ['marker' => new class($exception, $this->property) {
            public function __construct(private RuntimeException $exception, private ReflectionProperty $property)
            {
            }

            public function __destruct()
            {
                if (null !== $this->property->getValue()) {
                    throw new LogicException('A destructor saw the old map.');
                }

                (new Request())->setFormat('new', 'text/reentered');

                throw $this->exception;
            }
        }]);
        try {
            (new RequestStack())->resetRequestFormats();
            self::fail('The destructor exception must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($exception, $error);
        }
        self::assertSame(['text/reentered'], $this->property->getValue()['new']);
    }

    public function testReferencesRetainTheirOwnPropertyConstraints()
    {
        $holder = new class {
            public array $map = [];
            public ?array $nullable = [];
        };
        $bind = Closure::bind(static function (&$map) {
            self::$formats = &$map;
        }, null, Request::class);
        $stack = new RequestStack();
        try {
            $bind($holder->nullable);
            (new Request())->setFormat('value', 'text/value');
            self::assertSame(['value' => ['text/value']], $holder->nullable);
            $stack->resetRequestFormats();
            self::assertNull($holder->nullable);
            $bind($holder->map);
            try {
                $stack->resetRequestFormats();
                self::fail('A typed array reference must reject null.');
            } catch (TypeError $error) {
                self::assertStringContainsString('Cannot assign null to reference held by property', $error->getMessage());
            }
            self::assertSame([], $holder->map);
        } finally {
            $restored = $this->original;
            $bind($restored);
        }
    }
}
