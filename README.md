# Escrow marketplace API

Laravel 12 · PHP 8.4.1+ · PostgreSQL 17. Final assessment edition (v3.1), for a fresh exercise database; not an upgrade script for a previously deployed schema. Backend exercise with a seeded listing of ten units. No web UI or external payment provider.

## Reproduce the tests

Use the manual **Escrow tests** GitHub Actions workflow, or run the commands below with Composer 2, PHP CLI 8.4.1 or later in the 8.x series (including pdo_pgsql, DOM, XML and mbstring), and PostgreSQL. Create a dedicated empty database named `escrow_test` owned by the test role. **Each feature test drops and rebuilds all tables in this database.** Use an isolated instance, never production credentials. Leave DB_URL unset and configuration uncached.

```sh
cp .env.example .env
# Set DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD in .env
composer install
php artisan key:generate
php artisan test --testsuite=Unit # no DB connection required
php artisan test
vendor/bin/phpstan analyse --memory-limit=512M
composer audit --locked
```

The test suite checks the connected database name before migration. Run one suite per database. The concurrency tests require proc_open and separate PostgreSQL connections under the same role.

## Try a purchase

Create a separate empty database called `escrow`, select it in .env, then run `php artisan migrate --seed` and `php artisan serve`. The seed is for a fresh local database only. Use these commands in another terminal.

```sh
base=http://127.0.0.1:8000/api/orders
curl -i "$base" -H 'Accept: application/json' -H 'Authorization: Bearer alice' \
  -H 'Content-Type: application/json' \
  -d '{"listing":1,"quantity":1,"key":"ad650bc7-280a-47cc-a4d8-36c62c08607e"}'
curl -i -X POST "$base/1/deliver" -H 'Accept: application/json' -H 'Authorization: Bearer seller'
curl -i -X POST "$base/1/complete" -H 'Accept: application/json' -H 'Authorization: Bearer alice'
```

Use the returned order ID in place of 1 after the first purchase. Seed tokens alice, bob, carol, dan, seller and arbiter are deliberately public test fixtures. Only their hashes are stored. Never expose this demo on a public host. Account provisioning, credential rotation and real deposits are outside the exercise.

## Rules and assumptions

POST /api/orders accepts a positive JSON integer listing ID, JSON integer quantity (1–10,000), and UUID string. Numeric strings, booleans, nulls and floats are rejected. API errors are JSON even without an Accept header. The server takes price and seller from the listing. Replaying a buyer's key returns the current order with HTTP 200. Changing the payload under the same key returns 409. Invalid input returns 422, missing credentials 401, forbidden roles 403, unknown events and missing resources 404, and state, stock or funding conflicts 409. Exhausted transient concurrency retries return 503 with Retry-After: 1. Send Accept: application/json.

Pending exists only inside the purchase transaction. The internal lock event moves it to Escrow_Locked. POST /api/orders/{id}/{event} then accepts these transitions.

| From | Event | Actor | To |
|---|---|---|---|
| Escrow_Locked | deliver | seller | Delivered |
| Escrow_Locked | cancel | buyer | Cancelled |
| Escrow_Locked or Delivered | dispute | buyer | Disputed |
| Delivered | complete | buyer | Completed |
| Disputed | refund | arbiter | Refunded |
| Disputed | release | arbiter | Completed |

Send a UUID in the optional `Idempotency-Key` header for order state mutations. The receipt is written in the same transaction as the state and ledger changes. Repeating the same event, order, actor and key returns the original order state and immutable terms even if the order advanced later. Reusing the key for another operation returns 409 (or the applicable access error). Omit the header only if retries are not required; a duplicate transition without the key receives 409. Terminal orders cannot move again. Full cancellation or refund restores stock once. A post-delivery refund assumes the arbiter has verified asset recovery. Listing ownership stays fixed. No partial refunds.

## Ledger and concurrency

Each transfer stores both legs and one positive integer amount. The entries view projects the debit as negative and the credit as positive, making each posting zero-sum. Available funds belong to an actor and escrow belongs to one order. Starting credits come from a clearing account. A database trigger rejects updates, deletes and truncation. An optional `database/runtime-role.sql` installs a new NOLOGIN, non-owner role with bounded table/column grants. Create a separate secure LOGIN with only membership in that role. Never run the script against an existing application database without reviewing role names, schema and ownership. Only the migration owner runs migrations and demo seeds. The runtime cannot disable triggers, directly alter inventory/roles, or post deposits. Logs record 401/403 status, method, path and server-generated request UUID without tokens; the request UUID is also returned in X-Request-ID. No production deployment is claimed.

The example fee is 250 basis points rounded half up once per order. The order stores unit_price so later listing price changes cannot alter historical terms. A purchase of 1,020 minor units holds 1,020, pays 994 to the seller and credits 26 to the platform on completion. Zero fees produce no posting. Price and quantity bounds keep arithmetic within signed 64-bit integers.

