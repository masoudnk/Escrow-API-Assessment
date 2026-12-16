<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE transition_receipts (
    actor bigint NOT NULL REFERENCES actors(id),
    request_key uuid NOT NULL,
    order_id bigint NOT NULL REFERENCES orders(id),
    event text NOT NULL,
    result_state text NOT NULL,
    PRIMARY KEY (actor, request_key),
    UNIQUE (order_id, event),
    CHECK (
        (event = 'deliver' AND result_state = 'Delivered')
        OR (event = 'cancel' AND result_state = 'Cancelled')
        OR (event = 'dispute' AND result_state = 'Disputed')
        OR (event IN ('complete','release') AND result_state = 'Completed')
        OR (event = 'refund' AND result_state = 'Refunded')
    )
);
CREATE OR REPLACE FUNCTION validate_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE o orders%ROWTYPE;
DECLARE seller_id bigint;
DECLARE is_arbiter boolean;
DECLARE permitted boolean;
BEGIN
    SELECT * INTO o FROM orders WHERE id = NEW.order_id FOR UPDATE;
    IF NOT FOUND OR o.state IS DISTINCT FROM NEW.result_state THEN
        RAISE EXCEPTION 'Receipt state does not match order' USING ERRCODE = '23514';
    END IF;
    SELECT seller INTO seller_id FROM listings WHERE id = o.listing;
    SELECT arbiter INTO is_arbiter FROM actors WHERE id = NEW.actor;
    permitted := CASE NEW.event
        WHEN 'deliver' THEN NEW.actor = seller_id
        WHEN 'cancel' THEN NEW.actor = o.buyer
        WHEN 'complete' THEN NEW.actor = o.buyer
        WHEN 'dispute' THEN NEW.actor = o.buyer
        WHEN 'refund' THEN is_arbiter
        WHEN 'release' THEN is_arbiter
        ELSE false
    END;
    IF permitted IS DISTINCT FROM true THEN
        RAISE EXCEPTION 'Invalid receipt actor' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER validate_receipt BEFORE INSERT ON transition_receipts
FOR EACH ROW EXECUTE FUNCTION validate_receipt();
CREATE OR REPLACE FUNCTION prevent_receipt_rewrite() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Transition receipts are append-only' USING ERRCODE = '23514';
END $$;
CREATE TRIGGER immutable_receipts BEFORE UPDATE OR DELETE OR TRUNCATE ON transition_receipts
FOR EACH STATEMENT EXECUTE FUNCTION prevent_receipt_rewrite();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE transition_receipts; DROP FUNCTION prevent_receipt_rewrite(), validate_receipt()');
    }
};
