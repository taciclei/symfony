<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\Config\Resource\SkippingResourceChecker;
use Symfony\Component\Config\ResourceCheckerConfigCache;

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

if (!str_starts_with((new ReflectionClass(ResourceCheckerConfigCache::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected resource cache source.');
}

$results = [];
$cases = ['empty', 'file', 'public', 'private', 'nested', 'wide', 'skip', 'select', 'fresh', 'stale', 'exists', 'write'];
$native = function_exists('symfony_rust_config_tracking');
$path = sys_get_temp_dir().'/sf-resources-'.bin2hex(random_bytes(8));
mkdir($path);
try {
    foreach ($cases as $case) {
        $size = match ($case) {
            'empty' => 0,
            'file' => 1,
            'wide' => 128,
            default => 24,
        };
        $tracking = in_array($case, ['empty', 'file', 'public', 'private', 'nested', 'wide'], true);
        $input = [];
        for ($i = 0; $i < $size; ++$i) {
            $input[] = match ($case) {
                'public' => (object) ['name' => 'resource'.$i],
                'private' => new ResourceCheckerConfigCache('config'.$i),
                'nested' => new ResourceCheckerConfigCache('config'.$i, [new SkippingResourceChecker([FileResource::class])]),
                'exists' => new FileExistenceResource(__FILE__.$i),
                default => new FileResource(__FILE__),
            };
        }
        $serialized = serialize($input);
        $checks = match ($case) {
            'skip' => [new SkippingResourceChecker()],
            'select' => [new SkippingResourceChecker([FileResource::class]), new SelfCheckingResourceChecker()],
            default => [new SelfCheckingResourceChecker()],
        };
        $cache = new ResourceCheckerConfigCache($path.'/app', $checks);
        $count = $iterations;
        if (!$tracking) {
            $cache->write('data', $input);
            touch($path.'/app.meta', 'stale' === $case ? 1 : time() + 60);
            clearstatcache();
            $count = max(10, intdiv($iterations, 'write' === $case ? 100 : 10));
        }
        $output = null;
        for ($i = -5; $i < $count; ++$i) {
            if (0 === $i) {
                $start = hrtime(true);
            }
            if ($tracking) {
                if ($native) {
                    $output = symfony_rust_config_tracking($serialized);
                } else {
                    $output = preg_replace_callback('/;O:(\d+):"/', static fn ($m) => ';O:'.(9 + $m[1]).':"Tracking\\', $serialized);
                    $output = preg_replace_callback('/s:(\d+):"(\0[^\0]++\0)/', static fn ($m) => 's:'.($m[1] - strlen($m[2])).':"', $output);
                }
            } elseif ('write' === $case) {
                $cache->write('data', $input);
            } else {
                $output = $cache->isFresh();
            }
        }
        $results['resources '.$case] = (hrtime(true) - $start) / $count;
        if ($tracking) {
            $expected = preg_replace_callback('/;O:(\d+):"/', static fn ($m) => ';O:'.(9 + $m[1]).':"Tracking\\', $serialized);
            $expected = preg_replace_callback('/s:(\d+):"(\0[^\0]++\0)/', static fn ($m) => 's:'.($m[1] - strlen($m[2])).':"', $expected);
            if ($expected !== $output) {
                throw new LogicException('Different tracking metadata.');
            }
        } elseif ('write' === $case) {
            if ($serialized !== file_get_contents($path.'/app.meta')) {
                throw new LogicException('Changed cache metadata.');
            }
        } elseif (('stale' !== $case) !== $output) {
            throw new LogicException('Unexpected cache freshness.');
        }
    }
} finally {
    foreach (glob($path.'/*') as $file) {
        unlink($file);
    }
    rmdir($path);
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
