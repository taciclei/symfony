<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// The API of examples/shop_sqlite, written with Symfony, for symfony-server:
//
// SYMFONY=<src of Symfony> VENDOR=<vendor/autoload.php> CACHE=<directory> SHOP_DATABASE=<file>
//
// SHOP_DATABASE=mysql:host=127.0.0.1;dbname=shop;charset=utf8mb4 uses MariaDB instead of SQLite,
// with SHOP_USER and SHOP_PASSWORD, as examples/shop_mysql.
//
// VENDOR gives the packages that are not in SYMFONY, such as psr/log.
$source = getenv('SYMFONY');
$loader = require getenv('VENDOR');
$loader->addPsr4('Shop\\', __DIR__.'/src');
spl_autoload_register(static function (string $class) use ($source): void {
    if (preg_match('/^Symfony\\\\(Component|Bundle)\\\\/', $class) && is_file($file = $source.'/'.strtr($class, '\\', '/').'.php')) {
        require $file;
    }
}, true, true);

return new Shop\Kernel('prod', false);
