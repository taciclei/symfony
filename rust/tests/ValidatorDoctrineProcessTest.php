<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\RustTests;

use PHPUnit\Framework\TestCase;

/**
 * PHPUnit does not load the extension in its own child processes.
 */
final class ValidatorDoctrineProcessTest extends TestCase
{
    private const SETUP = <<<'PHP'
        namespace Doctrine\Persistence;

        interface ManagerRegistry
        {
        }

        namespace App;

        use Symfony\Bridge\Doctrine\Validator\DoctrineInitializer;
        use Symfony\Component\Validator\Constraints as Assert;
        use Symfony\Component\Validator\Validation;

        require $argv[1];

        class Registry implements \Doctrine\Persistence\ManagerRegistry
        {
            public array $names = [];

            public function getManagerForClass(string $class): object
            {
                return $this;
            }

            public function initializeObject(object $object): void
            {
                $this->names[] = $object->name;
            }
        }

        class Item
        {
            public function __construct(#[Assert\NotBlank(groups: ['Default', 'create'])] public string $name, #[Assert\Valid] public array $items = [], #[Assert\NotBlank] public string $last = 'x')
            {
            }
        }

        class Cycle
        {
            private self $self;

            public function __construct(private ?\Closure $call = null)
            {
                $this->self = $this;
            }

            public function __destruct()
            {
                if ($this->call) {
                    ($this->call)();
                }
            }
        }

        $registry = new Registry();
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->addObjectInitializer(new DoctrineInitializer($registry))->getValidator();
        for ($i = 0; $i < 3; ++$i) {
            $validator->validate(new Item('a', [new Item('b')]));
        }
        $registry->names = [];
        PHP;

    public function testObjectsAreInitializedBeforeTheLastCheck()
    {
        self::assertSame([[0, 1, 0, 1], ['a', 'b', 'a', '', 'a', 'b', 'a', ''], true], self::execute(<<<'PHP'
            $valid = new Item('a', [new Item('b')]);
            $counts = [];
            foreach ([null, ['create']] as $groups) {
                $counts[] = count($validator->validate($valid, null, $groups));
                $counts[] = count($validator->validate(new Item('a', [new Item('')]), null, $groups));
            }
            $proof = !extension_loaded('symfony_rust') || [$valid, $valid->items[0]] === symfony_rust_validates($validator, $valid, null, ['create']);
            echo json_encode([$counts, $registry->names, $proof]);
            PHP));
    }

    /** The garbage collector can start when a refused proof releases its objects. */
    public function testADestructorCanValidateDuringAProof()
    {
        self::assertSame([60, 60, true], self::execute(<<<'PHP'
            $valid = new Item('a');
            $calls = $violations = 0;
            $inside = !extension_loaded('symfony_rust');
            for ($offset = 0; $offset < 60; ++$offset) {
                gc_collect_cycles();
                $status = gc_status();
                new Cycle(static function () use ($validator, $valid, &$calls, &$inside) {
                    $calls += 1 + count($validator->validate($valid));
                    $inside = $inside || 'symfony_rust_validates' === (debug_backtrace()[2]['function'] ?? null);
                });
                for ($i = $status['threshold'] - $status['roots'] - 1 - $offset; $i > 0; --$i) {
                    new Cycle();
                }
                $items = [];
                for ($i = 0; $i < 40; ++$i) {
                    // A constructor would already add the object to the roots.
                    $items[] = clone $valid;
                }
                $list = new Item('a', $items, '');
                unset($items);
                $violations += count($validator->validate($list));
            }
            gc_collect_cycles();
            echo json_encode([$calls, $violations, $inside]);
            PHP));
    }

    private static function execute(string $script): array
    {
        $command = [\PHP_BINARY, '-n', '-d', 'memory_limit=512M'];
        if (\extension_loaded('symfony_rust')) {
            $command = [...$command, '-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')];
        }
        $process = proc_open([...$command, '-r', self::SETUP."\n".$script, __DIR__.'/../test-runtime/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output.$errors);

        return json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
    }
}
