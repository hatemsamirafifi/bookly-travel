# B5 data model

## Additive migration

`backend/database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php`

| Column | Type | Nullable | Default | Meaning |
| --- | --- | --- | --- | --- |
| `sales_suspended_at` | timestamp with time zone | yes | null | When sales were manually suspended; null = not suspended |
| `sales_suspended_by` | unsigned big integer (FK users, null on delete) | yes | null | Admin actor for the current suspension |
| `sales_suspension_reason` | text | yes | null | Internal corrective reason available to authorized administrators |

No backfill and no data updates. Existing rows are not suspended (`null`). No
index is required: reads occur on the already-locked Tour row or small card
batches; the discovery query excludes `sales_suspended_at IS NOT NULL` via the
existing `bookable` scope.

## State semantics

- **Suspended**: `sales_suspended_at IS NOT NULL`.
- **Accepts new bookings**: `availability_enabled === true && ! suspended`.
- **Publicly bookable/discoverable**: existing invariant
  (`published && eligible owner && valid pricing && upcoming availability`) plus
  `! suspended`.
- **Published scope**: unchanged (`status = published`); suspension never
  changes lifecycle or publication.
- **Reinstatement**: clears `sales_suspended_at`, `sales_suspended_by`,
  `sales_suspension_reason`. Normal booking gates still apply.
- **Idempotency**: repeated suspend on suspended row or reinstate on
  non-suspended row performs no write and no audit insert.
- **Audit**: existing append-only `governance_audit_logs` rows with
  `target_type = tour`, `target_id = tours.id`, action names
  `tour.sales_suspended` / `tour.sales_reinstated`; actor/target morph maps
  unchanged; `before_state` / `after_state` store `sales_suspended` and
  `availability_enabled`; `metadata.reason` stores the reason. Timestamp is the
  audit row `created_at`.

## Touched existing tables

None structurally. Reads touch `tours`, `tour_translations`, `availability_rules`,
`tour_departures`, `reviews`, `review_responses`, `partners`,
`governance_audit_logs`, `bookings` and payments only through existing
ownership/queries. No payment, booking, ledger, webhook or reconciliation table
changes.
