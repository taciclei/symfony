<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

final class Product
{
    /**
     * @param string[] $tags
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly Money $price,
        public readonly \DateTimeImmutable $createdAt,
        public readonly array $tags,
        private readonly bool $active = true,
    ) {
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
