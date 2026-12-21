<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Container::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class RecoveryContainer extends Container
{
    private object $partial;

    public function __construct(private string $scenario)
    {
        parent::__construct();

        $this->methodMap = ['entry' => 'build', 'first' => 'first', 'second' => 'second'];
        $this->partial = new stdClass();
        if ('long' === $scenario) {
            for ($i = 0; $i < 100; ++$i) {
                $this->loading['service.'.$i] = true;
            }
        }
        if ('short' === $scenario || 'long' === $scenario) {
            $this->loading['entry'] = true;
        } elseif ('numeric' === $scenario) {
            $this->loading = [true, true, true, true];
        } elseif ('sparse' === $scenario) {
            $this->loading = ['first' => true, 'hole' => true, 'second' => true, 50 => false, 'entry' => true];
            unset($this->loading['hole']);
        }
    }

    protected function first(): object
    {
        return $this->get('second');
    }

    protected function second(): object
    {
        return $this->get('first');
    }

    protected function build(): object
    {
        if ('success' === $this->scenario) {
            return $this;
        }
        if ('public' === $this->scenario || 'both' === $this->scenario) {
            $this->services['entry'] = $this->partial;
        }
        if ('private' === $this->scenario || 'both' === $this->scenario) {
            $this->privates['entry'] = $this->partial;
        }

        throw new LogicException('Construction failed.');
    }

    public function loadingKeys(): array
    {
        if ($this->services || $this->privates) {
            throw new LogicException('A partial service survived.');
        }

        return array_keys($this->loading);
    }
}

$results = [];
foreach (['success', 'short', 'long', 'numeric', 'sparse', 'nested', 'empty', 'public', 'private', 'both'] as $case) {
    $container = new RecoveryContainer($case);
    $id = match ($case) {
        'numeric' => '2',
        'nested' => 'first',
        default => 'entry',
    };
    $initial = $container->loadingKeys();
    $expected = match ($case) {
        'success' => $container,
        'short', 'long', 'numeric', 'sparse', 'nested' => ServiceCircularReferenceException::class,
        default => LogicException::class,
    };
    $failures = 0;
    $cycle = null;
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }

        try {
            $result = $container->get($id);
        } catch (ServiceCircularReferenceException $e) {
            $cycle = $e;
            $result = $e::class;
            ++$failures;
        } catch (LogicException $e) {
            $result = $e::class;
            ++$failures;
        }
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected || $failures !== ('success' === $case ? 0 : $iterations + 100) || $container->loadingKeys() !== $initial) {
        throw new RuntimeException('Unexpected construction result for '.$case);
    }
    if ($cycle && $cycle->getPath() !== ('nested' === $case ? ['first', 'second', 'first'] : [...$initial, $id])) {
        throw new RuntimeException('Unexpected cycle for '.$case);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
