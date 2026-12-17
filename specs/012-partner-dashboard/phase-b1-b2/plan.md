# Technical plan and constitution check

The pinned predecessor and owner exception are recorded in [the specification](spec.md). Apply the ratified v3.0.0 baseline and applicable proposed v4.1.0 safeguards from the pinned constitution. This is a dependent branch with operational reads only. Existing Laravel/Next architecture, Bookly UI, WCAG 2.1 AA, locale parity, API compatibility, documented owner operations and release evidence requirements apply. The only sequencing exception is local development before Gate A. No schema, index, external provider or deployment change is required.

| Existing implementation | Audit and reuse |
| --- | --- |
| Partner landing page, AnalyticsService, onboarding, profile | Landing currently consumes analytics including revenue; use a tenant-scoped action-center endpoint and keep onboarding/status routes. Keep the existing separate analytics feature. |
| Active PartnerBookingController and GetPartnerBookingsAction | GET is routed to Booking domain; Partner controller index is not active. Existing list has date/tour/status and pagination, ignores UI search/tour ID, sorts ties nondeterministically and uses unrelated aggregate filters. Extend active API, retaining existing keys and default date semantics for existing clients. |
| Partner BookingService, resource and booking detail page | Keep the normal lookup and update paths. Use allowlisted projections, prefer stored departure/option and integer pricing, and remove live or invented values for unrecorded purchased facts. |
| BookingAuditLog and BookingNotificationIntent | Reuse the existing relations/table, return a bounded newest-first audit summary without metadata, institution IDs or actor IDs. Report delivery state only from the owned booking's traveler confirmation intent. |
| PartnerRoleMiddleware, Sanctum, BookingPolicy | Middleware re-resolves authenticated partner, handles eligibility and sets tenant context. Filament policy covers admin actions. Add explicit partner read scopes before controller calls and leave existing owner token behavior intact. |
| Catalog and schedule | Use model status, source content, sales switch and the public eligibility projector with eagerly loaded candidate relations. Cap visible warnings and expose truthful counts per category. |
| Frontend | Reuse partner shell, filters, details, toggles and translations. Add responsive list, page controls and action center, preserving operational write affordances only for existing owners. |
| Finance and messaging | Only recorded Connect readiness is available to dashboard. Keep separate finance routes and existing notifications. B4 direct messaging and B6 platform finance are deferred. |

## Authorization matrix

| Actor | Dashboard | List | Detail | Contact / audit | Existing writes and finance |
| --- | --- | --- | --- | --- | --- |
| Anonymous or revoked token | 401 | 401 | 401 | Denied | Denied |
| Traveler or missing partner profile | Concealed 404 | Concealed 404 | Concealed 404 | Denied | Existing rules |
| Inactive or suspended supplier | 403 operations gate | 403 | 403 | Denied | Existing suspension exceptions only |
| Active owner using existing token | Own | Own | Own | Own detail and permitted name search | Existing authorization |
| Explicit read-only Sanctum partner token | `partner:dashboard:read` | `partner:bookings:list` | `partner:bookings:read` | `partner:bookings:contact` or `partner:bookings:audit`, plus route permission | 403 on all other partner routes |
| Supplier A requests B booking | Scoped aggregates | Empty matching list | Uniform 404 | No rows | Existing authorization |

Scoped tokens require the `partner` and `partner:read-only` markers; wildcard legacy tokens remain owners. No token issuance or team management is introduced. Current tour tenant and recorded purchased supplier must agree if the latter exists. Booking ownership precedes every relation, search, count and projection. Sensitive payloads use private no-store responses. Finance permission is outside this package. Opaque actor and diagnostic metadata remain internal.

## Read contracts and verification design

Existing list preserves its response envelope and legacy fields; additive fields and explicit `period` enable the new client. Historical legacy rows still expose purchased date and stored local time if present. For legacy records where no instant exists, classification falls back to the stored local booking date with a documented UTC calendar boundary; no timezone is imputed into the response. The action center reports today only when the local day is determinable. Product groups with a finite preview label that horizon explicitly. Schedule projection is read-only with batched relations. No cross-currency sums are sent. Booking search uses literal case-insensitive matching, with contact-name search limited to the contact entitlement.

Verify on disposable PostgreSQL using the same synthetic footprint before and after, with reserved B cases and locked Phase A regression tests. Inspect identities and JSON content in negative tests. Run PHPStan/Pint, frontend typecheck/ESLint/Jest/build, desktop/mobile Playwright and accessibility. Keep the separate locale SHA in the development branch only after focused review. CI/staging/provider evidence stay attached to their own candidates. No test threshold changes.

## Independent design review disposition

The December 7 scoped OpenCode design review cleared local implementation. Valid tokens missing the basic partner entitlement or identity receive 404. The central partner middleware denies restricted tokens on every route outside its three named read routes before existing operation authorization executes. Cover both a finance read and the existing completion/cancellation mutations. A disagreeing recorded-purchase tenant is excluded even when the requesting supplier owns the tour. Search matches reference and, when permitted, account traveler name. It does not search email, phone, participant names, guest data, cancellation content or audit metadata. SQL treats wildcard characters as literal input.

List page size is 25. Audit returns the newest 30 entries and indicates a longer history. Dashboard previews the next eight dated confirmed bookings and six warnings per page, with bounded catalog scans. API budgets on a warm fixture are 12 queries for list, 12 for detail and 18 for one dashboard catalog batch, including authentication, scoped reads and throttle middleware with the array cache. Compare actual counts and explain any variance.

List permits reference, lifecycle, tour ID/slug/title, allowed traveler name, purchased date/start/timezone/option title, descriptive participant count, purchase amount/currency, optional recorded charge status, creation time and filtered aggregates. Detail additionally permits lawful contact, option pickup snapshot, end timing/offset, purchased unit/tier pricing, cancellation reason/date, redacted audit events (actor type, action, before/after and time) and coarse traveler notification status. Dashboard permits counts, the scheduling and product summary, coarse Connect and account readiness. Test legacy schedule absence, cross-currency bookings, no-store, stable pagination and wrong-owner exclusion.

See the [read contracts](contracts.md) and [verification commands](quickstart.md) for the runnable package.
