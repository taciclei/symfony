<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the HTTP port of a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class PortRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private int $port)
    {
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $state = [&$request];
            $calls = ['expected' => fn () => $this->port];
            try {
                return symfony_rust_matcher_port([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($request);
            }
        }

        return $request->getPort() === $this->port;
    }
}
