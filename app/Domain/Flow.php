<?php

declare(strict_types=1);

namespace App\Domain;

final class Flow
{
    private const EDGES = [
        'Pending' => ['lock' => 'Escrow_Locked'],
        'Escrow_Locked' => ['deliver' => 'Delivered', 'cancel' => 'Cancelled', 'dispute' => 'Disputed'],
        'Delivered' => ['complete' => 'Completed', 'dispute' => 'Disputed'],
        'Disputed' => ['refund' => 'Refunded', 'release' => 'Completed'],
    ];

    public static function next(string $state, string $event): string
    {
        return self::EDGES[$state][$event] ?? throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Invalid transition');
    }
}
