<?php

declare(strict_types=1);

namespace App\Domain;

final class Fee
{
    public static function forAmount(int $amount): int
    {
        if ($amount < 1 || $amount > 10000000000000) {
            throw new \InvalidArgumentException('Amount outside order limits');
        }

        return intdiv($amount * 250 + 5000, 10000);
    }
}
