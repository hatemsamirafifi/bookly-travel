# Bookly Travel — Supplier Portal Implementation Plan

> Revision 2.2.0 — 2026-11-29. Owner-directed target, implementation pending. Governing target: Constitution v4.1.0, PRD v3.2.0, Supplier Ecosystem Master Roadmap v1.4.0. Preserve the original 2026-11-10 plan and its evidence in Git history. This revision replaces conflicting planned behavior, not historical implementation facts.

## 1. Scope and historical baseline

Bookly is a private tours-only OTA. Each booking is exclusive to one customer party. Suppliers define products, options, dates, prices and open/closed availability; Bookly validates and accepts payment-backed bookings. Internal fleet, staff/guide/driver allocation, shared seats/pools, dispatch, passenger manifests, ticket issuance, QR, validation, redemption, scanning, attendance and check-in are excluded. Ordinary booking confirmation and booking-related meeting instructions remain. Sponsored Listings and sponsored commission are deferred; no paid ranking infrastructure.

The original supplier plan reported commit `a1e878e`, 282 Jest tests in nine suites and 30 backend tests using isolated PostgreSQL and test doubles; the original evidence is historical, not a current pass. Source-language selection, translations, options and checkout integration were reported implemented locally. A0 must verify the actual main/working branch, code, data, test and release status. Do not assume there are zero real tours/bookings. Preserve all existing numbered specs and evidence.

**Approved language policy:** EGM-001 Option B (repository Constitution v3.0.0, 2026-11-10), unchanged under v4.1.0. One canonical source `en`, `es` or `it`, selected at creation and fixed thereafter. Validate source title/description, generate both derivative locales asynchronously, show current actual-source fallback notice. Spoken guide languages are independent metadata, not staff assignments.

**Merged baseline (2026-11-29):** PR #42 and #43 merged at `main` `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`. A1/A2/A4 are reuse/verification packages; A3 inventory conversion and A5/A6 confirmation/ticket retirement remain blockers. D1–D3/D5/D6 and EGM-001–004 are preserved. See the [EGM-005 design](../../designs/supplier-portal-egm005-design.md), [ADR 0024](../../adr/0024-tour-content-governance.md), [EGM-003 verification](../../reports/supplier-portal-egm003-verification.md) and [EGM-005 verification](../../reports/supplier-portal-egm005-verification.md). The EGM-005 report records S1–S8 as pending staging acceptance.

**Canonical path:** `docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md`. This revision reconciles the proposed active plan in place. The appendix preserves the repository plan and dated checkpoints as they appeared at the baseline.

### Proposed supersession of D4 seat inventory and ticket deliverables

The merged EGM-005 baseline calculates independent departure capacity from participant counts. A3 proposes to change that unit to one exclusive reservation per customer party and close the legacy fallback path. Preserve departure scheduling, transactional locks and safety guards. A5/A6 propose ordinary, secure booking confirmation and a reviewed retirement of PDF vouchers, QR and public verification. Keep historical booking and financial records and preserve D5 per-person tier pricing, EGM-003 moderation and the Stripe/Connect hardening. The [target matrix](../../private-marketplace-regression-matrix.md) records revised acceptance separately from the dated S1–S8 report.

## 2. Navigation and creation flow

| Area | Launch scope |
|---|---|
| Dashboard | A/B: upcoming bookings, action center, authorized alerts |
| Create | A: private tour; C: special offer |
| Manage | A: products/options/availability/pricing; B: quality/revisions; C: pricing rules, offers and codes |
| Bookings | A/B: reservations, detail, confirmation, meeting instructions, messages; D: amendments and cancellation |
| Performance / Reviews | C: organic product and sales analytics; preserve existing reviews |
| Finance | B: basic summary and account readiness; F: earnings, statements, payout and reconciliation |
| Settings | A/E: profile, permissions, notifications, compliance |
| Bookly AI | G: bounded Bookly-funded Gemini assistant when released; OCTO/integration UI deferred |

Creation flow: introductory entry → source locale → private one-day or multi-day activity → content and media → private options (duration, spoken languages, meeting/pickup instructions) → availability and price → preview and admin review. No group/shared option type or resource selection. Draft resume is server-backed and protects against duplicate creation, lost responses and concurrent tab edits. Admin approves the submitted revision; newer edits cannot be published by a stale approval. New options must satisfy reviewed publishing requirements before sale.

## 3. Private reservation model and invariants

- Reuse actual models and APIs where possible. Proposed stable option/departure ID, UTC instant, IANA timezone, sales cutoff, supplier open/closed state and independent computed reservation availability. Default one private reservation per slot. Do not add numeric parallel booking controls without an approved specification. If existing controls require migration, distinguish private units from historical seats, never infer resource counts.
- Participant count is a party bound and optional pricing input, never shared seat inventory. EGM-005 D5 participant-count tiered per-person pricing is the retained mode; fixed group/flat private-party pricing is excluded absent a separate owner amendment. Spec 032 extends categories. Server calculates totals in integer minor units, explicit currency. Quote changes require consent. Preserve booking-time price, participant, option, time and instruction snapshots.
- Atomically hold one exclusive reservation unit on PostgreSQL before payment. Duplicate requests must not consume extra units. Payment expiry releases only the held unit; supplier-closed state remains closed. Confirmation consumes no second unit. Late success after expiry must reconcile safely and must not oversell. Closing sales does not cancel confirmed bookings.
- Timezone and recurring schedule generation must be deterministic and reject ambiguous/nonexistent local times or require explicit resolution. Preserve booked departures. Keep existing public URL and API compatibility until reviewed migrations release.
- Confirmation replaces ticketing: localized email and authorized booking detail contain reference, product/option snapshot, time, party count, price/currency, payment status, meeting instructions, cancellation policy/support. Secure guest access requires proof beyond booking reference. Payment receipts and invoices remain independent. No QR or public validation. Completion is a booking lifecycle event, not attendance evidence.

### Existing contract areas to inspect in A0

`TourWizard.tsx`, `tourWizard.ts`, `BookingOptionsForm.tsx`, `TourService`, `TourOption`, `AvailabilityService`, `CreateBookingAction`, `BookingForm`, `BookingResponseDTO`, `PartnerBookingResource`, `VoucherService`, partner/public API routes, Filament approval, mail/jobs and search indexing. These names were recorded in the original plan; verify actual paths and current implementation before editing. The merged departure-level participant-sum and legacy tour/day or option/day seat contracts must not be silently reinterpreted or allowed to bypass exclusivity. Additive migration and explicit legacy data disposition are mandatory.

## 4. Phase A — Foundation

| Package | Deliverable | Acceptance |
|---|---|---|
| A0 | Repository/data/docs audit and spec mapping | Evidence, compatibility plan, exact branch/commit and unresolved gates; no runtime changes |
| A1 | Partner shell and ownership | Approved supplier access; denied cross-supplier and unauthorized sales |
| A2 | Wizard and draft | Fresh session starts at locale step, single/multi-day tour, repeat save and resume preserve IDs; source/derivative safeguards |
| A3 | Exclusive private availability/pricing | Manual closure, atomic last-unit hold, expiry, no shared seats, cutoff/DST, correct unit labels and totals |
| A4 | Revision and publishing | Correct revision approval, field-level feedback, new option governance, search sellability |
| A5 | Checkout and confirmation | Guest/auth checkout, Stripe sandbox, price drift, duplicate requests, secure confirmation and refund reconciliation |
| A6 | Ticketing retirement | No newly issued ticket/QR; safe historical URL transition and preserved records, invoices and receipts |

Gate A: two owned private options published and booked through actual browser flows; concurrent last-unit booking allows one winner; manual closure survives expiry/refund; EN/ES/IT confirmation; supplier isolation, payment/refund, search, mobile and accessibility tests. Legacy ticket endpoints require a separately reviewed compatibility strategy before removal. No destructive migration in A0.

## 5. Phase B — Supplier Booking Experience

