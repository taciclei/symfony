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
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Service\ShutdownInterface;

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

final class PlainReset implements ResetInterface
{
    public int $plain = 0;

    public function reset(): void
    {
        ++$this->plain;
    }
}

class FlaggedReset implements ShutdownInterface
{
    public int $plain = 0;
    public int $shutdown = 0;

    public function reset(bool $shutdown = false): void
    {
        if ($shutdown) {
            ++$this->shutdown;
        } else {
            ++$this->plain;
        }
    }
}

final class ResetContainer extends Container
{
    private array $publicMap = [];
    private array $privateMap = [];
    public PlainReset $plain;
    public FlaggedReset $flagged;
    public int $ordinary = 0;
    public int $aware = 0;

    public function __construct(string $scenario)
    {
        parent::__construct();

        $this->plain = new PlainReset();
        $this->flagged = new FlaggedReset();
        if ('dedicated' === $scenario) {
            $this->publicMap = ['services_resetter' => $this->flagged, 'other' => $this->plain];
            $this->aware = 1;
        } elseif ('plain' === $scenario) {
            $this->publicMap['single'] = $this->plain;
            $this->ordinary = 1;
        } elseif ('flagged' === $scenario) {
            $this->publicMap['single'] = $this->flagged;
            $this->aware = 1;
        } elseif ('regular' === $scenario) {
            $this->publicMap['single'] = new stdClass();
        } elseif ('lazy' === $scenario) {
            $this->publicMap['ghost'] = (new ReflectionClass(FlaggedReset::class))->newLazyGhost(static function () {
                throw new LogicException('A reset must leave the ghost alone.');
            });
        } elseif ('empty' !== $scenario) {
            for ($i = 0; $i < 32; ++$i) {
                if ('ignored' === $scenario || ('mixed' === $scenario && $i % 4)) {
                    $this->publicMap[$i] = new stdClass();
                } elseif ('pairs' === $scenario) {
                    $this->publicMap[$i] = $this->plain;
                    $this->privateMap[$i] = $this->flagged;
                    $this->privateMap['p'.$i] = $this->flagged;
                    ++$this->ordinary;
                    ++$this->aware;
                } else {
                    $this->publicMap[$i] = $this->flagged;
                    ++$this->aware;
                }
            }
        }
    }

    public function prepare(): void
    {
        $this->services = $this->publicMap;
        $this->privates = $this->privateMap;
    }

    public function verify(int $calls, bool $shutdown): void
    {
        $flags = $shutdown ? $this->aware * $calls : 0;
        if ($this->services || $this->privates || $this->plain->plain !== $this->ordinary * $calls
            || $this->flagged->shutdown !== $flags || $this->flagged->plain !== $this->aware * $calls - $flags) {
            throw new LogicException('Unexpected reset count or retained instance.');
        }
    }
}

$results = [];
foreach (['empty', 'regular', 'plain', 'flagged', 'lazy', 'dedicated', 'ignored', 'mixed', 'batch', 'pairs'] as $case) {
    foreach ([false, true] as $shutdown) {
        $c = new ResetContainer($case);
        for ($i = -100; $i < $iterations; ++$i) {
            if (0 === $i) {
                $start = hrtime(true);
            }
            $c->prepare();
            if ($shutdown) {
                $c->reset(true);
            } else {
                $c->reset();
            }
        }
        $results[$case.($shutdown ? ' stop' : '')] = (hrtime(true) - $start) / $iterations;
        $c->verify($iterations + 100, $shutdown);
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
