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

final class RequestBagArgumentsTest extends TestCase
{
    public function testNamedParametersAndRepeatedInputKeepTheirOwnBags()
    {
        $shared = 'before';
        $values = ['field' => &$shared];
        $request = new Request(
            server: ['HTTP_X_HEADER' => 'header'],
            cookies: $values,
            attributes: ['route' => 'item'],
            request: $values,
            query: $values,
            files: ['document' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0]],
        );

        $request->query->set('extra', 'local');
        $shared = 'after';

        self::assertSame(['field' => 'after'], $values);
        self::assertSame($values, $request->request->all());
        self::assertSame($values, $request->cookies->all());
        self::assertSame($values + ['extra' => 'local'], $request->query->all());
        self::assertSame(['route' => 'item'], $request->attributes->all());
        self::assertSame(['document' => null], $request->files->all());
        self::assertSame(['HTTP_X_HEADER' => 'header'], $request->server->all());
        self::assertSame('header', $request->headers->get('X-Header'));
    }

    public function testReflectionKeepsTheOriginalParameterOrderAndReferences()
    {
        $request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        $query = ['q' => 'first'];
        $body = ['field' => 'second'];
        $initialize = new ReflectionMethod($request, 'initialize');
        $initialize->invokeArgs($request, ['request' => &$body, 'query' => &$query]);
        $query['q'] = $body['field'] = 'later';

        self::assertSame('first', $request->query->get('q'));
        self::assertSame('second', $request->request->get('field'));
        self::assertSame([], $request->cookies->all());
        self::assertSame([], $request->server->all());
    }

    public function testExceptionDoesNotRetainArgumentsAfterTheTraceIsReleased()
    {
        $request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        $argument = new stdClass();
        $reference = WeakReference::create($argument);

        try {
            $request->initialize(files: ['invalid' => false], server: ['unused' => $argument]);
            self::fail('File validation must stop before the server bag is installed.');
        } catch (InvalidArgumentException $exception) {
            self::assertFalse(isset($request->files));
            self::assertFalse(isset($request->server));
            self::assertSame([], $request->cookies->all());
            unset($exception);
        }

        unset($argument);
        self::assertNull($reference->get());
        $request->initialize(server: ['HTTP_HOST' => 'recovered']);
        self::assertSame('recovered', $request->headers->get('host'));
    }
}
