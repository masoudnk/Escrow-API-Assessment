<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE actors (
    id bigserial PRIMARY KEY,
    token_hash char(64) UNIQUE NOT NULL CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    arbiter boolean NOT NULL DEFAULT false
);
CREATE TABLE listings (
    id bigserial PRIMARY KEY,
    seller bigint NOT NULL REFERENCES actors,
    stock integer NOT NULL CHECK (stock >= 0),
    price bigint NOT NULL CHECK (price BETWEEN 1 AND 1000000000)
);
CREATE TABLE orders (
    id bigserial PRIMARY KEY,
    buyer bigint NOT NULL REFERENCES actors,
    listing bigint NOT NULL REFERENCES listings,
    quantity integer NOT NULL CHECK (quantity BETWEEN 1 AND 10000),
    unit_price bigint NOT NULL CHECK (unit_price BETWEEN 1 AND 1000000000),
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 10000000000000 AND amount = unit_price * quantity),
    fee bigint NOT NULL CHECK (fee = (amount * 250 + 5000) / 10000),
    request_key uuid NOT NULL,
    UNIQUE (buyer, request_key),
    state text NOT NULL CHECK (state IN
      ('Pending','Escrow_Locked','Delivered','Disputed','Completed','Cancelled','Refunded'))
);
CREATE TABLE transfers (
    id bigserial PRIMARY KEY,
    order_id bigint REFERENCES orders,
    kind text NOT NULL CHECK (kind IN ('deposit','hold','sale','fee','return')),
    debit text NOT NULL,
    credit text NOT NULL CHECK (credit <> debit),
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 10000000000000),
    posted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (order_id, kind),
    CHECK ((order_id IS NULL) = (kind = 'deposit'))
);
CREATE VIEW entries AS
    SELECT id, order_id, debit AS account, -amount AS delta FROM transfers
    UNION ALL SELECT id, order_id, credit, amount FROM transfers;
CREATE OR REPLACE FUNCTION reject_rewrite() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Ledger is append-only';
END $$;
CREATE TRIGGER immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON transfers
FOR EACH STATEMENT EXECUTE FUNCTION reject_rewrite();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP VIEW entries; DROP TABLE transfers, orders, listings, actors; DROP FUNCTION reject_rewrite()');
    }
};
