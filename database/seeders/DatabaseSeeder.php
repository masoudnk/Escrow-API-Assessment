<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Ledger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(Ledger $ledger): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new \RuntimeException('Demo only');
        }
        foreach (['seller', 'arbiter', 'alice', 'bob', 'carol', 'dan'] as $name) {
            $id = DB::table('actors')->insertGetId([
                'token_hash' => hash('sha256', $name), 'arbiter' => $name === 'arbiter',
            ]);
            if ($name === 'seller') {
                DB::table('listings')->insert(['seller' => $id, 'stock' => 10, 'price' => 1020]);
            } elseif ($name !== 'arbiter') {
                $ledger->post(null, 'deposit', 'clearing', "available:$id", 10200);
            }
        }
    }
}
