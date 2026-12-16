<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Ledger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MarketTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('escrow_test', DB::selectOne('SELECT current_database() AS name')->name);
        $this->artisan('migrate:fresh', ['--seed' => true])->assertSuccessful();
    }

    private function buy(?string $key = null, int $quantity = 1)
    {
        return $this->withToken('alice')->postJson('/api/orders', [
            'listing' => 1, 'quantity' => $quantity, 'key' => $key ?? (string) Str::uuid(),
        ]);
    }

    private function act(string $token, string $event)
    {
        return $this->withToken($token)->postJson('/api/orders/1/'.$event);
    }

    private function balances(int $buyer, int $held, int $seller = 0, int $fee = 0): void
    {
        $ledger = app(Ledger::class);
        foreach (['available:3' => $buyer, 'escrow:1' => $held, 'available:1' => $seller, 'platform' => $fee] as $account => $expected) {
            $this->assertSame($expected, $ledger->balance($account), $account);
        }
        $this->assertEquals(0, DB::table('entries')->sum('delta'));
    }

    public function test_settlement_and_retries(): void
    {
        $key = (string) Str::uuid();
        $this->buy($key)->assertOk()->assertJsonPath('state', 'Escrow_Locked');
        $this->buy($key)->assertJsonPath('id', 1);
        $this->buy($key, 2)->assertConflict();
        $this->assertDatabaseHas('listings', ['stock' => 9]);
        $this->balances(9180, 1020);
        $this->act('alice', 'complete')->assertConflict();
        $this->act('bob', 'deliver')->assertForbidden();
        $this->act('seller', 'deliver')->assertOk();
        $this->act('alice', 'complete')->assertJsonPath('state', 'Completed');
        $this->act('alice', 'complete')->assertConflict();
        $this->balances(9180, 0, 994, 26);
    }

    public function test_transition_key_replays_original_receipt(): void
    {
        $this->buy()->assertOk();
        $delivery = (string) Str::uuid();
        $completion = (string) Str::uuid();
        $delivered = $this->withToken('seller')->postJson('/api/orders/1/deliver', [], ['Idempotency-Key' => $delivery])->assertOk()->json();
        $completed = $this->withToken('alice')->postJson('/api/orders/1/complete', [], ['Idempotency-Key' => $completion])->assertOk()->json();
        $this->assertSame($delivered, $this->withToken('seller')->postJson('/api/orders/1/deliver', [], ['Idempotency-Key' => $delivery])->assertOk()->json());
        $this->assertSame($completed, $this->withToken('alice')->postJson('/api/orders/1/complete', [], ['Idempotency-Key' => $completion])->assertOk()->json());
        $this->withToken('alice')->postJson('/api/orders/1/dispute', [], ['Idempotency-Key' => $completion])->assertConflict();
        $this->withToken('bob')->postJson('/api/orders/1/complete', [], ['Idempotency-Key' => $completion])->assertForbidden();
        $this->withToken('alice')->postJson('/api/orders/1/complete', [], ['Idempotency-Key' => 'invalid'])->assertUnprocessable();
        $this->buy()->assertOk();
        $this->withToken('alice')->postJson('/api/orders/2/cancel', [], ['Idempotency-Key' => $completion])->assertConflict();
        $this->assertDatabaseCount('transition_receipts', 2);
        $this->assertSame(1, DB::table('transfers')->where('kind','sale')->count());
        $this->assertSame(1, DB::table('transfers')->where('kind','fee')->count());
    }

    public function test_transition_key_concurrent_replay_and_atomic_failure(): void
    {
        $this->buy()->assertOk();
        $this->act('seller','deliver')->assertOk();
        $key = (string) Str::uuid();
        DB::statement("ALTER TABLE transition_receipts ADD CONSTRAINT receipt_fault CHECK (event <> 'complete')");
        $this->withToken('alice')->postJson('/api/orders/1/complete', [], ['Idempotency-Key' => $key])->assertStatus(500);
        $this->assertDatabaseCount('transition_receipts',0);
        $this->assertDatabaseHas('orders',['id'=>1,'state'=>'Delivered']);
        $this->balances(9180,1020);
        DB::statement('ALTER TABLE transition_receipts DROP CONSTRAINT receipt_fault');
        $this->assertSame([200,200], $this->race('orders', 1, [
            ['alice','1',$key,'complete',$key], ['alice','1',$key,'complete',$key],
        ]));
        $this->assertDatabaseCount('transition_receipts',1);
        $this->balances(9180,0,994,26);
    }

    public function test_receipt_database_guards(): void
    {
        $this->buy()->assertOk();
        $key = (string) Str::uuid();
        $this->withToken('seller')->postJson('/api/orders/1/deliver', [], ['Idempotency-Key'=>$key])->assertOk();
        $attempts = [
            "INSERT INTO transition_receipts(actor,request_key,order_id,event,result_state) VALUES (3,'11111111-1111-4111-8111-111111111111',1,'complete','Completed')",
            "INSERT INTO transition_receipts(actor,request_key,order_id,event,result_state) VALUES (4,'11111111-1111-4111-8111-111111111111',1,'deliver','Delivered')",
            "UPDATE transition_receipts SET result_state='Refunded'",
            "DELETE FROM transition_receipts",
            "TRUNCATE transition_receipts",
        ];
        foreach ($attempts as $sql) {
            try {
                DB::statement($sql);
                $this->fail('Invalid receipt SQL was accepted: '.$sql);
            } catch (QueryException $e) {
                $this->assertSame('23514', (string) $e->getCode());
            }
        }
        $this->assertDatabaseCount('transition_receipts',1);
        $this->assertDatabaseHas('orders',['id'=>1,'state'=>'Delivered']);
    }

    public function test_refund(): void
    {
        $this->buy()->assertOk();
        $this->act('seller', 'deliver')->assertOk();
        $this->act('alice', 'dispute')->assertOk();
        $this->act('alice', 'refund')->assertForbidden();
        $this->act('arbiter', 'refund')->assertJsonPath('state', 'Refunded');
        $this->act('arbiter', 'release')->assertConflict();
        $this->balances(10200, 0);
        $this->assertDatabaseHas('listings', ['stock' => 10]);
    }

    public function test_cancellation_and_validation(): void
    {
        $this->postJson('/api/orders')->assertUnauthorized();
        $this->buy(null, 0)->assertUnprocessable();
        $this->buy(null, 11)->assertConflict();
        $this->buy()->assertOk();
        $this->act('alice', 'cancel')->assertJsonPath('state', 'Cancelled');
        $this->act('alice', 'cancel')->assertConflict();
        $this->balances(10200, 0);
        $this->assertDatabaseHas('listings', ['stock' => 10]);
    }

    public function test_failure_after_hold_rolls_back_every_write(): void
    {
        DB::statement("ALTER TABLE orders ADD CONSTRAINT fault CHECK (state <> 'Escrow_Locked')");
        $this->buy()->assertStatus(500);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseMissing('transfers', ['kind' => 'hold']);
        $this->assertDatabaseHas('listings', ['stock' => 10]);
        $this->balances(10200, 0);
    }

    public function test_failure_on_fee_rolls_back_seller_payment(): void
    {
        $this->buy()->assertOk();
        $this->act('alice', 'dispute')->assertOk();
        DB::statement("ALTER TABLE transfers ADD CONSTRAINT fault CHECK (kind <> 'fee')");
        $this->act('arbiter', 'release')->assertStatus(500);
        $this->assertDatabaseHas('orders', ['state' => 'Disputed']);
        $this->balances(9180, 1020);
        DB::statement('ALTER TABLE transfers DROP CONSTRAINT fault');
        $this->act('arbiter', 'release')->assertOk();
        $this->balances(9180, 0, 994, 26);
    }

    public function test_immutable_ledger(): void
    {
        foreach (['UPDATE transfers SET amount=1', 'DELETE FROM transfers', 'TRUNCATE transfers'] as $sql) {
            try {
                DB::statement($sql);
                $this->fail('Rewrite succeeded');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    private function worker(array $args): Process
    {
        return new Process([PHP_BINARY, base_path('tests/request.php'), ...$args], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'),
            'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'escrow_test',
            'DB_HOST' => config('database.connections.pgsql.host'),
            'DB_PORT' => (string) config('database.connections.pgsql.port'),
            'DB_USERNAME' => config('database.connections.pgsql.username'),
            'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
        ]);
    }

    private function race(string $table, int $id, array $requests): array
    {
        $workers = [];
        DB::beginTransaction();
        try {
            DB::table($table)->where('id', $id)->lockForUpdate()->first();
            foreach ($requests as $args) {
                $worker = $this->worker($args);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 12;
            do {
                usleep(20000);
                DB::select('SELECT pg_stat_clear_snapshot()');
                $blocked = DB::selectOne("SELECT count(*) AS n FROM pg_stat_activity
                    WHERE application_name='race_worker' AND datname=current_database() AND wait_event_type='Lock'")->n;
            } while ($blocked < count($requests) && microtime(true) < $deadline);
        } finally {
            DB::rollBack();
        }
        $codes = [];
        foreach ($workers as $worker) {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $codes[] = (int) $worker->getOutput();
        }
        $this->assertSame(count($requests), $blocked);
        sort($codes);
        return $codes;
    }

    public function test_four_buyers_one_unit(): void
    {
        DB::table('listings')->update(['stock' => 1]);
        $this->assertSame([200,409,409,409], $this->race('listings', 1, [
            ['alice', '1'], ['bob', '1'], ['carol', '1'], ['dan', '1'],
        ]));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('listings', ['stock' => 0]);
        $this->assertSame(1, DB::table('transfers')->where('kind', 'hold')->count());
        $this->assertEquals(1020, DB::table('entries')->where('account', 'like', 'escrow:%')->sum('delta'));
    }

    public function test_concurrent_idempotency(): void
    {
        $key = (string) Str::uuid();
        $this->assertSame([200,200], $this->race('actors', 3, [['alice', '1', $key], ['alice', '1', $key]]));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('listings', ['stock' => 9]);
        $this->balances(9180, 1020);
    }

    public function test_concurrent_completion_pays_once(): void
    {
        $this->buy()->assertOk();
        $this->act('seller', 'deliver')->assertOk();
        $key = (string) Str::uuid();
        $this->assertSame([200,409], $this->race('orders', 1, [
            ['alice', '1', $key, 'complete'], ['alice', '1', $key, 'complete'],
        ]));
        $this->balances(9180, 0, 994, 26);
        $this->assertDatabaseCount('transfers', 7);
    }

    public function test_cancel_delivery_race(): void
    {
        $this->buy()->assertOk();
        $key = (string) Str::uuid();
        $this->assertSame([200,409], $this->race('orders', 1, [
            ['alice', '1', $key, 'cancel'], ['seller', '1', $key, 'deliver'],
        ]));
        $state = DB::table('orders')->find(1)->state;
        $this->assertContains($state, ['Cancelled','Delivered']);
        if ($state === 'Cancelled') {
            $this->balances(10200, 0);
            $this->assertDatabaseHas('listings', ['stock' => 10]);
        } else {
            $this->balances(9180, 1020);
            $this->assertDatabaseHas('listings', ['stock' => 9]);
        }
    }

    public function test_fee_rounding_minimum_and_maximum(): void
    {
        DB::table('listings')->update(['price' => 1]);
        $this->buy()->assertOk()->assertJsonPath('fee', 0);
        $this->act('seller', 'deliver')->assertOk();
        $this->act('alice', 'complete')->assertOk();
        $this->balances(10199, 0, 1, 0);
        DB::table('listings')->update(['price' => 1000000000, 'stock' => 10000]);
        app(Ledger::class)->post(null, 'deposit', 'clearing', 'available:3', 10000000000000);
        $this->buy(null, 10000)->assertOk()
            ->assertJsonPath('amount', 10000000000000)->assertJsonPath('fee', 250000000000);
        $this->withToken('seller')->postJson('/api/orders/2/deliver')->assertOk();
        $this->withToken('alice')->postJson('/api/orders/2/complete')->assertOk();
        $this->assertSame(9750000000001, app(Ledger::class)->balance('available:1'));
        $this->assertSame(250000000000, app(Ledger::class)->balance('platform'));
    }

    public function test_retry_when_postgres_reports_deadlock(): void
    {
        // The sequence increment is deliberately non-transactional, like a one-shot failure.
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE retry_once;
CREATE OR REPLACE FUNCTION inject_retry() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.kind = 'hold' AND nextval('retry_once') = 1 THEN
        RAISE EXCEPTION 'injected deadlock' USING ERRCODE = '40P01';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER inject_retry BEFORE INSERT ON transfers FOR EACH ROW EXECUTE FUNCTION inject_retry();
SQL);
        $this->buy()->assertOk();
        $this->assertEquals(2, DB::selectOne('SELECT last_value FROM retry_once')->last_value);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('listings',['stock'=>9]);
        $this->assertSame(1, DB::table('transfers')->where('kind','hold')->count());
        DB::statement('DROP SEQUENCE retry_once');
    }

    public function test_retry_exhausted_returns_503_without_mutation(): void
    {
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE retry_exhausted;
CREATE OR REPLACE FUNCTION inject_persistent() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.kind = 'hold' THEN
        PERFORM nextval('retry_exhausted');
        RAISE EXCEPTION 'injected serialization failure' USING ERRCODE = '40001';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER inject_persistent BEFORE INSERT ON transfers FOR EACH ROW EXECUTE FUNCTION inject_persistent();
SQL);
        $this->buy()->assertStatus(503)->assertHeader('Retry-After','1');
        $this->assertEquals(5, DB::selectOne('SELECT last_value FROM retry_exhausted')->last_value);
        $this->assertDatabaseCount('orders',0);
        $this->assertDatabaseCount('transfers',4);
        $this->assertDatabaseHas('listings',['stock'=>10]);
        $this->balances(10200,0);
        DB::statement('DROP SEQUENCE retry_exhausted');
    }

    public function test_serialization_failure_at_commit_retries(): void
    {
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE retry_commit;
CREATE OR REPLACE FUNCTION inject_commit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.kind = 'hold' AND nextval('retry_commit') = 1 THEN
        RAISE EXCEPTION 'injected commit serialization failure' USING ERRCODE = '40001';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER inject_commit AFTER INSERT ON transfers
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION inject_commit();
SQL);
        $this->buy()->assertOk();
        $this->assertEquals(2, DB::selectOne('SELECT last_value FROM retry_commit')->last_value);
        $this->assertDatabaseCount('orders',1);
        $this->assertSame(1, DB::table('transfers')->where('kind','hold')->count());
        $this->assertDatabaseHas('listings',['stock'=>9]);
        $this->assertSame(9180,app(Ledger::class)->balance('available:3'));
        $this->assertEquals(1020, DB::table('entries')->where('account','like','escrow:%')->sum('delta'));
        DB::statement('DROP SEQUENCE retry_commit');
    }

    public function test_real_postgres_deadlock_retries_purchase(): void
    {
        DB::table('listings')->insert(['seller'=>1, 'price'=>1020, 'stock'=>1]);
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE deadlock_attempts;
CREATE OR REPLACE FUNCTION induce_cycle() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE buyer_id bigint;
DECLARE until_at timestamptz;
BEGIN
    IF NEW.kind <> 'hold' OR nextval('deadlock_attempts') > 2 THEN RETURN NEW; END IF;
    SELECT buyer INTO buyer_id FROM orders WHERE id = NEW.order_id;
    PERFORM pg_advisory_xact_lock(31798, buyer_id::int);
    until_at := clock_timestamp() + interval '10 seconds';
    LOOP
        EXIT WHEN (SELECT count(*) FROM pg_locks WHERE locktype='advisory' AND classid=31798 AND granted) >= 2;
        IF clock_timestamp() > until_at THEN RAISE EXCEPTION 'Deadlock barrier timed out'; END IF;
        PERFORM pg_sleep(0.02);
    END LOOP;
    PERFORM pg_advisory_xact_lock(31798, (7-buyer_id)::int);
    RETURN NEW;
END $$;
CREATE TRIGGER induce_cycle BEFORE INSERT ON transfers FOR EACH ROW EXECUTE FUNCTION induce_cycle();
SQL);
        $workers = [$this->worker(['alice','1']), $this->worker(['bob','2'])];
        foreach ($workers as $worker) {
            $worker->start();
        }
        foreach ($workers as $worker) {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertSame('200', $worker->getOutput());
        }
        $this->assertEquals(3, DB::selectOne('SELECT last_value FROM deadlock_attempts')->last_value);
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(2, DB::table('transfers')->where('kind','hold')->count());
        $this->assertDatabaseHas('listings', ['id'=>1,'stock'=>9]);
        $this->assertDatabaseHas('listings', ['id'=>2,'stock'=>0]);
        $this->assertSame(9180, app(Ledger::class)->balance('available:3'));
        $this->assertSame(9180, app(Ledger::class)->balance('available:4'));
        DB::statement('DROP SEQUENCE deadlock_attempts');
    }

    public function test_one_wallet_two_listings(): void
    {
        DB::table('listings')->update(['price' => 10200]);
        DB::table('listings')->insert(['seller' => 1, 'stock' => 1, 'price' => 10200]);
        $this->assertSame([200,409], $this->race('actors', 3, [['alice', '1'], ['alice', '2']]));
        $this->assertDatabaseCount('orders', 1);
        $this->balances(0, 10200);
    }
}
