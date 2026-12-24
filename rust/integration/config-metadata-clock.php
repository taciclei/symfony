<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config;

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;

use function time as builtinTime;

// Make the first clock read after the metadata rename cross a whole second.
function time(): int
{
    if (isset($GLOBALS['waitForMetadata']) && is_file($GLOBALS['waitForMetadata'])) {
        unset($GLOBALS['waitForMetadata']);
        // Aim inside the next second, away from the filesystem clock tick.
        usleep(1250000 - (int) (fmod(microtime(true), 1.0) * 1000000));
    }

    return builtinTime();
}

$preloaded = class_exists(ResourceCheckerConfigCache::class, false);
require \dirname(__DIR__, 2).'/vendor/autoload.php';

unset($_SERVER['SOURCE_DATE_EPOCH']);
$file = tempnam(sys_get_temp_dir(), 'sf-tick-');
$meta = $file.'.meta';
$input = $file.'.config';
try {
    file_put_contents($input, 'first');
    $resource = new FileResource($input);
    $cache = new ResourceCheckerConfigCache($file, [new SelfCheckingResourceChecker()]);
    $waitForMetadata = $meta;
    $cache->write('compiled', [$resource]);
    clearstatcache();
    $fresh = $cache->isFresh();
    $timestamp = filemtime($meta);
    file_put_contents($input, 'second');
    touch($input, $timestamp);
    clearstatcache();
    $edited = $resource->isFresh($timestamp);
    echo json_encode([$preloaded, isset($waitForMetadata), $fresh, $edited], \JSON_THROW_ON_ERROR);
} finally {
    foreach ([$input, $file, $meta, $meta.'.json'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