Action center from real data; booking filters/details, snapshots and timeline; resend ordinary confirmation; booking-specific meeting/pickup instruction changes with audit and traveler notification; booking-bound messages with secure guest access, deduplication, abuse controls and anti-bypass; quality issues, corrective actions and admin sales suspension; basic payment/refund visibility by currency and Stripe account status. No operational planner, scanner or attendance. Gate: authorized access only, idempotent messages, changes visible to intended traveler, suspended sales stop without invalidating existing bookings. Delegate access only after E/Spec 031 permission foundation.

## 6. Phase C — Commercial Growth

Special Offers and Flash Sales share the same discount engine. Seasonal, weekend, holiday/date overrides; Early Bird and Last-Minute lead-time rules; promo codes with atomic usage limits. Central authoritative quote engine with versioned rules, deterministic precedence, explicit discount windows vs departure times, honest reference prices, integer rounding and immutable booking snapshots. Proposed non-stacking default awaits spec review. Organic performance, sales, refunds, conversion, booking window and product quality insights; no fake analytics or advertising reporting. Commission has no ranking influence. Gate: overlapping rules, time boundaries, concurrency, quote drift, refund snapshots and reproducible metrics. Map to Spec 032/034 where appropriate; new scope requires verified spec allocation.

## 7. D–H — Dependent extensions

| Phase | Scope and gate |
|---|---|
| D | Amendments/reschedule, full/partial refunds (029), extras/questions and opt-in reminders (033). Availability and price recheck, consent, atomic move, idempotent reconciliation. No attendance tracking. |
| E | Team roles (031), compliance, account security and commercial reliability. No staff scheduling or internal operations. |
| F | Extend 017/028: admin-controlled default, supplier/product, temporary and performance-based commissions; versioned basis-point snapshots; Stripe reconciliation; statements and legally approved self-billing; gated local bank/SEPA/SWIFT/InstaPay and manual settlement with evidence/dual approval. Prevent duplicate disbursement including existing destination charges. No sponsored commission. |
| G | Bookly-funded bounded Gemini assistant, scoped Laravel tools, knowledge base, reviewed suggestions, Filament AI quotas/cost/budget controls; provider/privacy/security release gates. |
| H | OCTO deferred; no implementation or infrastructure. Other external distribution proposals need separate approval. Existing internal APIs/webhooks remain. |

See Master Roadmap v1.4.0 for detailed work packages, finance gates and cross-workstream dependencies. No new spec number is allocated here. Existing OAuth and unrelated redesign work remain intact.

## 8. Verification, deployment and rollback

A0 records existing commands and baseline failures. Implementation requires complete Spec Kit artifacts, verified predecessor, applicable Pest/PostgreSQL, Jest, Playwright, lint, typecheck, build, Pint, PHPStan, accessibility and Lighthouse gates. Verify actual commands against manifests. Test payment success/failure/late webhook/duplicate/refund in Stripe sandbox only; verify translation worker for every source locale before dependent release. Apply additive migrations/backend before consumers; keep old booking/financial records, backups, audit trails and rollback. Test deprecation before deleting old fields/routes. Keep production and regulated payout settings untouched until approved rollout. Report implementation, verification, CI, merge and release status separately.

## Appendix — Supplier plan at the 159ef0b baseline

The complete snapshot below preserves the original investigation, owner decisions and EGM checkpoints. Its seat capacity, scanner and voucher proposals are historical. Use revision 2.2.0 above for the review target.

<details>
<summary>Original plan and dated updates</summary>

# خطة تنفيذ لوحة مورّدي Bookly Travel

> المرجع الأساسي لتسلسل الإنشاء والقائمة الجانبية هو GetYourGuide. كل مرحلة في الخطة تنتهي بنتيجة قابلة للتجربة قبل فتح المرحلة اللي بعدها.

**الهدف** — المورد المعتمد ينشئ منتجًا، يضيف خيارات قابلة للحجز، يضبط التوافر والأسعار، يرسله للمراجعة، ثم يدير حجوزاته من لوحة واحدة.

**المعمارية** — تطوير لوحة Next.js الحالية تحت `/{locale}/partner` وإعادة استخدام حسابات الموردين والمراجعة في Filament. المنتج الأساسي يملك المحتوى، والخيار يحدد ما يشتريه المسافر، والموعد يحدد وقت التنفيذ والسعة المتاحة. Laravel وPostgreSQL هما مرجع السعر والسعة وحالة الحجز.

**التقنيات** — PHP 8.3+ وفق إرشادات المشروع، Laravel 11، Sanctum، PostgreSQL، Redis، Filament 3، Next.js 16، TypeScript، وnext-intl.

