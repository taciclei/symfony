<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * @author Ahmed TAILOULOUTE <ahmed.tailouloute@gmail.com>
 */
class IdentityMarshaller implements MarshallerInterface
{
    private const INVALID_DATA_MESSAGE = __CLASS__.'::marshall accepts only string as data.';

    public function marshall(array $values, ?array &$failed): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'values' => static function () use (&$values) { return $values; },
                'error' => static fn () => throw new \LogicException(self::INVALID_DATA_MESSAGE),
            ];
            try {
                return symfony_rust_core_handler_identity([&$calls]);
            } finally {
                $calls = [];
            }
        }

        foreach ($values as $key => $value) {
            if (!\is_string($value)) {
                throw new \LogicException(self::INVALID_DATA_MESSAGE);
            }
        }

        return $values;
    }

    public function unmarshall(string $value): string
    {
        return $value;
    }
}
