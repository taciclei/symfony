<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace {
    require_once __DIR__.'/MongoDbPolicyTypes.php';
}

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function array_merge(...$arrays): array
    {
        if (isset($GLOBALS['mongo_policy_merge'])) {
            return ($GLOBALS['mongo_policy_merge'])(...$arrays);
        }

        return ('array_merge')(...$arrays);
    }
}
