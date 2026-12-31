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
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * exit() and the destruction of a suspended fiber stop PHP without an exception.
 */
final class UncatchableExitTest extends TestCase
{
    #[DataProvider('provideCalls')]
    public function testADestroyedFiberCatchesNothing(string $call): void
    {
        $serializer = self::serializer();
        $log = [];
        $fiber = new Fiber(static function () use ($serializer, $call, &$log) {
            try {
                self::call($serializer, $call, static fn () => Fiber::suspend());
                $log[] = 'end';
            } catch (Throwable $error) {
                $log[] = $error::class.': '.$error->getMessage();
            } finally {
                $log[] = 'finally';
            }
        });
        $fiber->start();
        self::assertTrue($fiber->isSuspended());
        unset($fiber);
        gc_collect_cycles();
        self::assertSame(['finally'], $log);

        // The serializer still works.
        $calls = 0;
        self::call($serializer, $call, static function () use (&$calls) { ++$calls; });
        self::assertSame(1, $calls);
    }

    #[DataProvider('provideCalls')]
    public function testExitCatchesNothing(string $call): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('This test needs proc_open().');
        }
        $code = 'require $argv[1]; require $argv[2]; UncatchableExitTest::stop($argv[3]);';
        $command = [\PHP_BINARY];
        if (extension_loaded('symfony_rust')) {
            $command[] = '-dextension='.getenv('SYMFONY_RUST_TEST_EXTENSION');
        }
        $loader = dirname((new ReflectionClass(Composer\Autoload\ClassLoader::class))->getFileName(), 2).'/autoload.php';
        array_push($command, '-r', $code, '--', $loader, __FILE__, $call);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        self::assertSame([3, 'called'], [proc_close($process), $output]);
    }

    public static function provideCalls(): iterable
    {
        yield 'the last value' => ['value'];
        yield 'a value after an error' => ['error'];
        yield 'an error that json_encode() reports' => ['partial'];
        yield 'an invalid value of a list' => ['collect'];
    }

    public static function stop(string $call): void
    {
        try {
            self::call(self::serializer(), $call, static function () {
                echo 'called';
                exit(3);
            });
        } catch (Throwable $error) {
            echo $error::class.': '.$error->getMessage();
        } finally {
            echo 'finally';
        }
    }

    private static function serializer(): Serializer
    {
        $serializer = new Serializer([new ExitNormalizer(), new ObjectNormalizer(null, null, null, new ReflectionExtractor())], [new JsonEncoder()]);
        // Rust needs a serializer that already knows the types.
        $serializer->serialize([1, 2], 'json');

        return $serializer;
    }

    private static function call(Serializer $serializer, string $call, Closure $code): void
    {
        $value = new ExitValue($code);
        try {
            match ($call) {
                'value' => $serializer->serialize([1, 2, $value], 'json'),
                'error' => $serializer->serialize([1, \INF, $value], 'json'),
                'partial' => $serializer->serialize([1, \INF, $value], 'json', ['json_encode_options' => \JSON_PARTIAL_OUTPUT_ON_ERROR]),
                'collect' => $serializer->denormalize(['name' => 'n', 'child' => ['a' => 1]], ExitTarget::class, 'json', ['collect_denormalization_errors' => true, 'code' => $code]),
            };
        } catch (Symfony\Component\Serializer\Exception\ExceptionInterface) {
        }
    }
}

final class ExitTarget
{
    public string $name = '';
    public ?ExitValue $child = null;
}

final class ExitValue implements JsonSerializable
{
    public function __construct(public readonly Closure $code)
    {
    }

    public function jsonSerialize(): mixed
    {
        ($this->code)();

        return 1;
    }
}

final class ExitNormalizer implements NormalizerInterface, DenormalizerInterface
{
    public function getSupportedTypes(?string $format): array
    {
        return [ExitValue::class => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ExitValue;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): ArrayObject
    {
        return new ArrayObject(['value' => $data]);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return ExitValue::class === $type;
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): ExitValue
    {
        $context['code']();

        return new ExitValue($context['code']);
    }
}
