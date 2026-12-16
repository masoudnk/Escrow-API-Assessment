<?php

declare(strict_types=1);

namespace App\Domain;

use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class TransactionRetry
{
    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public static function run(Closure $operation): mixed
    {
        // Only retry complete top-level transactions, never a nested fragment.
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Market operations require a top-level transaction');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($operation);
            } catch (Throwable $e) {
                if (PostgresConcurrencyErrorDetector::matchesSqlState($e, 'P2001')) {
                    throw new ConflictHttpException('Insufficient funds', $e);
                }
                if (!PostgresConcurrencyErrorDetector::matchesSqlState($e, '40P01', '40001')) {
                    throw $e;
                }
                // A failed PostgreSQL COMMIT normally ends the transaction.
                // Guard against a still-open driver transaction before any retry.
                $pdo = DB::connection()->getPdo();
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt === 5) {
                    throw new ServiceUnavailableHttpException(1, 'Database busy; retry the request.', $e);
                }
                // Retry only once the failed transaction is rolled back.
                usleep(random_int(5000, 25000) * (1 << ($attempt - 1)));
            }
        }
    }
}
