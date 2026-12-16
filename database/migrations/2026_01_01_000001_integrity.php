<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fixed_seller() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.seller IS DISTINCT FROM OLD.seller THEN
        RAISE EXCEPTION 'Listing seller is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER fixed_seller BEFORE UPDATE ON listings
FOR EACH ROW EXECUTE FUNCTION fixed_seller();

CREATE OR REPLACE FUNCTION order_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE item listings%ROWTYPE;
BEGIN
    IF TG_OP = 'INSERT' THEN
        PERFORM 1 FROM actors WHERE id = NEW.buyer AND NOT arbiter FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Invalid buyer' USING ERRCODE = '23514'; END IF;
        SELECT * INTO item FROM listings WHERE id = NEW.listing FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Missing listing' USING ERRCODE = '23503'; END IF;
        IF NEW.state <> 'Pending' OR NEW.buyer = item.seller
           OR NEW.unit_price <> item.price
           OR NEW.quantity IS NULL OR NEW.quantity NOT BETWEEN 1 AND 10000
           OR item.stock < NEW.quantity THEN
            RAISE EXCEPTION 'Invalid initial order' USING ERRCODE = '23514';
        END IF;
        UPDATE listings SET stock = stock - NEW.quantity WHERE id = NEW.listing;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Order history is immutable' USING ERRCODE = '23514';
    END IF;
    IF (to_jsonb(NEW) - 'state') IS DISTINCT FROM (to_jsonb(OLD) - 'state') THEN
        RAISE EXCEPTION 'Order terms are immutable' USING ERRCODE = '23514';
    END IF;
    IF NOT (NEW.state = OLD.state
        OR (OLD.state = 'Pending' AND NEW.state = 'Escrow_Locked')
        OR (OLD.state = 'Escrow_Locked' AND NEW.state IN ('Delivered','Cancelled','Disputed'))
        OR (OLD.state = 'Delivered' AND NEW.state IN ('Completed','Disputed'))
        OR (OLD.state = 'Disputed' AND NEW.state IN ('Refunded','Completed'))) THEN
        RAISE EXCEPTION 'Invalid state transition' USING ERRCODE = '23514';
    END IF;
    IF NEW.state <> OLD.state AND NEW.state IN ('Cancelled','Refunded') THEN
        UPDATE listings SET stock = stock + NEW.quantity WHERE id = NEW.listing;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER order_guard BEFORE INSERT OR UPDATE OR DELETE ON orders
FOR EACH ROW EXECUTE FUNCTION order_guard();

