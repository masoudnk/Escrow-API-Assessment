<?php

declare(strict_types=1);

namespace App\Domain;

use Illuminate\Support\Facades\DB;

final class Ledger
{
    public function balance(string $account): int
    {
        $result = DB::table('entries')->where('account', $account)->sum('delta');
        $balance = filter_var($result, FILTER_VALIDATE_INT);
        if ($balance === false) {
            throw new \OverflowException('Balance exceeds the integer reporting range');
        }
        return $balance;
    }

    public function post(?int $order, string $kind, string $debit, string $credit, int $amount): void
    {
        DB::table('transfers')->insert(compact('kind', 'debit', 'credit', 'amount') + ['order_id' => $order]);
    }
}
