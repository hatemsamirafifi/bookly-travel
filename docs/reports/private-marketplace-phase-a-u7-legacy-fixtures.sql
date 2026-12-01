-- Synthetic fixtures for the migrated legacy schema immediately before the Phase A additions.
\set ON_ERROR_STOP on
BEGIN;
SET LOCAL TIME ZONE 'UTC';
SELECT current_database() = 'bookly_u7_legacy' AND current_user = 'bookly_test'
       AND NOT EXISTS (SELECT 1 FROM public.tours) AS disposable_fixture_target \gset
\if :disposable_fixture_target
\else
    \echo Refusing to seed anything except the empty disposable U7 database.
    SELECT 1 / 0;
\endif

INSERT INTO public.users (id, name, email, password, role)
VALUES (71001, 'Synthetic supplier', 'supplier@example.invalid', 'fixture-only', 'partner'),
       (71002, 'Synthetic inactive supplier', 'inactive@example.invalid', 'fixture-only', 'partner'),
       (71003, 'Synthetic traveler', 'traveler@example.invalid', 'fixture-only', 'traveler');

INSERT INTO public.partners (id, user_id, onboarding_status, is_active)
VALUES (71001, 71001, 'approved', true), (71002, 71002, 'suspended', false);

INSERT INTO public.categories (id, name, slug) VALUES (71001, 'Synthetic legacy tours', 'synthetic-u7');
INSERT INTO public.tours
    (id, partner_id, category_id, slug, location, duration_minutes, duration_label, price_amount, status)
VALUES
    (71001, 71001, 71001, 'synthetic-optioned', 'Rome', 240, 'Half day', 9000, 'published'),
    (71002, 71001, 71001, 'synthetic-optionless', 'Rome', 480, 'One day', 7000, 'published'),
    (71003, 71001, 71001, 'synthetic-retired-options', 'Rome', 2880, 'Two days', 9000, 'published'),
    (71004, 71002, 71001, 'synthetic-closed', 'Rome', 240, 'Half day', 9000, 'draft');

INSERT INTO public.tour_options (id, tour_id, title, price_amount, group_size_max, start_time, weekdays, status, retired_at)
VALUES
    (71001, 71001, 'Morning option', 9000, 6, '10:00', '[1,3,5]', 'active', NULL),
    (71002, 71003, 'Retired option', 9000, 5, '10:00', NULL, 'retired', CURRENT_TIMESTAMP);

INSERT INTO public.availability_rules (id, tour_id, rule_type, days_of_week, start_time, start_date, end_date, capacity)
VALUES
    (71001, 71001, 'recurring', '[1,3,5]', '10:00', CURRENT_DATE, CURRENT_DATE + 60, 2),
    (71002, 71002, 'recurring', '[1,2,3,4,5]', '10:00', CURRENT_DATE, NULL, 9),
    (71003, 71002, 'specific_date', NULL, '10:00', CURRENT_DATE + 30, CURRENT_DATE + 30, 3);

INSERT INTO public.availability_exceptions (id, tour_id, exception_type, date, start_time, capacity, price_multiplier, created_at)
VALUES
    (71001, 71002, 'block', CURRENT_DATE + 12, NULL, NULL, 1.00, CURRENT_TIMESTAMP),
    (71002, 71001, 'capacity_override', CURRENT_DATE + 30, '10:00', 4, 1.00, CURRENT_TIMESTAMP),
    (71003, 71002, 'price_multiplier', CURRENT_DATE + 30, '10:00', NULL, 1.25, CURRENT_TIMESTAMP);

INSERT INTO public.tour_departures
    (id, tour_id, tour_option_id, starts_at, local_date, local_time, capacity, status, recurrence_rule_id)
VALUES
    (71001, 71001, 71001, (CURRENT_DATE + 30) + '10:00'::time, CURRENT_DATE + 30, '10:00', 2, 'active', 71001),
    (71002, 71003, 71002, (CURRENT_DATE - 30) + '10:00'::time, CURRENT_DATE - 30, '10:00', 5, 'cancelled', NULL);

