<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class Purchase
{
    public function __construct(
        public int $buyer,
        public int $listing,
        public int $quantity,
        public string $key,
    ) {}
}
