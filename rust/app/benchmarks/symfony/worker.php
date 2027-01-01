<?php

// The API of examples/shop_sqlite, written with Symfony, for symfony-server:
//
// SYMFONY=<src of Symfony> VENDOR=<vendor/autoload.php> CACHE=<directory> SHOP_DATABASE=<file>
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
