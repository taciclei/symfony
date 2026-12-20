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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestFormCloneTest extends TestCase
{
    public static function formKeys(): iterable
    {
        yield 'packed' => [0, null];
        yield 'sparse' => [17, false];
        yield 'negative' => [-4, 0];
        yield 'numeric string' => ['08', ''];
        yield 'binary' => ["k\0\xff", '0'];
    }

    #[DataProvider('formKeys')]
    public function testFormPresenceDependsOnKeysAndReturnsIndependentBags(int|string $key, mixed $value)
    {
        $request = new Request(request: [$key => $value], content: '{"body":1}');
        $first = $request->getPayload();
        $second = $request->getPayload();

        self::assertNotSame($first, $request->request);
        self::assertNotSame($first, $second);
        self::assertSame([$key => $value], $first->all());
        $first->remove((string) $key);
        self::assertSame([], $first->all());
        self::assertSame([$key => $value], $second->all(key: null));
        self::assertSame([$key => $value], $request->request->all());

        $request->request->remove((string) $key);
        self::assertSame(['body' => 1], $request->getPayload()->all());
        $request->request->set((string) $key, 'again');
        self::assertSame([$key => 'again'], $request->getPayload()->all());
        self::assertSame(['body' => 1], $request->toArray());
    }

    public function testNestedFormReferencesRemainLiveAcrossCopies()
    {
        $id = 1;
        $request = new Request(request: ['row' => ['id' => &$id]], content: '{');
        $copy = $request->getPayload();
        $all = $copy->all();
        $all['row']['extra'] = 1;
        $all['row']['id'] = 2;

        self::assertSame(2, $id);
        self::assertSame(['id' => 2], $copy->all('row'));
        self::assertSame(['row' => ['id' => 2]], $request->request->all());
        $copy->remove('row');
        $id = 3;
        self::assertSame(['row' => ['id' => 3]], $request->getPayload()->all());
    }

    public function testLazyFormInitializesOnReadAndLeavesTheOriginalBagInPlace()
    {
        $calls = 0;
        $bag = (new ReflectionClass(InputBag::class))->newLazyGhost(static function (InputBag $bag) use (&$calls) {
            ++$calls;
            $bag->__construct(['from' => 'ghost']);
        });
        $request = new Request(content: '{');
        (new ReflectionProperty(Request::class, 'request'))->setRawValue($request, $bag);
        self::assertSame(0, $calls);
        $payload = $request->getPayload();
        self::assertSame(1, $calls);
        self::assertNotSame($bag, $payload);
        self::assertSame($bag, $request->request);
        self::assertSame(['from' => 'ghost'], $payload->all());
        self::assertSame(['from' => 'ghost'], $bag->all());
    }

    public function testBagPropertyReferenceSurvivesCloning()
    {
        $request = new Request(request: ['field' => 1], content: '{');
        $fields = ['status' => 'live'];
        $bind = Closure::bind(static function (InputBag $bag, array &$values) {
            $bag->parameters = &$values;
        }, null, InputBag::class);
        $bind($request->request, $fields);
        $copy = $request->getPayload();
        self::assertNotSame($request->request, $copy);
        $copy->set('extra', 'value');
        self::assertSame(['status' => 'live', 'extra' => 'value'], $fields);
        $fields['status'] = 'updated';
        self::assertSame($fields, $request->request->all());
        self::assertSame($fields, $copy->all());
    }

    public function testPayloadWithMaterializedPropertiesKeepsNestedValuesAndIgnoresBody()
    {
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, '{bad');
            fseek($stream, 2);
            $object = new stdClass();
            $request = new Request(request: ['row' => [$object]], content: $stream);
            $before = (array) $request->request;
            $bag = $request->getPayload();
            self::assertSame($before, (array) $bag);
            self::assertNotSame($request->request, $bag);
            self::assertSame($object, $bag->all('row')[0]);
            $bag->remove('row');
            self::assertSame($before, (array) $request->request);
            self::assertSame(2, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testReleasingCloneDoesNotKeepRequestAlive()
    {
        $request = new Request(request: ['item' => 'value']);
        $request->request->set('graph', [$request]);
        $clone = $request->getPayload();
        $weak = WeakReference::create($request);
        unset($request);
        gc_collect_cycles();
        self::assertSame($clone->all('graph')[0], $weak->get());
        unset($clone);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
