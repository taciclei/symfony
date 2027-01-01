<?php

namespace Shop;

use Symfony\Component\Validator\Constraints as Assert;

final class Line
{
    public function __construct(
        #[Assert\NotBlank, Assert\Length(max: 20)]
        public readonly string $sku,
        #[Assert\Positive]
        public readonly int $quantity,
    ) {
    }
}
