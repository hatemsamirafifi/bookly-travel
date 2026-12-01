-- PostgreSQL 15 design experiment. Only the disposable synthetic database is an allowed target.
\set ON_ERROR_STOP on
SELECT current_database() = 'bookly_u7_legacy' AND current_user = 'bookly_test'
       AND EXISTS (SELECT 1 FROM public.tours WHERE id = 71002 AND slug = 'synthetic-optionless')
       AND (SELECT count(*) FROM public.tours) = 4 AS fixture_target \gset
\if :fixture_target
\else
    \echo Refusing to run the U7 design experiment outside its synthetic fixture.
    SELECT 1 / 0;
\endif

SET TIME ZONE 'UTC';
SET statement_timeout = '60s';
SET lock_timeout = '5s';

\echo === Show why the existing unique constraint cannot guard optionless dates ===
BEGIN;
ALTER TABLE public.tour_departures ALTER COLUMN tour_option_id DROP NOT NULL;
INSERT INTO public.tour_departures (tour_id, starts_at, local_date, local_time, capacity)
SELECT 71002, starts_at, local_date, local_time, capacity
FROM public.tour_departures CROSS JOIN generate_series(1, 2) WHERE id = 71001;
SELECT count(*) = 2 AS old_unique_accepts_two_null_keys
FROM public.tour_departures WHERE tour_id = 71002 AND tour_option_id IS NULL \gset
\if :old_unique_accepts_two_null_keys
    \echo Observed two duplicate optionless keys under the legacy UNIQUE constraint.
\else
    SELECT 1 / 0;
\endif
ROLLBACK;

\echo === Proposed migration 1, out of transaction ===
CREATE UNIQUE INDEX CONCURRENTLY tour_departures_optionless_start_unique
    ON public.tour_departures (tour_id, starts_at)
    WHERE tour_option_id IS NULL;

SELECT i.indisvalid AND i.indisready AND i.indisunique AS index_ready
FROM pg_catalog.pg_index i
WHERE i.indexrelid = 'public.tour_departures_optionless_start_unique'::regclass \gset
\if :index_ready
\else
    SELECT 1 / 0;
\endif

\echo === Proposed migration 2 and disposable behavioral checks ===
BEGIN;
ALTER TABLE public.tour_departures
    DROP CONSTRAINT tour_departures_capacity_check,
    ALTER COLUMN capacity DROP NOT NULL,
    ALTER COLUMN tour_option_id DROP NOT NULL;
ALTER TABLE public.availability_rules ALTER COLUMN capacity DROP NOT NULL;

DO $rehearsal$
DECLARE
    original public.tour_departures%ROWTYPE;
    inserted_rows integer;
BEGIN
    SELECT * INTO STRICT original FROM public.tour_departures WHERE id = 71001;

    INSERT INTO public.tour_departures (tour_id, starts_at, local_date, local_time)
    VALUES (71002, original.starts_at, original.local_date, original.local_time),
           (71004, original.starts_at, original.local_date, original.local_time),
           (71002, original.starts_at + INTERVAL '2 hours', original.local_date, '12:00');
    GET DIAGNOSTICS inserted_rows = ROW_COUNT;
    IF inserted_rows <> 3 THEN RAISE EXCEPTION 'Distinct optionless keys were not accepted'; END IF;

    INSERT INTO public.tour_departures (tour_id, starts_at, local_date, local_time)
    VALUES (71002, original.starts_at, original.local_date, original.local_time)
    ON CONFLICT (tour_id, starts_at) WHERE tour_option_id IS NULL DO NOTHING;
    GET DIAGNOSTICS inserted_rows = ROW_COUNT;
    IF inserted_rows <> 0 THEN RAISE EXCEPTION 'Optionless replay inserted a duplicate'; END IF;

    BEGIN
        INSERT INTO public.tour_departures (tour_id, starts_at, local_date, local_time)
        VALUES (71002, original.starts_at, original.local_date, original.local_time);
        RAISE EXCEPTION 'Unprotected optionless duplicate succeeded';
    EXCEPTION WHEN unique_violation THEN
        NULL;
    END;

    INSERT INTO public.tour_departures (tour_id, tour_option_id, starts_at, local_date, local_time)
    VALUES (71001, 71001, original.starts_at, original.local_date, original.local_time)
    ON CONFLICT (tour_option_id, starts_at) DO NOTHING;
    GET DIAGNOSTICS inserted_rows = ROW_COUNT;
    IF inserted_rows <> 0 THEN RAISE EXCEPTION 'Optioned replay inserted a duplicate'; END IF;

    INSERT INTO public.tour_departures (tour_id, tour_option_id, starts_at, local_date, local_time)
    VALUES (71001, 71001, original.starts_at + INTERVAL '1 day', original.local_date + 1, original.local_time);

    INSERT INTO public.availability_rules (tour_id, rule_type, start_date, end_date, start_time)
    VALUES (71002, 'specific_date', original.local_date, original.local_date, original.local_time);

    IF (SELECT count(*) FROM public.tour_departures WHERE capacity IS NULL) <> 4
        OR (SELECT capacity FROM public.tour_departures WHERE id = 71001) IS DISTINCT FROM 2
        OR (SELECT capacity FROM public.tour_departures WHERE id = 71002) IS DISTINCT FROM 5
        OR (SELECT count(*) FROM public.availability_rules WHERE capacity IS NULL) <> 1
        OR (SELECT capacity FROM public.availability_rules WHERE id = 71002) IS DISTINCT FROM 9 THEN
        RAISE EXCEPTION 'Capacity-free writes or historical value retention failed';
    END IF;
END
$rehearsal$;

\echo === Preview a supplier-authored synthetic disposition without writing tour state ===
WITH signed_fixture(tour_id, partner_id, enabled) AS (VALUES (71002, 71001, true), (71004, 71002, false))
SELECT t.id AS synthetic_tour, t.availability_enabled AS stored, m.enabled AS proposed,
       m.enabled IS TRUE AS sale_switch_in_preview
FROM public.tours t LEFT JOIN signed_fixture m ON m.tour_id = t.id AND m.partner_id = t.partner_id
ORDER BY t.id;

\echo Verified both replay keys, separate tour/start keys, and capacity-free departure and rule writes.
ROLLBACK;
DROP INDEX public.tour_departures_optionless_start_unique;

\echo === Confirm the proposal left the synthetic baseline schema and rows in place ===
SELECT attrelid::regclass, attname, attnotnull
FROM pg_catalog.pg_attribute
WHERE (attrelid = 'public.tour_departures'::regclass AND attname IN ('capacity', 'tour_option_id'))
   OR (attrelid = 'public.availability_rules'::regclass AND attname = 'capacity')
ORDER BY attrelid::regclass::text, attname;
SELECT count(*) AS tours, count(availability_enabled) AS mapped_tours FROM public.tours;
