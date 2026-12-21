# B5 implementation tasks

1. Write scope acceptance matrix and continuation artifacts (`spec`, `plan`,
   `contracts`, `data-model`, `research`, `quickstart`) and link parent spec.
2. Add additive tour sales-suspension migration and model state helpers; keep
   `scopePublished` unchanged and make `acceptsNewBookings`/bookable invariant
   exclude suspended tours.
3. Implement admin domain actions `SuspendTourSalesAction` and
   `ReinstateTourSalesAction` with owner-first + tour lock, fresh `manage_tours`
   authorization, mandatory reason, idempotent replay, atomic governance audit
   and post-commit cache/index refresh; expose server-authorized Filament actions
   and visibility.
4. Implement review responder live authorization (`ReviewResponderAccess`) and
   extend Action Center quality warnings (`sales_suspended`, ended schedule incl.
   manual dates, missing schedule) plus authorized visible-unanswered review
   count; keep no scores/ages/ratings/ranking penalties.
5. Implement public suspended-detail behavior: additive availability signal,
   disabled option/date surfaces, localized "Temporarily unavailable", no
   bookable structured offer, retained canonical/hreflang/sitemap, exclusion
   from all discovery and stale-cache guards.
6. Extend Partner Dashboard UI + EN/ES/IT catalogs for quality/corrective reasons
   and authorized review block; keep existing B1 patterns and resolution links.
7. Add targeted backend PostgreSQL Pest tests (transition race/lock/idempotency,
   authorization/isolation, public detail vs discovery/sitemap/cache, booking and
   payment prospective behavior, review responder live checks) and frontend
   Jest/Playwright coverage for supplier and Filament behavior.
8. Update parent Spec 012 continuation link and report changed files, decisions,
   verification commands and limitations. Keep Gate A NO-GO.
