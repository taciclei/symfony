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
use Symfony\Component\Config\Resource\SkippingResourceChecker;

use function preg_replace_callback as builtinReplace;

function installTrackingOverride(): void
{
    function preg_replace_callback(...$arguments): string
    {
        ++$GLOBALS['trackingCalls'];

        return builtinReplace(...$arguments);
    }
}

$preloaded = class_exists(ResourceCheckerConfigCache::class, false) && class_exists(FileResource::class, false);
require \dirname(__DIR__, 2).'/vendor/autoload.php';

$_SERVER['SOURCE_DATE_EPOCH'] = '1';
$trackingCalls = 0;
$file = tempnam(sys_get_temp_dir(), 'sf-cache-');
$cache = new ResourceCheckerConfigCache($file, [new SkippingResourceChecker()]);
$limit = \ini_get('pcre.backtrack_limit');
$observed = [];
try {
    for ($i = 0; $i < 6; ++$i) {
        if ((0 === $i && 'early' === $argv[1]) || (1 === $i && 'late' === $argv[1])) {
            installTrackingOverride();
        }
        if (2 === $i) {
            preg_match('/./u', "\xff");
        }
        if (3 === $i) {
            ini_set('pcre.backtrack_limit', '100');
        }
        $before = preg_last_error();
        $cache->write((string) $i, [new FileResource(__FILE__)]);
        $after = preg_last_error();
        ini_set('pcre.backtrack_limit', $limit);
        $view = json_decode(file_get_contents($file.'.meta.json'), true, flags: \JSON_THROW_ON_ERROR);
        $observed[] = [$trackingCalls, $before, $after, $cache->isFresh(), FileResource::class === $view['resources'][0]['@type']];
    }
} finally {
    ini_set('pcre.backtrack_limit', $limit);
    foreach ([$file, $file.'.meta', $file.'.meta.json'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

echo json_encode([$preloaded, $observed], \JSON_THROW_ON_ERROR);
