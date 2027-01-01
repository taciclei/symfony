<?php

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
