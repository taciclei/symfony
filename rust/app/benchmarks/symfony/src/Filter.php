<?php

namespace Shop;

use Symfony\Component\Validator\Constraints as Assert;

final class Filter
{
    public function __construct(
        #[Assert\Positive]
        public readonly int $page = 1,
        #[Assert\Range(min: 1, max: 100)]
        public readonly int $limit = 30,
        #[Assert\Choice(choices: ['name', 'price'])]
        public readonly string $sort = 'name',
    ) {
    }
}
