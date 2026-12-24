<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$request = Request::create('/article?a=b');
if ('/article' !== $request->getPathInfo() || 'b' !== $request->query->get('a')) {
    throw new LogicException('Unexpected request after switching backends.');
}

echo extension_loaded('symfony_rust') ? 'rust' : 'php';
