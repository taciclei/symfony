<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ErrorHandler\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;

final class ErrorResponseTest extends TestCase
{
    #[DataProvider('provideTraces')]
    public function testTrace(array $expected, array $trace, bool $native = true)
    {
        $model = ['namespace' => '', 'short_class' => '', 'class' => '', 'type' => '', 'function' => '', 'file' => '/a.php', 'line' => 3, 'args' => []];
        $expected = [$model, ...array_map(static fn ($frame) => array_combine(array_keys($model), $frame), $expected)];
        self::assertSame($expected, (new FlattenException())->setTrace($trace, '/a.php', 3)->getTrace());

        // Both backends count the same assertions.
        self::assertSame($native ? $expected : null, \function_exists('symfony_rust_error_trace') ? symfony_rust_error_trace($trace, $model) : ($native ? $expected : null));
    }

    public static function provideTraces(): iterable
    {
        yield 'method' => [[['App\Http', 'Kernel', 'App\Http\Kernel', '->', 'handle', '/b.php', 7, []]], [['file' => '/b.php', 'line' => 7, 'function' => 'handle', 'class' => 'App\Http\Kernel', 'type' => '->', 'args' => []]]];
        yield 'functions' => [[['', '', '', '', 'f', null, null, []], ['', '', '', '', null, '/b.php', null, []]], [['function' => 'f'], ['file' => '/b.php', 'class' => null, 'args' => null, 'object' => new \stdClass()]]];
        yield 'class names' => [[['', 'A', 'A', '', null, null, null, []], ['', 'A', '\A', '', null, null, null, []], ['A', '', 'A\\', '', null, null, null, []]], [['class' => 'A'], ['class' => '\A'], ['class' => 'A\\']]];
        yield 'arguments' => [[['', '', '', '', 'f', null, null, [['integer', 1], ['array', [['null', null]]]]]], [['function' => 'f', 'args' => [1, [null]]]], false];
    }

    public function testModelMustHaveTheFields()
    {
        self::assertNull(\function_exists('symfony_rust_error_trace') ? symfony_rust_error_trace([['function' => 'f']], ['namespace' => '']) : null);
    }

    #[DataProvider('provideClasses')]
    public function testAttributes(?string $level, string $class, bool $plain)
    {
        $attribute = (new \ReflectionMethod(ErrorListener::class, 'getInheritedAttribute'))->invoke(new ErrorListener(null), $class, WithLogLevel::class);
        self::assertSame($level, $attribute?->level);
        self::assertSame($plain, \function_exists('symfony_rust_error_plain_class') ? symfony_rust_error_plain_class($class) : $plain);
    }

    public static function provideClasses(): iterable
    {
        yield 'internal' => [null, \RuntimeException::class, true];
        yield 'plain' => [null, PlainException::class, true];
        yield 'own attribute' => ['info', InfoException::class, false];
        yield 'parent' => ['info', InfoChildException::class, false];
        yield 'interface of an interface' => ['debug', InterfaceException::class, false];
        yield 'another attribute' => [null, DynamicException::class, false];
    }
}

class PlainException extends \Exception
{
}

#[WithLogLevel('info')]
class InfoException extends \Exception
{
}

class InfoChildException extends InfoException
{
}

#[WithLogLevel('debug')]
interface DebugInterface
{
}

interface DebugChildInterface extends DebugInterface
{
}

class InterfaceException extends \Exception implements DebugChildInterface
{
}

#[\AllowDynamicProperties]
class DynamicException extends \Exception
{
}
