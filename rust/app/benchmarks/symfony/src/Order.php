<?php

namespace Shop;

use Symfony\Component\Validator\Constraints as Assert;

final class Order
{
    /**
     * @param Line[] $lines
     */
    public function __construct(
        #[Assert\NotBlank, Assert\Email]
        public readonly string $email,
        #[Assert\Valid, Assert\Count(min: 1)]
        public readonly array $lines,
        #[Assert\Length(max: 200)]
        public readonly ?string $note = null,
    ) {
    }
}
