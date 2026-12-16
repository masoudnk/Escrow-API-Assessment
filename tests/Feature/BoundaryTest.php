<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('escrow_test', DB::selectOne('SELECT current_database() AS name')->name);
        $this->artisan('migrate:fresh', ['--seed' => true])->assertSuccessful();
    }

    private function payload(): array
    {
        return ['listing' => 1, 'quantity' => 1, 'key' => (string) Str::uuid()];
    }

    public function test_request_boundaries(): void
    {
        $fail = [];
        foreach ([
            'listing' => [null, '', -1, 0, true, false, [], 1.5, '1', 'abc', '9223372036854775808'],
            'quantity' => [null, '', -1, 0, true, false, [], 1.5, '1', 'abc', 10001, '9223372036854775808'],
            'key' => [null, '', false, [], 0, 'not-a-uuid'],
        ] as $field => $values) {
            foreach ([...$values, 'missing'] as $value) {
                $data = $this->payload();
                $data[$field] = $value;
                if ($value === 'missing') {
                    unset($data[$field]);
                }
                $res = $this->withToken('alice')->postJson('/api/orders', $data);
                $line = "API $field ".json_encode($value)." ".$res->status();
                
                if ($res->status() !== 422) {
                    $fail[] = $line;
                }
            }
        }
        $this->assertSame([], $fail);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_api_errors_remain_json_without_accept_header(): void
    {
        $this->post('/api/orders', [])->assertUnauthorized()->assertHeader('content-type', 'application/json');
        $this->withToken('alice')->post('/api/orders', [])->assertUnprocessable()
            ->assertHeader('content-type', 'application/json');
    }

    public function test_invalid_event_and_missing_token_do_not_query_database(): void
    {
        DB::enableQueryLog();
        $response = $this->postJson('/api/orders', $this->payload())->assertUnauthorized();
        $this->assertTrue(Str::isUuid($response->headers->get('X-Request-ID') ?? ''));
        $this->assertSame([], DB::getQueryLog());
        $this->withToken('alice')->postJson('/api/orders/1/invalid-event')->assertNotFound();
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_postgres_connection_retains_native_types(): void
    {
        $row = DB::selectOne('SELECT 9223372036854775807::bigint AS n, true AS t, false AS f');
        $this->assertSame(PHP_INT_MAX, $row->n);
        $this->assertTrue($row->t);
        $this->assertFalse($row->f);
        $this->withToken('alice')->postJson('/api/orders', $this->payload())->assertOk();
    }

    public function test_direct_underfunded_hold_is_atomic(): void
    {
        DB::table('listings')->update(['price'=>10201]);
        try {
            DB::transaction(function (): void {
                $id = DB::table('orders')->insertGetId([
                    'buyer'=>3,'listing'=>1,'quantity'=>1,'unit_price'=>10201,'amount'=>10201,
                    'fee'=>255,'request_key'=>(string) Str::uuid(),'state'=>'Pending',
                ]);
                DB::table('transfers')->insert([
                    'order_id'=>$id,'kind'=>'hold','debit'=>'available:3','credit'=>"escrow:$id",'amount'=>10201,
                ]);
            });
            $this->fail('Underfunded direct hold succeeded');
        } catch (QueryException $e) {
            $this->assertSame('P2001',(string) $e->getCode());
        }
        $this->assertDatabaseCount('orders',0);
        $this->assertDatabaseCount('transfers',4);
        $this->assertDatabaseHas('listings',['stock'=>10]);
    }

    public function test_json_float_and_malformed_body(): void
    {
        foreach ([
            '{"listing":1,"quantity":1.0,"key":"e27510a9-de78-4c0c-895d-ca913bac63a0"}',
            '{"listing":1,"quantity":1e0,"key":"e27510a9-de78-4c0c-895d-ca913bac63a0"}',
            '{"listing":1,',
        ] as $body) {
            $result = $this->call('POST', '/api/orders', [], [], [], [
                'CONTENT_TYPE'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer alice',
            ], $body);
            $this->assertContains($result->status(), [400, 422]);
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_large_order_id_is_client_error(): void
    {
        $res = $this->withToken('alice')->postJson('/api/orders/999999999999999999999999999/cancel');
        
        $this->assertContains($res->status(), [404, 422]);
    }

    public function test_database_guards(): void
    {
        $this->withToken('alice')->postJson('/api/orders', $this->payload())->assertOk();
        $cases = [
            'stock null' => 'UPDATE listings SET stock=NULL',
            'stock negative' => 'UPDATE listings SET stock=-1',
            'zero price' => 'UPDATE listings SET price=0',
            'price overflow' => 'UPDATE listings SET price=1000000001',
            'buyer missing' => 'UPDATE orders SET buyer=999',
            'null amount' => 'UPDATE orders SET amount=NULL',
            'negative amount' => 'UPDATE orders SET amount=-1',
            'fee exceeds amount' => 'UPDATE orders SET fee=1021',
            'quantity overflow' => 'UPDATE orders SET quantity=10001',
            'null key' => 'UPDATE orders SET request_key=NULL',
            'invalid state' => "UPDATE orders SET state='X'",
            'null debit' => "INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit',NULL,'a',5)",
            'same account' => "INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit','a','a',5)",
            'zero posting' => "INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit','a','b',0)",
            'duplicate hold' => "INSERT INTO transfers(order_id,kind,debit,credit,amount) VALUES (1,'hold','a','b',5)",
            'blank account' => "INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit','',' ',5)",
            'unknown wallet' => "INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit','clearing','available:999',5)",
            'unfunded settlement' => "INSERT INTO transfers(order_id,kind,debit,credit,amount) VALUES (1,'sale','escrow:1','available:1',99999)",
            'state bypass' => "UPDATE orders SET state='Completed'",
            'buyer replacement' => 'UPDATE orders SET buyer=4',
            'seller replacement' => 'UPDATE listings SET seller=4',
            'wrong total' => 'UPDATE orders SET amount=999',
            'wrong fee' => 'UPDATE orders SET fee=0',
            'full fee' => 'UPDATE orders SET fee=amount',
            'unbacked cancellation' => "UPDATE orders SET state='Cancelled'",
            'unbacked pending order' => "INSERT INTO orders(buyer,listing,quantity,unit_price,amount,fee,request_key,state)
                VALUES (4,1,1,1020,1020,26,'e27510a9-de78-4c0c-895d-ca913bac63a0','Pending')",
            'direct oversell' => "INSERT INTO orders(buyer,listing,quantity,unit_price,amount,fee,request_key,state)
                VALUES (4,1,10,1020,10200,255,'e27510a9-de78-4c0c-895d-ca913bac63a0','Pending')",
            'bogus order amount' => "INSERT INTO orders(buyer,listing,quantity,unit_price,amount,fee,request_key,state)
                VALUES (4,1,1,1,1,0,'e27510a9-de78-4c0c-895d-ca913bac63a0','Pending')",
            'delete order' => 'DELETE FROM orders WHERE id=1',
        ];
        $accepted = [];
        foreach ($cases as $name => $sql) {
            DB::beginTransaction();
            try {
                DB::statement($sql);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
                $accepted[] = $name;
                
            } catch (QueryException $e) {
                
                $this->assertContains((string) $e->getCode(), ['23502','23503','23505','23514','P0001','42501']);
            } finally {
                DB::rollBack();
            }
        }
        $this->assertSame([], $accepted);
        $this->assertDatabaseHas('listings', ['stock'=>9]);
        $this->assertDatabaseHas('orders', ['state'=>'Escrow_Locked']);
    }

    public function test_deposit_and_order_fields_cannot_be_supplied_by_client(): void
    {
        $this->withToken('alice')->postJson('/api/orders', $this->payload() + [
            'buyer'=>4, 'fee'=>0, 'amount'=>1, 'state'=>'Completed', 'seller'=>3,
        ])->assertOk()->assertJson(['buyer'=>3, 'fee'=>26, 'amount'=>1020, 'state'=>'Escrow_Locked']);
    }

    public function test_insufficient_credit_and_self_purchase(): void
    {
        DB::table('listings')->update(['price'=>10201]);
        $this->withToken('alice')->postJson('/api/orders', $this->payload())->assertConflict();
        $this->withToken('seller')->postJson('/api/orders', $this->payload())->assertForbidden();
        $this->withToken('arbiter')->postJson('/api/orders', $this->payload())->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('listings',['stock'=>10]);
    }
}