INSERT INTO public.pricing_tiers (id, tour_id, tour_option_id, name, price, min_participants, max_participants, price_amount)
VALUES
    (71001, 71001, 71001, 'Option tier', 90.00, 1, 4, 9000),
    (71002, 71002, NULL, 'Tour fallback', 70.00, 1, NULL, NULL);

INSERT INTO public.bookings
    (id, reference, traveler_id, tour_id, tour_date, participant_count, price_per_person, total_price,
     status, idempotency_key, tour_option_id, tour_departure_id, pricing_tier_id, pricing_snapshot,
     pending_expires_at, voucher_generated_at, voucher_content_hash)
VALUES
    (71001, 'BKO-U70001', 71003, 71001, CURRENT_DATE + 30, 3, 9000, 27000, 'confirmed', 'synthetic-u7-1',
     71001, 71001, 71001, '{"amount":27000}', NULL, NULL, NULL),
    (71002, 'BKO-U70002', 71003, 71003, CURRENT_DATE - 30, 1, 9000, 9000, 'cancelled', 'synthetic-u7-2',
     71002, 71002, NULL, '{"amount":9000}', NULL, NULL, NULL),
    (71003, 'BKO-U70003', 71003, 71002, CURRENT_DATE - 15, 1, 7000, 7000, 'no_show', 'synthetic-u7-3',
     NULL, NULL, 71002, '{"amount":7000}', NULL, CURRENT_TIMESTAMP, repeat('a', 64)),
    (71004, 'BKO-U70004', 71003, 71001, CURRENT_DATE + 30, 1, 9000, 9000, 'pending_payment', 'synthetic-u7-4',
     71001, 71001, 71001, '{"amount":9000}', CURRENT_TIMESTAMP + INTERVAL '15 minutes', NULL, NULL),
    (71005, 'BKO-U70005', 71003, 71002, CURRENT_DATE + 30, 1, 7000, 7000, 'pending_payment', 'synthetic-u7-5',
     NULL, NULL, 71002, NULL, NULL, NULL, NULL),
    (71006, 'BKO-U70006', 71003, 71002, CURRENT_DATE + 30, 1, 7000, 7000, 'pending_payment', 'synthetic-u7-6',
     NULL, NULL, 71002, NULL, CURRENT_TIMESTAMP - INTERVAL '15 minutes', NULL, NULL),
    (71007, 'BKO-U70007', NULL, 71002, CURRENT_DATE - 10, 1, 7000, 7000, 'completed', 'synthetic-u7-7',
     NULL, NULL, NULL, NULL, NULL, NULL, NULL);

INSERT INTO public.booking_audit_logs
    (id, booking_id, actor_type, actor_id, action, before_state, after_state, metadata, created_at)
VALUES
    (71001, 71003, 'partner', 71001, 'no_show', 'confirmed', 'no_show', '{"fixture":true}', CURRENT_TIMESTAMP);

INSERT INTO public.payments (id, booking_id, stripe_payment_intent_id, stripe_refund_id, type, amount, status)
VALUES
    (71001, 71001, 'synthetic_intent_1', NULL, 'charge', 27000, 'succeeded'),
    (71002, 71002, 'synthetic_intent_2', NULL, 'charge', 9000, 'succeeded'),
    (71003, 71002, 'synthetic_intent_2', 'synthetic_refund_2', 'refund', 9000, 'succeeded'),
    (71004, 71004, 'synthetic_intent_4', NULL, 'charge', 9000, 'pending');

INSERT INTO public.financial_ledger_entries (id, booking_id, payment_id, entry_type, amount, actor, description)
VALUES
    (71001, 71001, 71001, 'charge', 27000, 'system', 'Synthetic capture'),
    (71002, 71002, 71002, 'charge', 9000, 'system', 'Synthetic capture'),
    (71003, 71002, 71003, 'refund', -9000, 'system', 'Synthetic refund');

INSERT INTO public.stripe_webhook_events (stripe_event_id, event_type, processing_status, payload_hash)
VALUES
    ('synthetic_event_1', 'payment_intent.succeeded', 'processed', repeat('1', 64)),
    ('synthetic_event_2', 'charge.refunded', 'received', repeat('2', 64));

COMMIT;