CREATE OR REPLACE FUNCTION posting_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE o orders%ROWTYPE;
DECLARE seller_id bigint;
DECLARE expected_debit text;
DECLARE expected_credit text;
DECLARE expected_amount bigint;
DECLARE source_balance numeric;
BEGIN
    -- Validate the shape and authorized account types of each posting.
    IF NEW.kind = 'deposit' THEN
        IF NEW.debit IS DISTINCT FROM 'clearing'
           OR NOT EXISTS (SELECT 1 FROM actors WHERE 'available:' || id = NEW.credit AND NOT arbiter)
        THEN RAISE EXCEPTION 'Invalid deposit accounts' USING ERRCODE = '23514'; END IF;
        RETURN NEW;
    END IF;

    SELECT * INTO o FROM orders WHERE id = NEW.order_id FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Missing order' USING ERRCODE = '23503'; END IF;
    -- Let the per-order unique constraint reject duplicates.
    IF EXISTS (SELECT 1 FROM transfers WHERE order_id = NEW.order_id AND kind = NEW.kind)
    THEN RAISE EXCEPTION 'Duplicate posting' USING ERRCODE = '23505'; END IF;

    SELECT seller INTO seller_id FROM listings WHERE id = o.listing;
    expected_debit := 'escrow:' || o.id;
    CASE NEW.kind
        WHEN 'hold' THEN
            IF o.state <> 'Pending' THEN RAISE EXCEPTION 'Unexpected hold' USING ERRCODE = '23514'; END IF;
            PERFORM 1 FROM actors WHERE id = o.buyer FOR UPDATE;
            expected_debit := 'available:' || o.buyer;
            expected_credit := 'escrow:' || o.id;
            expected_amount := o.amount;
        WHEN 'sale' THEN
            IF o.state NOT IN ('Delivered','Disputed') THEN RAISE EXCEPTION 'Unexpected sale' USING ERRCODE = '23514'; END IF;
            expected_credit := 'available:' || seller_id;
            expected_amount := o.amount - o.fee;
        WHEN 'fee' THEN
            IF o.state NOT IN ('Delivered','Disputed') THEN RAISE EXCEPTION 'Unexpected fee' USING ERRCODE = '23514'; END IF;
            expected_credit := 'platform';
            expected_amount := o.fee;
        WHEN 'return' THEN
            IF o.state NOT IN ('Escrow_Locked','Disputed') THEN RAISE EXCEPTION 'Unexpected refund' USING ERRCODE = '23514'; END IF;
            expected_credit := 'available:' || o.buyer;
            expected_amount := o.amount;
        ELSE RAISE EXCEPTION 'Unknown posting' USING ERRCODE = '23514';
    END CASE;

    IF NEW.debit IS DISTINCT FROM expected_debit OR NEW.credit IS DISTINCT FROM expected_credit
       OR NEW.amount IS DISTINCT FROM expected_amount THEN
        RAISE EXCEPTION 'Invalid posting terms' USING ERRCODE = '23514';
    END IF;
    SELECT COALESCE(sum(delta),0) INTO source_balance FROM entries WHERE account = NEW.debit;
    IF source_balance < NEW.amount THEN
        IF NEW.kind = 'hold' THEN
            -- Dedicated business SQLSTATE, mapped to HTTP 409 after rollback.
            RAISE EXCEPTION 'Insufficient ledger funds' USING ERRCODE = 'P2001';
        END IF;
        RAISE EXCEPTION 'Insufficient escrow funds' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER posting_guard BEFORE INSERT ON transfers
FOR EACH ROW EXECUTE FUNCTION posting_guard();

CREATE OR REPLACE FUNCTION check_order_postings() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE oid bigint;
DECLARE o orders%ROWTYPE;
DECLARE actual text[];
DECLARE expected text[];
BEGIN
    IF TG_TABLE_NAME = 'orders' THEN oid := NEW.id; ELSE oid := NEW.order_id; END IF;
    IF oid IS NULL THEN RETURN NULL; END IF;
    SELECT * INTO o FROM orders WHERE id = oid;
    SELECT array_agg(kind ORDER BY kind) INTO actual FROM transfers WHERE order_id = oid;
    CASE o.state
        WHEN 'Escrow_Locked' THEN expected := ARRAY['hold'];
        WHEN 'Delivered' THEN expected := ARRAY['hold'];
        WHEN 'Disputed' THEN expected := ARRAY['hold'];
        WHEN 'Cancelled' THEN expected := ARRAY['hold','return'];
        WHEN 'Refunded' THEN expected := ARRAY['hold','return'];
        WHEN 'Completed' THEN
            IF o.fee > 0 THEN expected := ARRAY['fee','hold','sale']; ELSE expected := ARRAY['hold','sale']; END IF;
        ELSE RAISE EXCEPTION 'Order cannot persist in Pending' USING ERRCODE = '23514';
    END CASE;
    IF actual IS DISTINCT FROM expected THEN
        RAISE EXCEPTION 'Order and ledger disagree' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER order_postings AFTER INSERT OR UPDATE ON orders
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_order_postings();
CREATE CONSTRAINT TRIGGER transfer_postings AFTER INSERT ON transfers
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_order_postings();

CREATE INDEX transfers_debit_idx ON transfers (debit);
CREATE INDEX transfers_credit_idx ON transfers (credit);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER transfer_postings ON transfers;
DROP TRIGGER order_postings ON orders;
DROP TRIGGER posting_guard ON transfers;
DROP TRIGGER order_guard ON orders;
DROP TRIGGER fixed_seller ON listings;
DROP FUNCTION check_order_postings(), posting_guard(), order_guard(), fixed_seller();
DROP INDEX transfers_debit_idx, transfers_credit_idx;
SQL);
    }
};
