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

final class RequestMimeRegistryTest extends TestCase
{
    private ReflectionProperty $property;
    private ?array $original;

    protected function setUp(): void
    {
        $this->property = new ReflectionProperty(Request::class, 'formats');
        $this->original = $this->property->getValue();
        $this->property->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $this->property->setValue(null, $this->original);
    }

    public function testReplacingCollidingKeysPreservesOrderAndSnapshots()
    {
        $request = new Request();
        $write = $request->setFormat(...);
        $read = Request::getMimeTypes(...);
        $expected = [];
        foreach (['0', '-8', '8', '16', '24', '08', '-0', "8\0", "\xFF", (string) \PHP_INT_MAX, \PHP_INT_MAX.'0'] as $index => $key) {
            $write(mimeTypes: "text/$index", format: $key);
            $expected[$key] = ["text/$index"];
        }
        $snapshot = $this->property->getValue();
        $copy = $expected;
        foreach (array_reverse(array_keys($expected)) as $key) {
            $write((string) $key, [2 => "other/$key"]);
            $expected[$key] = [2 => "other/$key"];
        }
        self::assertSame($copy, $snapshot);
        self::assertSame($expected, $this->property->getValue());
        foreach ($expected as $key => $row) {
            self::assertSame($row, $read((string) $key));
        }
    }

    public function testRowAliasesAndTypedReferencesKeepPhpAssignmentRules()
    {
        $request = new Request();
        $holder = new class {
            public string $value = 'original';
        };
        $row = [];
        $this->property->setValue(null, ['typed' => &$holder->value, 'alias' => &$row]);
        $request->setFormat('alias', 'text/updated');
        self::assertSame(['text/updated'], $row);
        $row = ['text/from-reference'];
        self::assertSame($row, Request::getMimeTypes('alias'));
        try {
            $request->setFormat('typed', ['text/rejected']);
            self::fail('Assigning an array to a string reference must fail.');
        } catch (TypeError $error) {
            self::assertStringContainsString('Cannot assign array to reference held by property', $error->getMessage());
        }
        self::assertSame('original', $holder->value);
    }

    public function testReplacementIsVisibleWhenAReleasedRowReentersAndThrows()
    {
        $request = new Request();
        $exception = new RuntimeException('Released the old row.');
        $this->property->setValue(null, ['old' => [new class($exception) {
            public function __construct(private RuntimeException $exception)
            {
            }

            public function __destruct()
            {
                if (['text/new'] !== Request::getMimeTypes('old')) {
                    throw new LogicException('A destructor saw the old row.');
                }
                (new RequestStack())->resetRequestFormats();
                (new Request())->setFormat('nested', 'application/reentry');

                throw $this->exception;
            }
        }]]);
        try {
            $request->setFormat('old', 'text/new');
            self::fail('The exception must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($exception, $error);
        }
        self::assertSame([], Request::getMimeTypes('old'));
        self::assertSame(['application/reentry'], Request::getMimeTypes('nested'));
    }

    public function testInheritedCallablesKeepTheirLateStaticRegistry()
    {
        $request = new class extends Request {
            public static ?array $formats = [];
        };
        $write = $request->setFormat(...);
        $read = new ReflectionMethod($request, 'getMimeTypes');
        (new Request())->setFormat('custom', 'application/base');
        $write('custom', 'application/derived');
        self::assertSame(['application/derived'], $read->invoke(null, 'custom'));
        self::assertSame(['application/base'], Request::getMimeTypes('custom'));
        self::assertSame(['custom' => ['application/derived']], $request::$formats);
    }
}
