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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\VariadicValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class KernelArgumentResolutionTest extends TestCase
{
    #[DataProvider('provideScalars')]
    public function testConversionAfterWarmup(string $type, mixed $raw, mixed $expected)
    {
        $request = new Request(attributes: ['key' => $raw]);
        $metadata = new ArgumentMetadata('key', $type, false, false, null);
        $resolver = new RequestAttributeValueResolver();
        for ($i = 0; $i < 2; ++$i) {
            $result = $resolver->resolve($request, $metadata);
            $this->assertSame([$expected], $result);
            $this->assertSame($raw, $request->attributes->get('key'));
        }
    }

    public static function provideScalars(): iterable
    {
        yield 'signed padding' => ['int', '+00009', 9];
        yield 'minimum' => ['int', (string) \PHP_INT_MIN, \PHP_INT_MIN];
        yield 'integer with exponent' => ['int', '2e3', 2000];
        yield 'decimal' => ['float', '-.25', -0.25];
        yield 'int to float' => ['float', 42, 42.0];
        yield 'exponent' => ['float', ' +2.5e-2 ', 0.025];
        yield 'flag' => ['bool', 'oN', true];
        yield 'empty flag' => ['bool', '', false];
        yield 'int flag' => ['bool', 0, false];
        yield 'string zero' => ['string', 0, '0'];
        yield 'string false' => ['string', false, ''];
        yield 'union' => ['int|string', '07', '07'];
        yield 'intersection' => ['A&B', '07', '07'];
    }

    public function testFloatZeroRetainsTheSignOfThePhpConversion()
    {
        $resolver = new RequestAttributeValueResolver();
        $metadata = new ArgumentMetadata('value', 'float', false, false, null);
        foreach (['-00' => 0.0, '-0.00' => -0.0] as $input => $expected) {
            $result = $resolver->resolve(new Request(attributes: ['value' => $input]), $metadata);
            $this->assertSame(pack('d', $expected), pack('d', $result[0]));
        }
    }

    public function testSameNameCanChangeFromAbsentToNullToAValue()
    {
        $request = new Request();
        $metadata = new ArgumentMetadata('7', 'int', false, false, null, true);
        $resolver = new RequestAttributeValueResolver();
        $this->assertSame([], $resolver->resolve($request, $metadata));
        $request->attributes->set('7', null);
        $this->assertSame([null], $resolver->resolve($request, $metadata));
        $request->attributes->set('7', '-0011');
        $this->assertSame([-11], $resolver->resolve($request, $metadata));
        $request->attributes->remove('7');
        $this->assertSame([], $resolver->resolve($request, $metadata));
    }

    public function testInvalidValuesStillReachPhpExceptions()
    {
        $resolver = new RequestAttributeValueResolver();
        foreach (['int' => '999999999999999999999999', 'bool' => 'invalid', 'float' => "2\0", 'string' => []] as $type => $input) {
            try {
                $resolver->resolve(new Request(attributes: ['id' => $input]), new ArgumentMetadata('id', $type, false, false, null));
                $this->fail('The argument should have been rejected.');
            } catch (NotFoundHttpException $e) {
                $this->assertSame('The value for the "id" route parameter is invalid.', $e->getMessage());
            }
        }
    }

    public function testVariadicKeepsKeysArrayPositionAndElementReferences()
    {
        $tag = 'first';
        $tags = [7 => 'zero', 'name' => &$tag];
        next($tags);
        $request = new Request(attributes: ['tags' => $tags]);
        $metadata = new ArgumentMetadata('tags', 'string', true, false, null);
        $this->assertSame([], (new RequestAttributeValueResolver())->resolve($request, $metadata));
        $result = (new VariadicValueResolver())->resolve($request, $metadata);
        $this->assertSame('name', key($result));
        $this->assertSame([7, 'name'], array_keys($result));
        $result['name'] = 'updated';
        $result[7] = 'local';
        $this->assertSame('updated', $tag);
        $this->assertSame('zero', $request->attributes->get('tags')[7]);
    }

    public function testVariadicDistinguishesMissingFromNull()
    {
        $resolver = new VariadicValueResolver();
        $request = new Request();
        $metadata = new ArgumentMetadata('tags', 'string', true, false, null);
        $this->assertSame([], $resolver->resolve($request, $metadata));
        $request->attributes->set('tags', null);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The action argument "...$tags" is required to be an array, the request attribute "tags" contains a type of "null" instead.');
        $resolver->resolve($request, $metadata);
    }

    public function testRequestIsShadowedEvenByNull()
    {
        $resolver = new RequestValueResolver();
        $metadata = new ArgumentMetadata('request', Request::class, false, false, null);
        $request = new Request();
        $this->assertSame([$request], $resolver->resolve($request, $metadata));
        $request->attributes->set('request', null);
        $this->assertSame([], $resolver->resolve($request, $metadata));
        $request->attributes->remove('request');
        $this->assertSame([$request], $resolver->resolve($request, $metadata));
    }

    public function testRequestTypeAutoloadCanChangeLaterReads()
    {
        $resolver = new RequestValueResolver();
        $request = new Request();
        $type = 'Example\\KernelArgumentResolutionTest\\Request';
        $metadata = new ArgumentMetadata('request', $type, false, false, null);
        $calls = [];
        $loader = static function (string $class) use (&$calls, $type, $request) {
            if ($class === $type) {
                $calls[] = $class;
                $request->attributes->set('request', null);
            }
        };
        spl_autoload_register($loader, true, true);
        try {
            try {
                $resolver->resolve($request, $metadata);
                $this->fail('A near miss was expected.');
            } catch (NearMissValueResolverException $e) {
                $this->assertStringContainsString($type, $e->getMessage());
            }
            $this->assertSame([], $resolver->resolve($request, $metadata));
            $this->assertSame([$type], $calls);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testOverriddenBagAndMetadataKeepTheirCallOrder()
    {
        $request = new Request();
        $calls = new ArrayObject();
        $bag = new class($calls) extends ParameterBag {
            public function __construct(private ArrayObject $calls)
            {
            }

            public function has(string $key): bool
            {
                $this->calls[] = 'has '.$key;

                return true;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->calls[] = 'get '.$key;

                return ['value'];
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $bag);
        $metadata = new class($calls) extends ArgumentMetadata {
            private int $reads = 0;

            public function __construct(private ArrayObject $calls)
            {
                parent::__construct('ignored', null, false, false, null);
            }

            public function isVariadic(): bool
            {
                $this->calls[] = 'variadic';

                return true;
            }

            public function getName(): string
            {
                $this->calls[] = 'name';

                return 'key'.++$this->reads;
            }
        };
        $this->assertSame(['value'], (new VariadicValueResolver())->resolve($request, $metadata));
        $this->assertSame(['variadic', 'name', 'has key1', 'name', 'get key2'], $calls->getArrayCopy());
    }

    public function testLazyRequestStaysUninitializedUntilAnAttributeIsRead()
    {
        $reflection = new ReflectionClass(Request::class);
        $request = $reflection->newLazyGhost(static function (Request $request) {
            $request->__construct(attributes: ['x' => ['one']]);
        });
        $metadata = new ArgumentMetadata('x', 'string', true, false, null);
        $this->assertSame([], (new RequestAttributeValueResolver())->resolve($request, $metadata));
        $this->assertTrue($reflection->isUninitializedLazyObject($request));
        $this->assertSame(['one'], (new VariadicValueResolver())->resolve($request, $metadata));
        $this->assertFalse($reflection->isUninitializedLazyObject($request));
    }

    public function testObjectReferencesRemainOwnedByPhp()
    {
        $value = new ArrayObject();
        $weak = WeakReference::create($value);
        $request = new Request(attributes: ['dto' => &$value]);
        $metadata = new ArgumentMetadata('dto', stdClass::class, false, false, null);
        $result = (new RequestAttributeValueResolver())->resolve($request, $metadata);
        $this->assertSame([$value], $result);
        $value = null;
        $this->assertSame($result[0], $weak->get());
        unset($result);
        $this->assertNull($weak->get());
    }

    public function testControllerCombinesTypedValuesTheRequestAndVariadics()
    {
        $resolver = new ArgumentResolver();
        $request = new Request(attributes: ['id' => '007', 'active' => 'On', 'tags' => ['one', 'two']]);
        $controller = static fn (int $id, Request $request, bool $active, string ...$tags) => null;
        $this->assertSame([7, $request, true, 'one', 'two'], $resolver->getArguments($request, $controller));
        $request->attributes->set('active', 'no');
        $this->assertSame([7, $request, false, 'one', 'two'], $resolver->getArguments($request, $controller));
    }
}
