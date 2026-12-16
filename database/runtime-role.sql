-- Optional deployment bootstrap, run once as the migration owner on a dedicated
-- database AFTER migrate. It does not create credentials or grant login access.
-- escrow_runtime must be a NEW role; fail if it already exists.
BEGIN;
CREATE ROLE escrow_runtime NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
GRANT USAGE ON SCHEMA public TO escrow_runtime;
GRANT SELECT ON actors, listings, orders, transfers, entries, transition_receipts TO escrow_runtime;

-- PostgreSQL SELECT FOR UPDATE requires UPDATE privilege on at least one column.
-- These identity columns are protected by a trigger below.
GRANT UPDATE (id) ON actors, listings TO escrow_runtime;
CREATE FUNCTION public.protect_market_identity() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp AS $$
BEGIN
    IF NEW.id IS DISTINCT FROM OLD.id THEN
        RAISE EXCEPTION 'Identity is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER immutable_actor_id BEFORE UPDATE ON actors
FOR EACH ROW EXECUTE FUNCTION public.protect_market_identity();
CREATE TRIGGER immutable_listing_id BEFORE UPDATE ON listings
FOR EACH ROW EXECUTE FUNCTION public.protect_market_identity();

-- Only the vetted order trigger may change stock on behalf of the runtime role.
-- Use a fixed search_path and prevent untrusted users creating public objects.
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
ALTER FUNCTION public.order_guard() SECURITY DEFINER;
ALTER FUNCTION public.order_guard() SET search_path TO pg_catalog, public, pg_temp;
REVOKE EXECUTE ON FUNCTION public.order_guard() FROM PUBLIC;

GRANT INSERT (buyer,listing,quantity,unit_price,amount,fee,request_key,state),
      UPDATE (state) ON orders TO escrow_runtime;
GRANT INSERT (order_id,kind,debit,credit,amount) ON transfers TO escrow_runtime;
GRANT INSERT ON transition_receipts TO escrow_runtime;
GRANT USAGE ON SEQUENCE orders_id_seq, transfers_id_seq TO escrow_runtime;

-- Owner/admin can provision credit; the application role can only post
-- order-related movements. No update, delete, truncate or DDL rights granted.
ALTER TABLE transfers ENABLE ROW LEVEL SECURITY;
CREATE POLICY escrow_runtime_read ON transfers FOR SELECT TO escrow_runtime USING (true);
CREATE POLICY escrow_runtime_post ON transfers FOR INSERT TO escrow_runtime
WITH CHECK (kind <> 'deposit');
COMMIT;
