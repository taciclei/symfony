<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MongoDB\Driver {
    if (!class_exists(Manager::class)) {
        class Manager
        {
            public function __construct(...$arguments)
            {
            }
        }
    }
}

namespace MongoDB\Driver\Exception {
    if (!class_exists(InvalidArgumentException::class)) {
        class InvalidArgumentException extends \InvalidArgumentException
        {
        }
    }
}

namespace MongoDB\BSON {
    if (!class_exists(UTCDateTime::class)) {
        class UTCDateTime
        {
            public function __construct(private mixed $milliseconds = null)
            {
                if (!\is_int($milliseconds) && null !== $milliseconds && !$milliseconds instanceof \DateTimeInterface) {
                    throw new \MongoDB\Driver\Exception\InvalidArgumentException('Expected integer or object, '.get_debug_type($milliseconds).' given');
                }
            }

            public function __toString(): string
            {
                return (string) $this->milliseconds;
            }
        }
    }
}

namespace MongoDB {
    if (!class_exists(Client::class)) {
        abstract class Client
        {
            abstract public function getManager(): Driver\Manager;
        }
    }
}