At PostgreSQL READ COMMITTED, a buyer row lock serializes all spending from that wallet, including across listings. After acquiring it, a fresh query checks the idempotency key. A listing row lock serializes the stock check. A database trigger validates the order snapshot and decrements stock when the order is inserted. A trigger restores stock on cancellation or refund, within the same transaction. Concurrent incoming credits can only increase available funds. Transitions lock the order before checking its state. Refunds also acquire the listing write lock during restocking. Market operations own the top-level transaction. A bounded retry wrapper runs each Laravel transaction once and retries only PostgreSQL SQLSTATE 40P01 and 40001, up to five total attempts, with bounded randomized exponential backoff. If contention persists it returns 503 and Retry-After. A hold with insufficient funds uses the dedicated SQLSTATE P2001, mapped to 409 after rollback. Other constraint violations remain errors. SQLSTATE detection is independent of database message language. No external side effects occur inside retries.

The race tests hold a gate lock in the parent and dispatch independent PHP processes through the Laravel HTTP kernel. They verify every worker is waiting on a PostgreSQL lock via pg_stat_activity before releasing the gate. Four buyers compete for one unit, then one wallet competes across two listings. Fault tests inject database constraints after the hold and during fee posting to verify rollback of earlier writes. These are integration tests, not throughput benchmarks.

See app/Domain for the purchase DTO, state graph, transaction boundaries and ledger. See tests/Feature/MarketTest.php for executable examples.

## Database defenses

- NOT NULL, CHECK, UNIQUE, and foreign keys reject invalid shapes, ownership references and duplicate keys.
- Order guards prevent edits to the buyer, listing, price snapshot, fee and other immutable terms; illegal state changes are rejected.
- Posting guards validate exact account names, wallet funding, escrow amount, settlement split and posting type against the order. The buyer lock serializes debit checks.
- Deferred constraint triggers check the complete posting set when the transaction commits. A Pending order or an order whose terminal state lacks the matching settlement/refund cannot persist.
- The trigger uses a locked listing row to prevent direct order inserts from overselling. Direct inventory replenishment and user provisioning remain trusted administrative operations.
- Account totals use a PostgreSQL numeric SUM. The posting guard performs the definitive spend check once inside SQL, under the buyer/order lock; the API does not duplicate that query. The transaction rolls back stock/order writes after an unfunded hold; the example integer balance accessor fails on overflow instead of silently narrowing it.

## Review and limitations

The exercise has no real payment gateway, accounts enrollment, production secrets, network deployment, fraud/rate limiting, reconciliation process, or real delivery verification. Fixture tokens are insecure by construction. Use the supplied optional runtime role design as a starting point. Real deposit provisioning remains isolated from runtime and must be authorized. Runtime SQL access is trusted for valid order operations. Direct database access with write/owner/superuser privileges remains a trusted boundary; valid deposits can create credit and administrators may change stock. Protecting against privileged malicious administrators is not claimed. SQL guards support domain rules but do not authenticate the actor initiating direct SQL; role-based authorization is in HTTP.

Database protections intentionally duplicate critical constraints of the service (transition graph and order/fee checks). When changing rules, maintain both layers and test compatibility. An event/audit history for unauthorized attempts, full inventory journal, separate currencies, performance benchmarks, lock exhaustion tests on production-scale data, continuous reconciliation and real accounting controls would be needed for production. The simple SUM-based ledger favors verifiability in this short assessment. Local measured SQL aggregation grew from approximately 0.035 ms for four postings to 2.586 ms for 10,004 and 27.916 ms for 100,004 total postings (one account holds nearly all credits). These are isolated query measurements, not end-to-end throughput. Balance checkpoints or a transactional projection are possible future approaches, requiring invariant and retry tests before adoption.

The suite includes explicit malformed requests, JSON primitives and extreme IDs, 29 original invalid SQL mutations/inserts plus five receipt guard probes, settlement/refund rollback, fee rounding at both bounds, concurrent request scenarios including receipt replay, synthetic SQLSTATE retries (including commit failure and retry exhaustion) and a real PostgreSQL deadlock induced via advisory locks. Separate unit cases cover fee boundaries, state graph and SQLSTATE detection. PHPStan level 8 with Larastan analyzes application/routes/seeders/migrations. The induced deadlock test confirms the server detects a cycle and the purchase retries without double deductions. The race workers use separate Laravel kernels and database connections; they do not measure a deployed HTTP server. The CI workflow is provided for reproducibility; local cloud test results do not imply GitHub Actions has run.

## Final review patch

The externally reviewed baseline v3 was assessed statically and received 95/100 from the independent reviewer based on source and supplied cloud evidence; the reviewer could not execute independently. This edition addresses the six follow-up observations without changing the order graph, monetary rules or ledger storage.

- Unknown event paths are rejected before authentication or locking; missing bearer tokens avoid database access.
- The hold trigger makes the sole definitive balance check with an explicit business SQLSTATE for insufficient funds. Stock and order writes are rolled back when a hold fails.
- Access denial logs include a path and generated request ID, with no credential values.
- PostgreSQL uses native prepared statements and non-stringified results explicitly; the feature suite checks native bigint and boolean types.
- Bounded retry delay, a final 503 with Retry-After, and tests for retry exhaustion and a failure during commit are included.

The v3 score does not constitute a score for this patch. Account history still scales linearly for an active account; production needs load validation and possibly a transactionally consistent balance projection. All demonstration credentials are fixtures; no production readiness is claimed.