**أساس الخطة** — صور GetYourGuide المرفقة، والتوثيق الرسمي لمسار الإنشاء، ومواصفات Bookly الحالية. [إنشاء المنتج](https://supply.getyourguide.support/hc/en-us/articles/13980977168413-Creating-a-new-product) · [دروس المورد](https://supply.getyourguide.support/hc/en-us/sections/14002453180061--Video-Series-Getting-Started-on-GetYourGuide) · [لوحة المورد الحالية](../../../specs/012-partner-dashboard/spec.md) · [اعتماد الموردين](../../../specs/015-partner-onboarding/spec.md) · [محتوى الرحلات](../../../specs/019-tour-content-data/spec.md)

**حالة التنفيذ في `a1e878e`** — لغة التأليف والترجمة وخيارات الحجز موجودة في الكود، والتحقق تم محليًا. المرحلة أ ما زالت مفتوحة لحين استكمال البنود المتبقية وتجربة الإطلاق. المرحلتان ب وج تفضلان ضمن الخطة.

**تحديث 2026-11-11** — الجدول والتقييمات المرتبطة بـ `a1e878e` أدناه تحفظ خط أساس التحقيق. التغييرات الحالية تعيد المسودة غير المجابة إلى خطوة اللغة، وتثبت لغة المسودة المحفوظة، وتحصر النشر في مسار الاعتماد مع رفض تغيير الحالة من نموذج الإدارة العام. نتائج المتابعة وحدود EGM-003 موثقة في [تقرير التنفيذ والمراجعة](../../reports/supplier-portal-v3-goldfish-review.md#egm-002-publication-follow-up-2026-11-11).

**تحديث التنفيذ وقرار أهلية العرض العام — 2026-11-14:** أقسام «تصميم فقط» المؤرخة أدناه تحفظ مرحلة ما قبل الكود؛ التنفيذ الحالي جزئي وغير مقبول بعد، وEGM-003 ما زال مفتوحًا. وافق المالك صراحة على 404 لجولة بقيت منشورة لكن مالكها غير معتمد أو غير نشط، قبل قراءة الكاش ودون كشف محتوى أو بيانات المشغّل، مع رفض الحجز الجديد وإخفائها من البحث وSSR وSEO. تظل 200/غير متاح للجولة المنشورة ذات المالك المؤهل عندما يتعذر حجزها مؤقتًا، ويظل مسار تعليق المورد الذي يعيد جولاته إلى draft كما هو. القرار وحدوده في [ADR 0024](../../adr/0024-tour-content-governance.md)، وأدلة التنفيذ الفعلية في [سجل التحقق](../../reports/supplier-portal-egm003-verification.md). سياسة لغة المصدر والمراحل غير المصرّح بها لا تتغير.

**EGM-003 — قرار صاحب المشروع بتاريخ 2026-11-14 (تصميم فقط، غير منفَّذ)**

- **القرار:** المورد يملك ويحرّر المحتوى القانوني للرحلات. الإدارة تطلب تعديلات بسبب إلزامي وبحقول محددة من قائمة مسموحات. مشتقات Gemini لا تُحرَّر يدويًا أبدًا. تعديل المحتوى المنشور ينشئ نسخة مراجعة مستقلة، والنسخة العامة المعتمدة تبقى كما هي حتى اعتمادها. الاستثناء الإداري يكون فقط عبر إجراء نطاق مخصّص ومصرّح به ومسجَّل، لا عبر نموذج Filament العام.
- **دلالات التصحيح:** المراجعة العادية إلزامية، وهي اختيار تنفيذي ضمن سياسة التصحيح المعتمدة من صاحب المشروع وليست نصًا إضافيًا منه، ولا يوجد مسار نشر طارئ، وإجراء التصحيح لا يستطيع الاعتماد أو النشر ولا يغيّر حالة الرحلة، وحارس الاعتماد EGM-002 يبقى المرجع الوحيد للنشر.
- **سياسة اللغة لم تتغير:** المصدر ثابت `en`/`es`/`it`، والمشتقات تُولَّد من النسخة الحالية بشكل غير حاجب، والبديل المعروض يبقى مع إشعار، ولغات المرشد منفصلة.
- **الحالة:** EGM-003 ما زال مفتوحًا. هذا قرار سياساتي فقط. التصميم التفصيلي النافذ هو [التصميم الفني v3](../../designs/supplier-portal-egm003-governance-v3.md) مع [ملف التنفيذ ومانيفست الاختبارات](../../designs/supplier-portal-egm003-execution-plan.md)، ويشير إليه [فهرس التصميم](../../designs/supplier-portal-egm003-revision-governance.md) كمرجع أساسي. الإصداران v1 وv2 محفوظان كدليل مراجعة تاريخي، وكلاهما لم يجتز مراجعة الجاهزية، ومراجعة مستقلة بتاريخ 2026-11-14 اجتازت التصميم v3 تقنيًا، ومزامنة المستندات التابعة تمت في نفس التاريخ. لم يُنفَّذ فيه أي مخطط أو كود أو اختبار في هذا المسار، والتشغيل الفعلي يحتاج إجازة مستقلة من المالك بعد تأكيد المالك للمزامنة والمانيفست.

| الجزء | المنفّذ | المتبقي من المرحلة أ |
|---|---|---|
| أ١. التنقل والصلاحيات | التغيير بيستخدم مسارات المورد الحالية وصلاحياتها. | ترتيب القائمة حسب المرجع، وتجربة الدخول والملكية عبر الواجهات. |
| أ٢. المعالج واللغة | اختيار لغة التأليف وحفظ المصدر وتوليد الترجمات وحفظ معرّفات الخيارات أثناء الجلسة في `a1e878e`. فتح شاشة اللغة أولًا موجود في تعديل محلي سابق. | قبول بداية المعالج في المتصفح، ثم التمهيد ونوع النشاط واستئناف خطوة الخادم وتعارض التبويبات. |
| أ٣. الخيارات والتوافر | إدارة الخيارات من معالج الإنشاء وصفحة التعديل، وموعد بداية وأيام تشغيل وسعة وسعر لكل خيار. | سجلات المواعيد الفعلية، السعة المشتركة، التسعير للمجموعة، وتقويم التشغيل المرتبط بها. |
| أ٤. المراجعة | إرسال المورد وزر اعتماد الإدارة يتحققان من العنوان والوصف بلغة المصدر. | سد تجاوز التحقق من نموذج الإدارة العام، ثم سجل نسخ المراجعة وطلبات التعديل ومراجعة الخيارات الجديدة لمنتج منشور، وحوكمة نسخ المحتوى بعد قرار EGM-003 بتاريخ 2026-11-14 (تصميم v3 مُراجَع تقنيًا وغير منفَّذ). |
| أ٥. الحجز | اختيار الخيار يصل للدفع، والخادم يحسب سعره وسعته ويحفظ لقطة نصوصه في الحجز. | إظهار لقطة الخيار في تذكرة PDF وواجهة تفاصيل الحجز وقائمته عند المورد، ثم تجربة دفع واسترداد عبر واجهات الاختبار. |

## ١. نقطة البداية والنطاق

- **لا توجد رحلات أو حجوزات قائمة حسب توضيح صاحب المشروع.** نعتمد نموذج الخيارات والمواعيد من البداية. التغييرات في بنية قاعدة البيانات تظل مطلوبة، وتجهيز بيانات تجريبية جزء من الاختبارات. أول خطوة وقت التنفيذ هي فحص عدّادات `tours` و`bookings` للبيئة المستهدفة بصلاحية قراءة قبل تغيير البنية. لو ظهرت بيانات فعلية تخالف الافتراض، يتوقف نشر التغيير على البيئة دي لحين تحديث الخطة.
- **الموجود في الكود** يشمل معالج الرحلة والمسودات والوسائط والمراجعة والحجوزات. الحجز على خيار يستخدم سعره ويحسب السعة على مستوى الخيار واليوم. الرحلة اللي ما اتعملش لها خيارات تفضل على مسار السعر والسعة على مستوى الرحلة واليوم. [معالج الإنشاء](../../../frontend/src/components/partner/tours/TourWizard.tsx) · [إنشاء الحجز](../../../backend/app/Domains/Booking/Actions/CreateBookingAction.php) · [حساب السعة](../../../backend/app/Domains/Booking/Services/AvailabilityService.php)
- **نطاق المحتوى** رحلة ليوم واحد أو متعددة الأيام. لغة التأليف واحدة من `en` و`es` و`it` وتثبت عند إنشاء المنتج. لغات المرشد إعداد تشغيلي لكل خيار ويمكن أن تشمل العربية. التسعير المنفّذ للفرد باليورو. التسعير للمجموعة ضمن استكمال المرحلة أ، وأنواع المنتجات زي تذاكر الدخول وبطاقات المدن خارج نطاقها. [قواعد المحتوى](../../../backend/app/Domains/Partner/Requests/TourContentRules.php) · [نموذج الرحلة](../../../backend/app/Models/Tour.php)
- **تطابق الخطوات** يعني الحفاظ على ترتيب بداية الإنشاء، والفصل بين المحتوى والخيار، وإعداد التوافر والتسعير قبل المراجعة. عدد الصور المطلوب وسياسة المراجعة والعروض تحددها Bookly في إعداداتها. شاشة «نوع النشاط» تحدد مسار الإنشاء، وتصنيف مثل «ثقافي» أو «مغامرات» يظل جزءًا من الاكتشاف والبحث.

## ٢. شكل اللوحة ومسار الإنشاء

| القائمة بالترتيب | المحتوى | الإطلاق |
|---|---|---|
| الرئيسية | يحتاج إجراء، حجوزات قادمة، زر منتج جديد | أ |
| إنشاء | منتج جديد، ثم عرض خاص | أ للمنتج، ج للعروض |
| إدارة | التوافر، المنتجات، العروض الخاصة، نتائج فحص الجودة | أ للتوافر والمنتجات، ب للجودة، ج للعروض |
| الحجوزات | قائمة الحجوزات، الرسائل، مخطط الاستلام، ماسح التذاكر | أ للحجوزات، ب لباقي الأدوات |
| الأداء | نظرة عامة، أداء المنتج، نافذة الحجز، ثم التحويل والأسواق عند توفر القياس | ج |
| التقييمات | التقييمات والردود الموجودة | أ |
| المالية | الإيرادات والاستردادات ثم حالة حساب Stripe | ب |

يبقى الملف الشخصي والإعدادات في قائمة الحساب. الروابط للأدوات الجديدة تظهر وقت تفعيلها. صف المنتج يعرض العنوان، المرجع، حالة النشر، قابلية الحجز، وتنبيه الجودة عند وجوده. التفاصيل تجمع المحتوى والصور والبرنامج والخيارات والتوافر والمراجعة والسجل. [تنقّل GetYourGuide](https://supply.getyourguide.support/hc/en-us/articles/13980993697565-Navigating-the-Supplier-Portal)

| خطوة الإنشاء | البيانات والتصرف المطلوب | شرط الانتقال |
|---|---|---|
| ١. منتج جديد | تمهيد عن المطلوب ثم شرح المنتج الأساسي والخيارات ثم «ابدأ الإنشاء». لو الحساب مقيّد تظهر حالته وخطوته التالية. | اعتماد المورد وصلاحية الإنشاء من الخادم |
| ٢. لغة كتابة المحتوى | المورد يختار الإنجليزي أو الإسباني أو الإيطالي قبل كتابة النص. لغات المرشد تتحدد لكل خيار. | حفظ `source_locale` ومحتوى `translations` تحت اللغة المختارة، وتثبيت اللغة بعد الإنشاء. |
| ٣. نوع النشاط | اختيار رحلة، ثم تحديد يوم واحد أو عدة أيام. | حفظ `activity_type=tour` وتحديد نمط البرنامج |
| ٤. المحتوى | العنوان والمرجع الداخلي الاختياري، الوصف المختصر والكامل، المميزات، المواقع، التصنيف، المشمول وغير المشمول، الصور، تعليمات الحضور، والبرنامج. | الحقول الأساسية صالحة، والبرنامج متعدد الأيام فيه ترتيب واضح للأيام |
| ٥. خيار الحجز | خيار أول داخل المنتج. المورد يضبط الاسم عند تعدد الخيارات، خاص أو مجموعة، المدة، لغات المرشد، نقطة اللقاء أو بيانات الاستلام. يقدر يضيف خيارًا تاني. | خيار واحد مكتمل على الأقل وإعداد لقاء أو استلام مناسب |
| ٦. التوافر والتسعير | المواعيد، المنطقة الزمنية، السعة، حد الحجز المسبق، والاستثناءات. بعدها السعر للفرد أو للمجموعة ومعاينة الإجمالي. | لكل خيار معروض سعر صالح وموعد مستقبلي قابل للبيع، مع توضيح تعارض المواعيد والسعة |
| ٧. المعاينة والإرسال | معاينة خاصة، وقائمة نواقص كل بند فيها يفتح الحقل المعني. زر الإرسال يسجل النسخة اللي هتراجعها الإدارة. | الخادم يعيد التحقق ويعيد حالة `pending_review` عند قبول الطلب |

الجدول يصف التسلسل المستهدف. في `a1e878e` بتبدأ الجلسة الجديدة من «التفاصيل»، وكان زر الرجوع يوصل لشاشة اللغة. التعديل المحلي الحالي يبدأ من «اللغة» وله اختبار واجهة محلي. ترتيب المعالج بعد اختيار اللغة هو التفاصيل، الوسائط، التسعير والخيارات، التوافر، ثم المعاينة والإرسال. استكمال آخر خطوة محفوظة على الخادم ضمن أ٢. [المعالج](../../../frontend/src/components/partner/tours/TourWizard.tsx) · [مخزن المعالج](../../../frontend/src/lib/stores/tourWizard.ts)

## ٣. البيانات وقواعد الحجز

### البيانات المنفّذة

| البيانات | السلوك الحالي |
|---|---|
| `tours.source_locale` | لغة التأليف المختارة عند الإنشاء، والإنجليزي هو القيمة الافتراضية للبيانات الأقدم. المورد يحرّر المحتوى الأصلي بنفس اللغة. |
| `tour_options` | خيار تابع لرحلة، بمعرّف ثابت وترتيب عرض وعنوان وتعليمات استلام ولغات مرشد وسعر للفرد بالسنت وسعة ووقت بداية وأيام تشغيل. الخيار يكون `active` أو `retired`. حذف الخيار من قائمة التعديل يوقف بيعه ويحتفظ بالسجل للحجوزات. |
| `tour_option_translations` | اسم الخيار وتعليمات الاستلام المترجمان حسب معرّف الخيار واللغة. السعر والسعة والمواعيد ولغات المرشد بيانات مشتركة بين اللغات. |
| `bookings` | يحفظ `tour_option_id` واسم الخيار وتعليمات الاستلام ولغة النص كما ظهرت وقت الحجز، مع وقت البداية والسعر والعدد في سجل الحجز. |

**الترجمة.** بعد حفظ المورد نسخة مصدر جديدة، خدمة Gemini بتولّد اللغتين التانيين في الخلفية من النسخة الحالية، وتشمل النص والبرنامج واسم الخيار وتعليمات الاستلام. الوظيفة المتأخرة لنسخة قديمة ما تقدرش تستبدل المحتوى الحالي. التوليد وإعادة المحاولة لنفس النسخة ما يكرروش الأثر، وحفظ المصدر يكتمل من غير انتظار الترجمة. تعديل السعر أو السعة أو الموعد ينعكس من بيانات الخيار. الصفحة العامة تعرض الترجمة الحالية إن توفرت، وإلا تعرض النص الأصلي الحالي مع تنبيه واضح بلغة الصفحة يسمّي لغة المصدر. المحتوى والبرنامج ممكن يرجعوا للمصدر بشكل مستقل، وقيم SEO تطابق المعروض. لغات المرشد منفصلة عن لغة المحتوى. [خدمة الترجمة](../../../backend/app/Domains/Partner/Services/TourTranslationService.php) · [وظيفة التوليد](../../../backend/app/Domains/Partner/Jobs/GenerateTourTranslationJob.php) · [تفاصيل الرحلة العامة](../../../backend/app/Domains/Search/Actions/GetTourDetailAction.php)

**عقد الحجز المنفّذ.** إنشاء الرحلة وتعديلها يستقبلان قائمة `options` في `POST /api/partner/tours` و`PUT /api/partner/tours/{id}`. تفاصيل الرحلة في `GET /api/public/tours/{slug}` تعرض الخيارات النشطة. `POST /api/public/bookings` يستقبل `tour_slug` و`tour_date` و`participant_count` و`locale` و`tour_option_id` عند الحجز على خيار، مع `Idempotency-Key` وسعر الفرد المعروض اختياريًا في `page_load_price` بالسنت. الخادم يقفل صف الرحلة ويتحقق من ملكية الخيار وصلاحيته وأيام تشغيله، ثم يحسب السعة على الخيار واليوم ويعيد حساب السعر. نفاد السعة أو إعادة المفتاح لطلب مختلف يرجع `409`. تغيّر السعر يرجع السعر الجديد مع `price_changed` وتطلب الواجهة موافقة المسافر قبل متابعة الدفع. [مسارات المورد](../../../backend/routes/api/partner.php) · [مسارات الحجز العامة](../../../backend/routes/api/public.php) · [إنشاء الحجز](../../../backend/app/Domains/Booking/Actions/CreateBookingAction.php) · [واجهة الدفع](../../../frontend/src/components/booking/BookingForm.tsx)

### نموذج المواعيد المقترح لاستكمال المرحلة أ

| البيانات | الملكية والقواعد |
|---|---|
| `tours` | إضافة نوع النشاط عند بناء خطوة الاختيار. يستمر رابط عام واحد للمنتج بكل خياراته. |
| `tour_options` | إضافة المرجع الداخلي وإعدادات مراجعة الخيار و`pricing_mode` بقيمة `per_person` أو `per_group`. |
| `tour_departures` | موعد للخيار بمفتاح ثابت، `starts_at` بتوقيت UTC، ومنطقة زمنية من IANA للعرض وإعداد التكرار، ووقت إغلاق الحجز، ومرجع للسعة. التكرار يولّد مواعيد ملموسة داخل نطاق محدد. إعادة تشغيل التوليد تستعمل مفتاحًا فريدًا للخيار ووقت البداية. |
| `tour_capacity_pools` | كل موعد يستخدم وعاء سعة واحد. خياران لنفس الانطلاق يقدرا يشتركا في السعة لو بيستخدموا نفس المركبة أو المجموعة. السعة المستقلة تبقى اختيارًا واضحًا في الإعداد. مشاركة مورد عبر مواعيد متداخلة مختلفة خارج نطاق أول إصدار. |
| `bookings` | توسيع الحجز بمعرّف `tour_departure_id` ومرجع السعة و`reserved_capacity`. تُستكمل اللقطة الحالية بالمنطقة الزمنية ونمط التسعير وطريقة اللقاء أو الاستلام. |
| `tour_review_requests` | سجل مراجعة للمنتج أو الخيار الجديد، فيه نسخة المحتوى المعروضة للإدارة والقرار والسبب. الحالة `changes_requested` تسمح بالإصلاح والإرسال، و`rejected_final` تحتاج قرارًا صريحًا قبل إعادة الفتح. |

**الجدول والسعة.** التكرار الأسبوعي والمواعيد الفردية يولّدوا المواعيد بتوقيت النشاط المحلي، ثم تتحول القيم إلى UTC. وقت محلي غير صالح أو ملتبس بسبب تغيير الساعة يرجع خطأ واضحًا يطلب تصحيح الموعد. موعد اتعمل عليه حجز يفضل محتفظًا بمعرّفه وتاريخه. الإغلاق يوقف البيع الجديد، وتخفيض السعة أقل من الأماكن المحجوزة يُرفض. نافذة الإلغاء تعتمد على وقت الموعد المحفوظ. حجز الدفع المعلق له مهلة منفصلة في `pending_expires_at`.

**السعر.** في نمط الفرد الإجمالي يساوي مبلغ الفرد × العدد. في نمط المجموعة الإجمالي هو مبلغ المجموعة للحجز الواحد ضمن حدود المشاركين. خيار المجموعة الخاصة يتطلب وعاء سعة فارغًا ويحجز سعته بالكامل، حتى لو عدد الركاب الفعلي أقل منها. نراجع كل واجهة تعتمد على `price_per_person` ونضيف `pricing.mode` و`pricing.unit_price` مع إبقاء `total_price` مرجعًا للدفع والاسترداد. نعرض تسمية «للمجموعة» في صفحة الرحلة والدفع والتأكيد. السعر المعلن «ابتداءً من» يُشتق من الخيارات القابلة للحجز. عند توفر النمطين، العرض يبيّن الحد الأدنى لكل وحدة على حدة.

**توسيع عقد الحجز المقترح.** نضيف `GET /api/public/tours/{slug}/departures?option_id=…&from=…&to=…&participant_count=…` لعرض المواعيد والأسعار في نطاق محدود. نوسّع طلب الحجز الحالي بحقول `tour_departure_id` و`expected_total_amount` و`expected_currency`. عند تفعيل السعة المشتركة يقفل الخادم صف المنتج ثم وعاء السعة ويعيد حساب الإجمالي قبل إنشاء الحجز. اختبار العقد المقترح يغطي تغيير السعر ونفاد السعة وإعادة الطلب أثناء الدفع. [متحكم الحجز](../../../backend/app/Domains/Booking/Controllers/Public/BookingController.php) · [استجابة الحجز](../../../backend/app/Domains/Booking/DTOs/BookingResponseDTO.php)

## ٤. المرحلة أ — إطلاق إنشاء الرحلات والخيارات

### أ١. تثبيت نقطة البداية والتنقل والصلاحيات

- **أماكن التغيير** — `frontend/src/components/partner/layout/PartnerSidebar.tsx`، `frontend/src/components/auth/PartnerAuthGuard.tsx`، `backend/routes/api/partner.php`، و`backend/app/Domains/Partner/Middleware/PartnerRoleMiddleware.php`. نعيد استخدام المسارات الحالية للوحة والرحلات والحجوزات والتقييمات.
- **التنفيذ** — نفحص البيئة المستهدفة كما في قسم النطاق. نعيد ترتيب التنقل على سطح المكتب والموبايل، ونُظهر سبب تقييد الإنشاء اعتمادًا على حالة الحساب المسجلة. تحقق ملكية المنتج والخيار والحجز على الخادم في كل قراءة وتعديل. المورد يرى سجلاته فقط حتى لو غيّر المعرّف داخل الرابط.
- **القبول** — مورد معتمد يدخل الإنشاء، وحساب قيد الاعتماد يرى الإجراء المناسب ويرفضه الخادم لو حاول الإنشاء مباشرة. موردان بمعرّفات مختلفة يفشلان في قراءة أو تعديل بيانات بعضهما. [اختبار وصول الحساب الموقوف](../../../backend/tests/Feature/Partner/PartnerSuspendedAccessTest.php)

### أ٢. خطوات المعالج وحفظ المسودة

- **تم** — المعالج يحفظ المحتوى تحت اللغة المختارة. بعد نجاح الحفظ الأول، يستخدم نفس معرّف الرحلة ومعرّفات الخيارات في الحفظ التالي داخل نفس الجلسة. المتصفح يحفظ الخطوة والحقول محليًا. [المعالج](../../../frontend/src/components/partner/tours/TourWizard.tsx) · [اختبار الحفظ بالإسباني وإعادة استخدام المعرّفات](../../../frontend/src/components/partner/tours/__tests__/TourWizard.test.tsx)
- **المتبقي** — تحديث اختبار المتصفح اللي بيفترض إن التفاصيل هي أول خطوة، والتحقق من اختيار اللغة في جلسة جديدة وبعد إعادة التحميل. استرجاع بيانات المتصفح بيحوّل اختيار `null` إلى `en`، وده ممكن يتخطى الاختيار الصريح. القبول يفرّق بين مسودة جديدة بلا اختيار ورحلة قديمة لها مصدر محفوظ. نضيف التمهيد واختيار نوع النشاط، ثم نستكمل استرجاع آخر خطوة من الخادم والتعامل مع تعارض التبويبات وفقدان استجابة أول حفظ.
- **قبول الاستكمال** — مورد يبدأ رحلة متعددة الأيام، يختار اللغة قبل كتابة النص، يحفظ، ويرجع من قائمة المنتجات لنفس المحتوى والخطوة. انقطاع الاستجابة لا يؤدي لإنشاء مسودة مكررة. [اختبار المسودات](../../../backend/tests/Feature/Partner/TourDraftTest.php) · [اختبار إنشاء الرحلة في المتصفح](../../../frontend/tests/e2e/partner/tour-create.spec.ts)

### أ٣. الخيارات والمواعيد والتقويم

- **تم** — `TourOption` تحت `backend/app/Models`، ومحرّر الخيارات مشترك بين الإنشاء والتعديل. أيام تشغيل الخيار تتقاطع مع تقويم الرحلة، والسعة مستقلة لكل خيار ويوم. الحفظ يحدّث الخيارات بمعرّفاتها ويوقف بيع الخيارات المحذوفة من القائمة. [نموذج الخيار](../../../backend/app/Models/TourOption.php) · [محرّر الخيارات](../../../frontend/src/components/partner/tours/BookingOptionsForm.tsx) · [اختبارات الخيارات](../../../backend/tests/Feature/Partner/TourOptionsTest.php)
- **المتبقي** — نضيف سجلات المواعيد وأوعية السعة المشتركة ومساراتها. التقويم يعرض الأماكن المتبقية حسب الخيار والساعة، ويدعم إغلاق موعد أو تعديل سعته وتوقيت إغلاق الحجز.
- **قبول الاستكمال** — نختبر توليد المواعيد من غير مضاعفة، وخيارين بيشتركوا في سعة الانطلاق، وتخفيض سعة مرفوض لو أقل من الأماكن المحجوزة، وحد الحجز قبل وبعد تغيير الساعة.

### أ٤. مراجعة الإدارة والنشر وقائمة المنتجات

- **تم في مسار الاعتماد المخصص** — إرسال المورد وزر اعتماد الإدارة يتحققان من العنوان والوصف بلغة المصدر. غياب الترجمة أو انتظارها أو تقادمها أو فشلها ما يمنعش نشر رحلة مؤهلة. [إرسال الرحلة](../../../backend/app/Domains/Partner/Services/TourService.php) · [الموافقة](../../../backend/app/Domains/Admin/Actions/ApproveTourAction.php)
- **مانع إطلاق في أ٤** — نموذج Filament العام يقدر يحفظ الحالة `published` مباشرة. اختبار محلي معزول نشر مسودة مصدرها `es` من غير نص مصدر أو حدث تدقيق `tour.publish`. كمان نموذج الترجمة العام يسمح بتعديل صفوف اللغات. صلاحية التعديل اليدوي للمشتقات، وربط تعديل المصدر الإداري بالتوليد، نقاط مفتوحة للقرار. [نموذج الإدارة](../../../backend/app/Filament/Resources/TourResource.php#L93-L103) · [حفظ النموذج](../../../backend/app/Filament/Resources/TourResource/Pages/EditTour.php#L61-L69)
- **أماكن التغيير** — `backend/app/Domains/Partner/Controllers/TourController.php`، `TourService::submitForReview`، `backend/app/Filament/Resources/TourResource.php`، و`frontend/src/components/partner/tours/TourList.tsx`. نستخدم سجل الحوكمة والتنبيهات الحالية لقرارات الإدارة.
- **المتبقي** — ربط أخطاء الإرسال بالخطوات، وإضافة «مطلوب تعديل» و«مرفوض نهائيًا» لقائمة المنتجات. قرار الإدارة يرتبط بنسخة الإرسال. تعديل المسودة أثناء المراجعة يحتاج إعادة إرسال، وواجهة الإدارة تمنع اعتماد طلب تجاوزه إرسال أحدث. إضافة خيار لمنتج منشور تدخل المراجعة قبل البيع، والخيارات المنشورة الأخرى تفضل قابلة للبيع حسب توافرها.
- **القبول** — نجرب كل مدخل للنشر في Filament. يرفض كل مدخل العنوان أو الوصف الناقص في المصدر، وأي نشر مسموح يسجل حدث تدقيق `tour.publish`. يتحدد نطاق تعديل الإدارة للمصدر أو المشتقات ويتوثق قبل قبول مسارات التعديل. الإدارة ترجع المنتج بملاحظة مرتبطة بحقل. المورد يصل للحقل ويعيد الإرسال، والمراجع يعتمد النسخة الجديدة فقط. النشر ينعكس في صفحة المنتج والبحث. تغيير الحالة أو آخر موعد قابل للحجز يحدّث إسقاطات البحث والصفحات التي تعرض التوافر.

### أ٥. الحجز والدفع والتذكرة من أول نقرة

- **تم** — المسافر يختار الخيار والتاريخ والعدد، ويستكمل بنفس معرّف الخيار في الدفع. السعر الحالي للفرد بيتحسب من الخيار، وتغيير السعر يظهر قبل متابعة الدفع. تأكيد الحجز وتفاصيله للمسافر يعرضان لقطة اسم الخيار وتعليمات الاستلام ولغتها. واجهة API الخاصة بتفاصيل حجز المورد تُرجع اللقطة أيضًا. [واجهة الدفع](../../../frontend/src/components/booking/BookingForm.tsx) · [استجابة الحجز](../../../backend/app/Domains/Booking/DTOs/BookingResponseDTO.php) · [استجابة تفاصيل المورد](../../../backend/app/Domains/Booking/Resources/PartnerBookingResource.php)
- **المتبقي** — عرض لقطة الخيار في شاشة تفاصيل الحجز عند المورد، وإضافتها مع وقت البداية إلى تذكرة PDF وصف قائمة حجوزات المورد. في التذكرة نحدّث بيانات العرض وبصمة المحتوى معًا. مع توسعة أ٣، نضيف حجز موعد فعلي والتسعير للمجموعة، ثم نتحقق من الدفع والإلغاء والاسترداد على مبلغ الحجز المحفوظ. [خدمة التذكرة](../../../backend/app/Domains/Booking/Services/VoucherService.php) · [شاشة تفاصيل حجز المورد](../../../frontend/src/components/partner/bookings/BookingDetail.tsx) · [قائمة حجوزات المورد](../../../backend/app/Domains/Booking/Actions/GetPartnerBookingsAction.php)
- **قبول الاستكمال** — في مثال أهرامات الجيزة، حجز فردين بسعر `2500` سنت للفرد ينتج `5000`، وحجز الخيار الخاص بـ`9000` سنت للمجموعة ينتج `9000`. تذكرة الحجز تعرض الخيار وموعده كما تم شراؤهما. اختبار PostgreSQL لطلبين متزامنين على آخر مكان يسمح بحجز واحد، والطلب المكرر لا يحجز سعة إضافية. [اختبار الخيارات في الحجز](../../../backend/tests/Feature/Booking/BookingOptionsTest.php) · [اختبار تحديث التذكرة](../../../backend/tests/Feature/Booking/VoucherFreshnessTest.php)

**بوابة الإطلاق أ** — أ١ إلى أ٥ تكتمل في بيئة الاختبار قبل فتح الإنشاء العام. كل مسارات النشر تستخدم التحقق من لغة المصدر وتسجل إجراء النشر. مورد يبدأ من القائمة بنفس التسلسل المرجعي. الإدارة تراجع وتنشر. مسافر يحجز واحدًا من خيارين ثم يرى نفس التفاصيل اللي اتفق عليها. مورد تاني يتمنع من الوصول للحجز. الاختبار يغطي رحلة يوم واحد ورحلة متعددة الأيام، وحالة منتج منشور نفدت مواعيده.

## ٥. المرحلة ب — تشغيل الحجوزات والجودة والمالية

| الجزء | التنفيذ | قبول المرحلة |
|---|---|---|
| **ب١. نتائج الجودة** | داخل إدارة ← نتائج فحص الجودة، نسجل الملاحظة والحقل والموعد إن حدّدته الإدارة، ونرسل تنبيهًا يفتح الإجراء. حالة الجودة منفصلة عن حالة النشر. الإدارة تقدر توقف الحجوزات الجديدة بقرار مسجل، والخادم يطبّقه وقت الحجز. | مورد يشوف الملاحظات ويصل للحقل ويعيد الإرسال. الإيقاف يرفض بيعًا جديدًا ويُبقي تفاصيل الحجوزات الحالية متاحة لأصحابها. |
| **ب٢. مخطط الاستلام** | قائمة حسب اليوم والموعد، ترتّب الحجوزات القريبة اللي ناقصها استلام. المورد يسجل المكان والوقت والتعليمات لكل حجز عند الحاجة. التعديل يسجّل في تاريخ الحجز، ويظهر للمسافر مع تنبيه. | تغيير استلام حجز واحد يصل للمسافر المعني ويظهر في تفاصيله. بيانات الركاب محصورة في المورد المالك. |
| **ب٣. ماسح التذاكر** | نعيد استخدام رابط الـQR للتحقق، ونضيف تسجيل حضور محمي بصلاحية المورد. المسح يعرض نتيجة واضحة للتذكرة الصالحة أو المستخدمة أو غير الصالحة. | مسح متكرر يسجل حضورًا واحدًا. حجز ملغى أو حجز لمورد آخر لا يُسجل حضوره. التحقق العام يظل محدود المعلومات. |
| **ب٤. الرسائل** | محادثة واحدة مرتبطة بالحجز بين المسافر والمورد، برسائل نصية وتنبيهات للرسائل الجديدة. تبدأ من قائمة الحجوزات أو تفاصيل الحجز. | الطرفان يريان السجل، وإعادة إرسال طلب الشبكة لا تضاعف الرسالة، ومورد آخر لا يقدر يفتح المحادثة. |
| **ب٥. المالية** | صفحة تستعمل `/api/partner/financial-summary` وتعرض المدفوعات والاستردادات والصافي بعد الاسترداد لكل عملة، مع حالة حساب Stripe والرابط المناسب. نسمي سجل التحويلات البنكية حسب البيانات المتاحة من Stripe عند إضافته. | أرقام الصفحة تطابق بيانات الدفع والاسترداد للعينة. حالة حساب Stripe غير المكتمل تظهر بإجراء واضح. [مواصفة Stripe](../../../specs/017-stripe-connect-invoicing/spec.md) |

هذه الأجزاء تعتمد على معرّف الحجز والموعد من المرحلة أ. مخطط الاستلام يستعمل حجزًا مؤكدًا. تسجيل الحضور يضيف سجلًا مستقلًا، وحالة الدفع والإلغاء تحتفظ بمساراتها. [إدارة الاستلام](https://supply.getyourguide.support/hc/en-us/articles/26538099419549-Managing-Pickup-Information-for-Your-Bookings) · [ماسح التذاكر](https://supply.getyourguide.support/hc/en-us/articles/13981000684189-Using-the-ticket-scanner-on-the-Supplier-Portal) · [مراجعة الجودة](https://supply.getyourguide.support/hc/en-us/articles/29520437311901-How-to-Resubmit-Your-Product-on-GetYourGuide)

| الواجهة المقترحة | البيانات وقاعدة الكتابة |
|---|---|
| `GET /api/partner/tours/{tourId}/quality-issues` | قائمة ملاحظات مرتبطة بمسار الحقل والموعد والحالة. قرارات الإيقاف والاستئناف من Filament وتستخدم قفل المنتج نفسه اللي يستخدمه الحجز. |
| `GET /api/partner/bookings/pickup-planner` و`PATCH /api/partner/bookings/{reference}/pickup` | المخطط يفلتر بالتاريخ والموعد. التعديل يحفظ المكان والوقت والتعليمات لحجز مؤكد، ويسجل التغيير ويرسل التنبيه بعد نجاح الحفظ. مسار المخطط الثابت يتسجل قبل المسار اللي يطابق أي مرجع حجز. |
| `POST /api/partner/bookings/{reference}/check-in` | سجل حضور واحد لكل حجز في الإصدار الأول، بقيد فريد على معرّف الحجز. إعادة المسح ترجع حالة الحضور المسجلة. نعيد استخدام فحص صلاحية التذكرة ونتحقق من ملكية المورد على الخادم. |
| `GET` و`POST` على `/api/partner/bookings/{reference}/messages` وما يقابلها تحت `/api/public/traveler/bookings/{reference}/messages` | قراءة برسائل مقسمة على صفحات. كل رسالة تحفظ المرسل، والنص، والوقت، ومفتاح طلب يميّز الإعادة. التحقق من الطرف المصرّح له يسبق أي قراءة أو إرسال. |

[مسارات المورد الحالية](../../../backend/routes/api/partner.php) · [مسارات المسافر والتحقق العام](../../../backend/routes/api/public.php)

## ٦. المرحلة ج — العروض والأداء وتحسينات التشغيل

| الجزء | التنفيذ ومعيار القبول |
|---|---|
| **ج١. العروض الخاصة** | إنشاء ← عرض خاص، ثم إدارة العروض عبر `/api/partner/offers`. العرض الأول خصم نسبي على خيار منشور، له بداية شاملة ونهاية حصرية حسب وقت الشراء. نرفض تداخل عرضين نشطين للخيار نفسه. الخادم يحسب الخصم بوحدة العملة الصغرى ويحفظ السعر الأصلي والخصم والإجمالي في الحجز. اختبارات الحدود تغطي قبل البداية وأثناء العرض وبعده والإلغاء. |
| **ج٢. الأداء** | تعرض النظرة العامة والحجوزات والإيراد والتقييم لكل منتج. نافذة الحجز تقاس من وقت إنشاء الحجز إلى انطلاق النشاط. تعريف الفترة والحالات الداخلة في كل مؤشر ظاهر في الواجهة. نختبر الأرقام على بيانات معروفة وتشمل فترة بدون حجوزات. |
| **ج٣. التحويل والأسواق** | نعرّف حدث زيارة صفحة المنتج وحجزًا مؤكدًا قابلًا للربط، ونحدد نافذة الإسناد وإزالة التكرار قبل عرض التحويل. «غير متاح» هي الحالة قبل اكتمال القياس. تقارير الأسواق تحتاج مصدرًا واضحًا ومجمّعًا للبلد، وإذن استخدامه، وحدًا أدنى للعرض. لغة الواجهة تظل حقلًا مستقلًا. |
| **ج٤. أدوات لتقليل وقت التشغيل** | تعليمات سياقية لأول منتج على نمط Viator، وإضافة تعديل السعة أو الإغلاق الجماعي إلى تقويم المواعيد من المرحلة أ بعد معاينة أثر العملية. الخادم يعيد التحقق من القائمة كاملة عند التأكيد ويطبق التغيير كوحدة واحدة. الاختبار يتحقق من رفض أي نطاق يتجاوز صلاحية المورد أو السعة المحجوزة. |

[عروض GetYourGuide](https://supply.getyourguide.support/hc/en-us/articles/13980971027229-How-to-set-up-special-offers) · [تقارير الأداء](https://supply.getyourguide.support/hc/en-us/articles/17600532894493-Understanding-the-Performance-Section) · [Viator](https://operatorresources.viator.com/about-us/) · [تقويم Bókun](https://docs.bokun.io/en/articles/121-how-to-add-availability-to-experiences) · [بوابة Klook](https://www.klook.com/en-AU/blog/how-to-sign-up-klook-partner-guide/)

## ٧. التحقق قبل كل إطلاق

**نتائج محلية تاريخية كما سجلتها الخطة الأصلية** — سجّلت الخطة نجاح ٢٨٢ اختبار Jest في ٩ مجموعات و٣٠ اختبار خلفية على PostgreSQL معزول، إلى جانب TypeScript وESLint للملفات المعدّلة وفحوص PHP وPint. اختبار الخلفية غطّى رحلة أصلها إسباني ونسخها الإنجليزي والإيطالي والرجوع للأصل بعد التعديل. اختبار الواجهة الإيطالية تحقّق من عرض المرشد العربي وتمرير معرّف الخيار وسعره إلى طلب الحجز. الاختبارات استخدمت بدائل اختبارية للترجمة والدفع. تجربة المتصفح عبر المورد والإدارة والمسافر وتجربة مزوّدي الخدمة في بيئة الاختبار تفضلان شرطين للإطلاق. [اختبارات ترجمة الخيارات](../../../backend/tests/Feature/Partner/TourOptionsTest.php) · [اختبارات الحجز](../../../backend/tests/Feature/Booking/BookingOptionsTest.php) · [اختبار واجهة الدفع بالإيطالي](../../../frontend/src/components/booking/__tests__/BookingForm.test.tsx)

| حالة الاختبار | النتيجة المطلوبة | المرحلة |
|---|---|---|
| معالج جديد من غير مسودة محفوظة | يفتح على اختيار اللغة ويطلبها قبل إدخال النص | أ٢ |
| رحلة أصلها إسباني وخيار بمرشد عربي | تظهر الترجمة المتاحة في الصفحة الإيطالية ويصل الخيار المحدد وسعره إلى الدفع. يظهر المصدر الإسباني أثناء تجهيز ترجمة جديدة | أ٢، أ٣، أ٥ |
| مورد يدخل على معرّف منتج أو خيار أو حجز لمورد آخر | الخادم يرفض من غير كشف المحتوى | أ١، أ٣، أ٥، ب |
| تبويبان يعدّلان المسودة أو الإدارة تراجع نسخة قديمة | تعارض واضح، والقرار ينطبق على نسخة الإرسال الصحيحة | أ٢، أ٤ |
| انقطاع الشبكة أو إعادة طلب الدفع على نفس المفتاح | عملية حفظ أو حجز واحدة. مفتاح مستخدم مع طلب مختلف يرجع تعارضًا | أ٢، أ٥ |
| حجزان على آخر مكان، مع خيارين يشتركان في السعة | حجز واحد ينجح، والمخزون المتبقي صحيح | أ٣، أ٥ |
| وقت محلي ملتبس، إغلاق الحجز، أو تغيير السعر قبل التأكيد | لا بيع خارج الموعد أو بالسعر القديم، وتظهر رسالة قابلة للمعالجة | أ٣، أ٥ |
| تعديل اسم الخيار أو وقفه بعد الحجز | الحجز والتذكرة يحتفظان بما تم شراؤه | أ٥، ب١ |
| قفل مبيعات بالتزامن مع إنشاء حجز | الطلب الذي يأتي بعد قفل المبيعات يُرفض. الطلب المحجوز قبل القفل يتبع دورة الدفع المعتادة | ب١ |
| موعد أو سعر معروض في البحث وصفحة الرحلة | الخادم يعيد التحقق وقت الشراء. إسقاطات البحث تتحدث عند النشر والإغلاق وتغيير السعر | أ٤، أ٥ |

**تشغيل الاختبارات أثناء التنفيذ.** من `backend` نبدأ على شبكة Docker اللي فيها خدمة PostgreSQL المعزولة `bookly-test-postgres`. Bootstrap الاختبارات بيفرض الاتصال بالخدمة دي. أمر الاختبارات المركزة هو `php artisan test --compact tests/Feature/Partner tests/Feature/Booking tests/Feature/Search tests/Feature/Payment`. من `frontend` نشغّل `npm run lint` و`npm run typecheck` و`npm test -- --runInBand` و`npm run test:e2e -- tests/e2e/partner`. نضيف اختبار متصفح عابر للواجهات للمورد والإدارة والمسافر، ونشغل `php artisan test tests/Feature/Partner/TourTranslationConcurrencyTest.php` على PostgreSQL المعزولة. قبل إتاحة المرحلة أ، نجرّب الدفع في وضع الاختبار ونراجع نتيجة التأكيد والاسترداد. أوامر التحقق هنا جزء من التنفيذ المقترح.

**طريقة الإطلاق.** في بيئة الاختبار نراجع عدّادات الرحلات والحجوزات ثم نطبّق migrations الخاصة بلغة المصدر والخيارات وترجماتها. نشغّل عامل الطابور المستخدم في نشر ترجمات Gemini ونجرب المسار الفعلي قبل التجربة المحدودة للموردين. لو ظهر خلل في السعر أو السعة بعد تجربة الإطلاق، نوقف الإنشاء أو المبيعات الجديدة حسب المشكلة ونحتفظ بالبيانات اللي اتولدت عشان الحجوزات والدفع يفضلوا قابلين للتتبع. المراحل ب وج تتفعّل على مستوى أدوات اللوحة بعد قبول كل جزء.

## ٨. فحص الدستور — نطاق سياسة لغة المصدر فقط

- **المرجع النافذ** — دستور Bookly نسخة `3.0.0` بتاريخ آخر تعديل `2026-11-10`، بعد اعتماد صاحب المشروع الخيار «ب» في EGM-001 وفق إجراء التعديل. البند النافذ هو قسم «Tour Content Source and Derived Locales» في [الدستور](../../../.specify/memory/constitution.md)، وسِجِل القرار والخيارات [تقرير Goldfish](../../../goldfish_review_report.md)، والمعايير الموثقة والمطابقة في [سجل تعديل المواصفة 019](../../../specs/019-tour-content-data/spec.md).
- **النطاق** — هذا الفحص يقصر على سياسة لغة تأليف المحتوى والترجمات المشتقة والبديل المعروض: اختيار لغة المصدر عند الإنشاء وتثبيتها، التحقق عند الإرسال والاعتماد، ربط التوليد بنسخة المصدر، عدم حجب النشر، بيان لغة العرض، وقيم SEO المطابقة. لا يمتد لبقية قواعد الخطة، ويتعاد تقييم الدستور كاملًا قبل الإطلاق كما في القسم ٧.
- **النتيجة** — صياغة الخطة متوافقة مع سياسة لغة المصدر في v3.0.0. تحقق التنفيذ المحلي يغطي إرسال المورد وزر الاعتماد المخصص. مسار حفظ الحالة من نموذج الإدارة العام يظل مانع إطلاق موثّق في أ٤.
- **أدلة المسارات المراجعة في `a1e878e`** — لغة المصدر قابلة للاختيار من `en` و`es` و`it` وقيمتها تُحفظ على الرحلة ولا تُقبل بعدئذ ([نموذج الرحلة](../../../backend/app/Models/Tour.php) · [قواعد المحتوى](../../../backend/app/Domains/Partner/Requests/TourContentRules.php))، إرسال المورد وزر الاعتماد المخصص يتحققان من عنوان ووصف المصدر ([خدمة الرحلات](../../../backend/app/Domains/Partner/Services/TourService.php) · [الاعتماد](../../../backend/app/Domains/Admin/Actions/ApproveTourAction.php))، التوليد مرتبط برمز نسخة المصدر ولا يكتب نتيجة أقدم ([مهمة التوليد](../../../backend/app/Domains/Partner/Jobs/GenerateTourTranslationJob.php))، والعرض العام يحلل لغتي المحتوى والبرنامج مع الاستناد للمصدر وبيان اللغة الفعلية ([تفاصيل الرحلة العامة](../../../backend/app/Domains/Search/Actions/GetTourDetailAction.php)). الواجهة بتطلب اختيار لغة المصدر. أي طلب إنشاء مباشر يغفل `source_locale` يستخدم `en` للتوافق، والبيانات الأقدم تستخدم نفس القيمة الافتراضية. [توافق طلب الإنشاء](../../../backend/app/Domains/Partner/Services/TourService.php#L99-L105) · [migration لغة المصدر](../../../backend/database/migrations/2026_11_10_000001_add_source_locale_to_tours_table.php)
- **خط الأساس والنسخة العاملة** — في `a1e878e` يبدأ المعالج من التفاصيل. تعديل محلي سابق يفتح خطوة اللغة أولًا، وله اختبار واجهة في النسخة العاملة. ده دليل محلي منفصل عن الكوميت وعن قبول المتصفح والإطلاق.
- **القبول المتبقي** — تجربة متصفح من الإنشاء للمراجعة والنشر، والتحقق من عامل Gemini ولغة العرض لكل مصدر في بيئة الاختبار، وإعادة فحص الدستور كاملًا قبل الإطلاق.

- **قرار EGM-003 بتاريخ 2026-11-14 — نطاق حوكمة النسخ** — المرجع النافذ هو قرار صاحب المشروع الموثَّق في [التصميم الفني v3](../../designs/supplier-portal-egm003-governance-v3.md) مع [ملف التنفيذ ومانيفست الاختبارات](../../designs/supplier-portal-egm003-execution-plan.md): ملكية المورد للمحتوى القانوني، وطلبات تعديل إدارية بسبب إلزامي وحقول محددة من قائمة مسموحات، وعدم تحرير مشتقات Gemini يدويًا أبدًا، وإنشاء نسخة مراجعة مستقلة لتعديل المحتوى المنشور مع بقاء النسخة العامة المعتمدة كما هي، والاستثناء الإداري عبر إجراء نطاق مخصّص ومصرّح به ومسجَّل فقط دون نموذج Filament العام. الدلالات المختارة: المراجعة العادية إلزامية وهي اختيار تنفيذي ضمن السياسة المعتمدة، ولا مسار نشر طارئ، وإجراء التصحيح لا يعتمد ولا ينشر، وحارس الاعتماد EGM-002 يبقى المرجع. سياسة لغة المصدر لا تتغير. الحالة: قرار سياساتي فقط، والتصميم لم يُنفَّذ بعد، وEGM-003 ما زال مفتوحًا إلى أن تتم مراجعة Goldfish المستقلة والتنفيذ.
- **تفاصيل التنفيذ المعتمدة في v3** — لا توجد آلية `GUC` ولا triggers على مستوى قاعدة البيانات، والرفض يتم في حدود Laravel المصادَقة والإجراءات والنطاقات؛ المقارنة تتم بمعرّف النسخة المعتمدة وحالة النشر الحالية، وكل نشر أو إعادة نشر ينشئ معرّفًا معتمدًا جديدًا، ولا يوجد epoch نشر منفصل؛ استبدال النسخة المرشحة ينشئ صفًا جديدًا غير قابل للتعديل ويعلّم القديم مستبدلًا؛ هوية المشتقات هي epoch التوليد مع hash المصدر فقط؛ خطافات الكاش الحالية محفوظة كلها بما فيها خطاف الصفحة الرئيسية مع إبطال المفتاح القديم والمفتاح المُصدَّر بالإصدار؛ التصنيف والرابط (slug) حقلا عرض مُراجَعان مثل بقية حقول العرض؛ وتفعيل واحد متماسك (cutover) مع خروج العمال القدامى وإنزال العمال الجدد بدون عمل للمهام القديمة ثم التسوية، والرجوع المدعوم إلى نسخة متوافقة تحتفظ بالحراسة فقط.

</details>
