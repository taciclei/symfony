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

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the client IP of a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class IpsRequestMatcher implements RequestMatcherInterface
{
    private array $ips;

    /**
     * @param string[]|string $ips A specific IP address or a range specified using IP/netmask like 192.168.1.0/24
     *                             Strings can contain a comma-delimited list of IPs/ranges
     */
    public function __construct(array|string $ips)
    {
        $reduce = static fn (array $ips, string $ip) => array_merge($ips, preg_split('/\s*,\s*/', $ip));
        if (\extension_loaded('symfony_rust')) {
            static $native;
            $state = [$ips, $reduce];
            try {
                $normalized = symfony_rust_matcher_list([&$state, &$native, 0]);
            } finally {
                $state = [];
            }
            if ($native) {
                $this->ips = $normalized;

                return;
            }
        }

        $this->ips = array_reduce((array) $ips, $reduce(...), []);
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $ip = null;
            $state = [&$ip];
            $calls = [
                'nonempty' => fn () => $this->ips,
                'ip' => static function () use (&$request, &$ip) { $ip = $request->getClientIp(); },
                'matches' => function () use (&$ip) { return IpUtils::checkIp($ip, $this->ips); },
            ];
            try {
                return symfony_rust_matcher_ips([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($ip);
                } finally {
                    unset($request);
                }
            }
        }

        if (!$this->ips) {
            return true;
        }

        return IpUtils::checkIp($request->getClientIp() ?? '', $this->ips);
    }
}
