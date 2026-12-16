<?php

declare(strict_types=1);

namespace App\Domain;

use Illuminate\Database\ConcurrencyErrorDetector;
use PDOException;
use Throwable;

final class PostgresConcurrencyErrorDetector extends ConcurrencyErrorDetector
{
    public function causedByConcurrencyError(Throwable $e): bool
    {
        return self::matchesSqlState($e, '40P01', '40001') || parent::causedByConcurrencyError($e);
    }

    public static function matchesSqlState(Throwable $e, string ...$states): bool
    {
        // SQLSTATE is stable across server locales and message formats.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException && in_array((string) $cause->getCode(), $states, true)) {
                return true;
            }
        }
        return false;
    }
}
