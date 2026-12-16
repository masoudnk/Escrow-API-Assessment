-- Execute as the optional runtime login on the isolated assessment DB after role setup.
-- Run with psql -v ON_ERROR_STOP=1 -f scripts/verify-runtime-role.sql.
-- No data should be modified. This script expects demo fixture IDs.
DO $$
BEGIN
    BEGIN EXECUTE 'ALTER TABLE transfers DISABLE TRIGGER ALL';
        RAISE EXCEPTION 'Runtime could disable triggers';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'DDL blocked'; END;
    BEGIN INSERT INTO transfers(kind,debit,credit,amount) VALUES ('deposit','clearing','available:3',1);
        RAISE EXCEPTION 'Runtime could deposit';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Deposit blocked'; END;
    BEGIN UPDATE listings SET stock=999;
        RAISE EXCEPTION 'Runtime could set stock';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Stock modification blocked'; END;
    BEGIN UPDATE actors SET arbiter=true;
        RAISE EXCEPTION 'Runtime could change role';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Actor role modification blocked'; END;
    BEGIN UPDATE actors SET id=999 WHERE id=2;
        RAISE EXCEPTION 'Runtime could change identity';
    EXCEPTION WHEN check_violation THEN RAISE NOTICE 'Identity modification blocked'; END;
    BEGIN DELETE FROM transfers;
        RAISE EXCEPTION 'Runtime could delete postings';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Delete blocked'; END;
    BEGIN TRUNCATE transfers;
        RAISE EXCEPTION 'Runtime could truncate postings';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Truncate blocked'; END;
    BEGIN EXECUTE 'CREATE TABLE runtime_forbidden(x int)';
        RAISE EXCEPTION 'Runtime could create table';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Schema creation blocked'; END;
    BEGIN UPDATE transition_receipts SET result_state='Refunded';
        RAISE EXCEPTION 'Runtime could rewrite receipts';
    EXCEPTION WHEN insufficient_privilege THEN RAISE NOTICE 'Receipt modification blocked'; END;
END $$;
