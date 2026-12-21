<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\Config\Resource\SkippingResourceChecker;
use Symfony\Component\Config\ResourceCheckerConfigCache;

require __DIR__.'/config-preload.php';

class_exists(ResourceCheckerConfigCache::class);
class_exists(FileResource::class);
class_exists(SkippingResourceChecker::class);
class_exists(SelfCheckingResourceChecker::class);
