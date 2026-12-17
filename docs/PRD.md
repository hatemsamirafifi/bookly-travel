# Bookly Travel — Product Requirements Document (PRD)

> **Version**: 3.2.0
> **Date**: 2026-11-29
> **Author**: Product & Engineering  
> **Status**: Owner-directed scope revision; historical delivery baseline retained. Formal adoption, active-spec reconciliation and implementation remain pending.
> **Governing Constitution**: [Bookly Constitution v4.1.0](../.specify/memory/constitution.md)
> **Supplier Roadmap**: [Master Roadmap v1.4.0](bookly-supplier-ecosystem-master-roadmap.md)
> **Repository**: [bookly-travel](https://github.com/hatemsamirafifi/bookly-travel)

---

## Table of Contents

1. [Product Overview](#1-product-overview)
2. [Vision & Objectives](#2-vision--objectives)
3. [Target Users & Personas](#3-target-users--personas)
4. [Product Scope — Phase 1 Delivered MVP (historical baseline)](#4-product-scope--phase-1-delivered-mvp-historical-baseline)
5. [Functional Requirements](#5-functional-requirements)
6. [Non-Functional Requirements](#6-non-functional-requirements)
7. [System Architecture](#7-system-architecture)
8. [Data Model Overview & Schema](#8-data-model-overview--schema)
9. [API Design](#9-api-design)
10. [User Flows](#10-user-flows)
11. [Frontend Architecture & Design System](#11-frontend-architecture--design-system)
12. [Internationalization (i18n)](#12-internationalization-i18n)
13. [SEO & Content Marketing Strategy](#13-seo--content-marketing-strategy)
14. [Payment & Financial Requirements](#14-payment--financial-requirements)
15. [Security & Compliance](#15-security--compliance)
16. [Testing Strategy](#16-testing-strategy)
17. [Deployment & Infrastructure](#17-deployment--infrastructure)
18. [Feature Status & Roadmap](#18-feature-status--roadmap)
19. [Out of Scope (Phase 1 vs Phase 2 vs Future)](#19-out-of-scope-phase-1-vs-phase-2-vs-future)
20. [Risk Register](#20-risk-register)
21. [Success Metrics](#21-success-metrics)
22. [Glossary](#22-glossary)

---

## 1. Product Overview

> **Scope transition:** This revision defines the target product, not the current deployed code. Sections 2, 4, 8, 9, 11 and 18 retain historical baseline information where labeled. The original PRD v2.2.0 and Constitution v2.1.0 remain historical references; the intervening repository Constitution v3.0.0 source-locale amendment is preserved. Repository main and key code were inspected on 2026-11-29 at `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`; PR-head CI succeeded but runtime, environment and current release acceptance have not been verified. A0 must reconcile actual state before implementation.

**Bookly** is a multi-partner OTA marketplace exclusively for private tours and experiences, connecting travelers with verified tour operators across European destinations. Every booking is exclusive to one customer party; independent bookings are never combined into shared tours. The platform delivers instant-confirmation bookings, transparent pricing, and multilingual localization for travelers, while providing tour operators with self-service listing, pricing, and availability management, and giving platform administrators full operational governance, content moderation, and financial auditability.

### Product Type

B2C marketplace with B2B partner management and content marketing (Travel Insights blog).

### Scope and responsibility boundary

Suppliers determine and update prices, schedules, availability and participant bounds, and independently execute tours. Bookly markets tours, validates supplier-declared availability, confirms bookings, processes payments, facilitates communication, manages commercial governance and reconciles earnings. No resource allocation, fleet, guide/driver scheduling, shared seats or pickup, public group tours, operational manifests, ticket issuance/QR/redemption, check-in or attendance tracking. Sponsored listings and sponsored commissions are deferred; organic ranking cannot depend on commission or payout method. Multi-participant private parties and ordinary booking exports remain supported.

### Core Value Proposition

- **For Travelers**: A seamless, multilingual discovery-to-booking experience with instant confirmation, guest checkout, wishlist curation, and ordinary booking confirmation and secure reservation access.
- **For Partners**: A self-service portal to onboard, create and price tour listings, manage recurring availability rules, track bookings and revenue, and respond to traveler reviews.
- **For Admins**: Full-stack moderation, partner vetting, tour approval, financial oversight, static content management, and immutable audit capabilities via a dedicated Filament dashboard.
- **For Marketing & Editorial**: An editorial CMS for localized Travel Insights articles, author profiles, related tour cross-linking, scheduled publishing, and search engine optimization.

---

## 2. Vision & Objectives

### Vision

Become a leading private tours marketplace in Europe by delivering a premium booking experience in multiple languages with instant confirmation, transparent financial operations, and high-quality curated travel insights.

### Phase 1 Objectives & Achievements (historical baseline)

| Objective | Target | Status |
|-----------|--------|--------|
| Multi-language booking platform | Full EN, ES, IT support across all traveler surfaces | ✅ Delivered |
| End-to-end booking & payments | Stripe Payment Intents with immutable financial ledger | ✅ Delivered |
| Search & discovery engine | Full-text Meilisearch integration with filters, sort, and localized URLs | ✅ Delivered |
| Partner self-service & onboarding | Self-registration, admin invites, tour wizard, pricing, availability | ✅ Delivered |
| Platform moderation & governance | Laravel Filament admin dashboard with audit logging & role permissions | ✅ Delivered |
| Transactional communications | Asynchronous queued multilingual emails, legacy PDF vouchers with QR verification | ✅ Historically delivered; voucher/QR retirement planned |
| Editorial content marketing | Travel Insights blog with JSONB localization, author profiles, related tours | ✅ Delivered |
| Public SEO performance | Lighthouse Performance ≥ 90 on public pages with dynamic sitemaps & JSON-LD | ✅ Delivered |

---

## 3. Target Users & Personas

### 3.1 Traveler (Public User)

| Attribute | Detail |
|-----------|--------|
| **Who** | Individual travelers and their invited private parties looking for exclusive experiences in European destinations |
| **Goals** | Find tours by destination/category/date, compare options, book with instant confirmation, access booking confirmation |
| **Behavior** | Browses anonymously; uses guest checkout or creates/authenticates an account; manages bookings and wishlists |
| **Languages** | English (`en`), Spanish (`es`), Italian (`it`) |
| **Devices** | Mobile-first responsive web; desktop and tablet fully supported |

### 3.2 Partner (Tour Operator)

| Attribute | Detail |
|-----------|--------|
| **Who** | Local tour operators, guides, and experience providers |
| **Goals** | List tours, configure pricing tiers and availability schedules, manage bookings, track revenue, respond to reviews |
| **Behavior** | Registers publicly or via admin invite; awaits admin review; operates via `/partner` dashboard |
| **Constraints** | One account per partner organization in Phase 1 (multi-staff scheduled for Phase 2) |

### 3.3 Admin (Platform Operator)

| Attribute | Detail |
|-----------|--------|
| **Who** | Bookly platform administrators, operations, and compliance personnel |
| **Goals** | Approve/reject partners and tours, moderate reviews, oversee booking audits, manage site settings and static content |
| **Behavior** | Uses the Laravel Filament admin dashboard (`/admin`) for all operations |

### 3.4 Content Editor / Marketing

| Attribute | Detail |
|-----------|--------|
| **Who** | Internal marketing team and travel content writers |
| **Goals** | Author localized travel guides, assign authors/categories, link relevant tours, preview drafts, schedule publications |
| **Behavior** | Creates and manages blog posts via the Filament CMS |

---

## 4. Product Scope — Phase 1 Delivered MVP (historical baseline)

Phase 1 delivers the complete marketplace MVP across **16 feature specifications** (`specs/001` through `specs/016`):

| Area | Specifications | Key Capabilities Delivered |
|------|---------------|----------------------------|
| **Authentication & Security** | `001`, `003`, `004`, `005` | Traveler registration, email verification, Sanctum bearer tokens, brute-force protection (lockout after 5 failed attempts in 15 min), rate limiting, guest identity capture, guest-to-account conversion |
| **Foundation & Public Frontend** | `002`, `010` | Three-surface architecture, Next.js 16 App Router, Tailwind CSS 4 design system, `next-intl` multi-language routing, accessible UI primitives |
| **Search & Discovery** | `006` | Full-text search (Laravel Scout + Meilisearch), filters (destination, category, price, duration, date), sort orders, category/destination landing pages, dynamic sitemap |
| **Booking & Checkout** | `007` | 4-step checkout (Select → Details → Payment → Confirmation), row-level locking overbooking protection, guest & authenticated flows, 8-character booking references, cancellation |
| **Payments & Ledger** | `008` | Stripe Payment Intents, Stripe Elements, append-only immutable financial ledger (`financial_ledger_entries`), webhook deduplication (`stripe_webhook_events`), refund tracking |
| **Reviews & Ratings** | `009` | Post-trip 1–5 star reviews with comments, 48-hour traveler edit window, partner response capability, admin hide/reinstate moderation, aggregate rating recalculation |
| **Traveler Account** | `011` | Booking history and detail views, legacy voucher downloads (retirement planned), wishlist toggle and management, profile and password management, session token revocation |
| **Partner Dashboard & Catalog** | `012` | Multi-step tour wizard, media management (Cloudflare R2 presigned uploads), pricing tiers, recurring availability rules & blackout exceptions, booking updates, analytics |
| **Admin Moderation & Governance** | `013` | Filament 3 admin panel, partner approvals, tour review workflows, review moderation, static page management, global settings, immutable governance audit logs |
| **Notifications & Vouchers** | `014` | Queued multi-language transactional emails, legacy PDF vouchers with QR codes, unauthenticated public verification page (`/v/{reference}`); retirement planned |
| **Partner Onboarding** | `015` | Public partner self-registration, admin-initiated invitation tokens with auto-approval, partner profile lifecycle (`pending`, `approved`, `rejected`, `suspended`), re-submission workflow |
| **Editorial Blog & Insights** | `016` | Travel Insights blog, JSONB multi-language content, author profiles, category tagging, related tour cross-linking, cryptographically bound preview tokens, scheduled publishing |

### Key Design Decisions (target changes explicitly identified)

| Decision | Resolution | Detail |
|----------|------------|--------|
| **Admin Surface** | Laravel Filament 3 | Server-rendered admin control panel for rapid back-office governance |
| **Public & Partner Surfaces** | Next.js 16 App Router | API-first architecture consuming Laravel REST API |
| **Guest Checkout** | Enabled | No account required to book; automatic account conversion offered post-booking |
| **Partner Structure** | One Account per Partner | 1:1 user-to-partner mapping in Phase 1 (multi-staff scheduled for Phase 2) |
| **Financial Ledger** | Append-Only Immutability | No `UPDATE` or `DELETE` on financial records; corrections logged as new ledger entries |
| **Booking Confirmation** | Email and secure booking details | Replaces legacy PDF/QR and public verification; retire via approved compatibility plan (A6) |
| **Blog Localization** | JSONB Storage | Multi-language blog content and author bios stored in JSONB columns with English fallback |
| **Search Engine** | Meilisearch via Laravel Scout | Real-time indexing for tour catalog with localized full-text querying |
| **Notification Channels** | Email Only (Phase 1) | Multi-language queued transactional emails via Redis; SMS/Push scheduled for Phase 2 |

---

## 5. Functional Requirements

The following requirements define the target; historical requirement IDs remain traceable and superseded requirements must be reconciled in affected specs, not erased from historical evidence. New FR IDs are requirement groups, not Spec Kit numbers.

### FR-001: Traveler Authentication

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-001.1 | Travelers can register with email and password | Critical |
| FR-001.2 | Email verification is required after registration | Critical |
| FR-001.3 | Travelers can sign in with email/password and receive a Sanctum token | Critical |
| FR-001.4 | Travelers can sign out (token revocation) | Critical |
| FR-001.5 | Guest checkout captures email + name at booking time | Critical |
| FR-001.6 | Post-booking, guest is offered automatic account creation | High |
| FR-001.7 | If guest email matches an existing account, booking is linked to that account | High |
| FR-001.8 | Password reset flow via email | High |
| FR-001.9 | Account lockout after 5 failed login attempts within 15 minutes | Critical |
| FR-001.10 | Rate limiting: 10 auth requests per minute per IP | Critical |

### FR-002: Search & Discovery

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-002.1 | Homepage displays featured tours, categories, and destinations | Critical |
| FR-002.2 | Full-text search across tour title, description, and location | Critical |
| FR-002.3 | Filter by: destination, category, price range, duration, date, language | Critical |
| FR-002.4 | Sort by: relevance, price (asc/desc), rating, newest | High |
| FR-002.5 | Paginated results (20 per page default) | High |
| FR-002.6 | Tour listing cards show: title, cover image, price, rating, location, duration | Critical |
| FR-002.7 | Only published tours with valid pricing and availability appear in results | Critical |
| FR-002.8 | Localized URLs: `/en/tours/...`, `/es/tours/...`, `/it/tours/...` | Critical |
| FR-002.9 | Category landing pages with filtered tour listings | High |
| FR-002.10 | Destination landing pages with filtered tour listings | High |
| FR-002.11 | Empty states displayed when no results match | Medium |
| FR-002.12 | Unpublished or unavailable tours return 404 if accessed directly | High |

### FR-003: Tour Detail

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-003.1 | Tour detail page shows full information in the visitor's locale | Critical |
| FR-003.2 | Image gallery with cover image | Critical |
| FR-003.3 | Pricing display (per person) | Critical |
| FR-003.4 | Availability calendar showing bookable dates | Critical |
| FR-003.5 | Booking CTA ("Book Now") leading to checkout | Critical |
| FR-003.6 | Reviews section with aggregate rating and individual reviews | High |
| FR-003.7 | Tour details: duration, location, meeting point, inclusions, exclusions, highlights, private-party participant bounds | Critical |
| FR-003.8 | Related tours / category suggestions | Medium |

### FR-004: Booking & Checkout

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-004.1 | Multi-step checkout: Select → Details → Payment → Confirmation | Critical |
| FR-004.2 | Guest checkout without account creation | Critical |
| FR-004.3 | Authenticated checkout with pre-filled traveler info | High |
| FR-004.4 | Collect: name, email, phone, participant count, special requests | Critical |
| FR-004.5 | Booking lifecycle: `created → pending_payment → confirmed → completed` with branches to `cancelled`, `expired`, `refunded` | Critical |
| FR-004.6 | Idempotent booking creation via client-generated idempotency key | Critical |
| FR-004.7 | Supplier-declared private reservation availability validated at booking time with atomic row-level locking; no seat or resource pools | Critical |
| FR-004.8 | Booking reference/confirmation code generated (8-char alphanumeric) | High |
| FR-004.9 | Financial snapshot (price, currency) locked at booking time | Critical |
| FR-004.10 | Confirmation page with booking summary and account creation offer | High |
| FR-004.11 | Traveler can cancel confirmed bookings before tour date | High |
| FR-004.12 | Auto-completion via scheduled job after tour date passes | High |
| FR-004.13 | 15-minute payment window (verify actual baseline); expiry releases one held unit idempotently without reopening supplier-closed sales | High |

### FR-005: Payment Processing

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-005.1 | Stripe Payment Intents API for payment creation | Critical |
| FR-005.2 | Stripe Elements for client-side card input (PCI-compliant) | Critical |
| FR-005.3 | Two-step orchestration: reserve availability → confirm payment | Critical |
| FR-005.4 | Webhook handling for: `payment_intent.succeeded`, `payment_intent.payment_failed`, `charge.refunded` | Critical |
| FR-005.5 | Immutable financial ledger (append-only, no edits, no deletes) | Critical |
| FR-005.6 | Ledger entries record: amount, currency, type, booking reference, Stripe references, status, timestamp | Critical |
| FR-005.7 | Automatic refund on eligible cancellation | High |
| FR-005.8 | Webhook event deduplication (idempotent processing) | Critical |
| FR-005.9 | Failed payment handling with user-facing error messages | High |

### FR-006: Reviews & Ratings

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-006.1 | Review submission for completed bookings only | Critical |
| FR-006.2 | 1–5 star rating scale | Critical |
| FR-006.3 | Text comment (10–2000 characters) | High |
| FR-006.4 | One review per booking per traveler | Critical |
| FR-006.5 | Reviews displayed on tour detail page with average rating | High |
| FR-006.6 | Review editing within 48-hour window after submission | Medium |
| FR-006.7 | "Edited" indicator on modified reviews | Medium |
| FR-006.8 | Admin can hide/reinstate reviews | High |
| FR-006.9 | Aggregate rating and review count on tour listing cards | High |
| FR-006.10 | Review eligibility window: 30 days after booking completion | Medium |

### FR-007: Traveler Account

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-007.1 | Dashboard with upcoming and past bookings overview | High |
| FR-007.2 | Booking list filterable by status (confirmed, completed, cancelled, refunded) | High |
| FR-007.3 | Booking detail with confirmation, cancel action and review action; no ticket or voucher download in target | High |
| FR-007.4 | Profile management: name, email, phone, password change | High |
| FR-007.5 | Language preference setting (EN, ES, IT) | Medium |
| FR-007.6 | Wishlist: save/unsave tours, wishlist page with pagination | Medium |
| FR-007.7 | My Reviews page with pagination and edit links | Medium |
| FR-007.8 | Auth guard: unauthenticated users redirected to login with return URL | Critical |

### FR-008: Partner Dashboard & Tour Management

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-008.1 | Dedicated partner dashboard (`/partner`) with business metrics, bookings summary, and analytics | Critical |
| FR-008.2 | Tour authoring wizard: Basic Info, Media, Pricing Tiers, Availability Rules, and SEO metadata | Critical |
| FR-008.3 | In-progress tour draft persistence with ability to resume editing | High |
| FR-008.4 | Tour media upload with presigned Cloudflare R2 URLs, drag-and-drop ordering, and cover designation | High |
| FR-008.5 | Tour status lifecycle: `draft → pending_review → published` (with `rejected`, `archived` branches) | Critical |
| FR-008.6 | Pricing tier CRUD supporting per-tier pricing, currency (EUR/USD/GBP), and participant limits | Critical |
| FR-008.7 | Availability rule configuration (daily, weekly, specific days) with start/end times, timezones, cutoff and supplier-declared private reservation availability | Critical |
| FR-008.8 | Availability exceptions (blackout dates, open/close overrides and custom price overrides; no shared seat inventory) | High |
| FR-008.9 | Partner booking list with status updates (`completed`), details, and cancellation requests | Critical |
| FR-008.10 | Partner public responses to traveler reviews | High |
| FR-008.11 | In-app notification center for partner alerts (booking created, tour review outcome, status changes) | High |

### FR-009: Admin Moderation & Governance

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-009.1 | Dedicated Laravel Filament 3 admin control panel with role/permission access control | Critical |
| FR-009.2 | Partner application vetting queue: approve, reject (with mandatory reason), suspend, reinstate | Critical |
| FR-009.3 | Tour listing moderation: approve for publishing, reject with feedback, unpublish | Critical |
| FR-009.4 | Read-only booking audit trail inspection across all platform transactions | High |
| FR-009.5 | Review moderation queue: hide inappropriate reviews, reinstate flagged reviews | High |
| FR-009.6 | Immutable governance audit logging (`governance_audit_logs`) tracking actor, target, before/after state | Critical |
| FR-009.7 | Static CMS page editing (Terms of Service, Privacy Policy) and system settings management | Medium |

### FR-010: Transactional Notifications & Booking Confirmation

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-010.1 | Queued multilingual transactional emails (booking confirmed, cancelled, partner alert, partner approved) | Critical |
| FR-010.2 | Asynchronous email dispatch via Redis queue with 3-attempt exponential backoff | Critical |
| FR-010.3 | Admin alerting via logs/Slack on exhausted notification delivery failures | High |
| FR-010.4 | Email and secure booking details show reference, product/option snapshot, date/time/timezone, participants, meeting/pickup, amount/currency/payment status, cancellation terms and support route | Critical |
| FR-010.5 | Retire historical QR/barcode ticket issuance; no ticket, redemption or attendance credential in target (supersedes legacy requirement) | Critical |
| FR-010.6 | Retire legacy public voucher verification via approved compatibility plan; reference alone cannot authorize booking access | Critical |
| FR-010.7 | Secure booking confirmation access for authenticated travelers and verified guests; payment receipts/invoices remain separate | High |

### FR-011: Partner Onboarding & Lifecycle Management

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-011.1 | Public partner self-registration (`/auth/partner-register`) capturing company info, registration number, credentials | Critical |
| FR-011.2 | Admin-initiated partner invitations via signed single-use invitation tokens (`/partner-invite/{token}`) | High |
| FR-011.3 | Invited partners completing registration are automatically set to `approved` status | High |
| FR-011.4 | Partner lifecycle governance: `pending → approved` (with `rejected` and `suspended` branches) | Critical |
| FR-011.5 | Rejected partners can view rejection reason and resubmit updated profiles for admin re-evaluation | High |
| FR-011.6 | Strict capability gating: non-approved partners are blocked from creating, submitting, or publishing tours | Critical |
| FR-011.7 | Partner suspension hides all published tours from public search immediately | Critical |

### FR-012: Editorial Blog & Travel Insights

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-012.1 | Public Travel Insights blog listing with pagination, category filter tabs, and estimated reading times | Critical |
| FR-012.2 | Localized article detail pages with cover media, rich HTML body, author byline, and published date | Critical |
| FR-012.3 | JSONB multilingual storage for titles, bodies, summaries, and SEO metadata with English fallback | Critical |
| FR-012.4 | Cross-linking up to 6 published related tours on article pages with live pricing cards | High |
| FR-012.5 | Filament CMS editorial interface for creating, editing, and categorizing blog posts | Critical |
| FR-012.6 | Cryptographically signed preview tokens allowing secure review of unpublished drafts | High |
| FR-012.7 | Scheduled post publishing via background worker job at `scheduled_at` timestamp | High |
| FR-012.8 | Automated XML sitemap integration and `BlogPosting` + `BreadcrumbList` JSON-LD structured data | High |

### FR-013: Full-Product UI Redesign

| ID | Requirement | Priority |
|----|-------------|----------|
| FR-013.1 | Redesign all public, auth, traveler, checkout, partner, Filament admin, legal, blog, error, and booking-confirmation web surfaces (legacy verification surface retirement coordinated through A6) using one semantic Bookly design system | Critical |
| FR-013.2 | Use Tripadvisor only as an information-architecture and interaction reference; do not copy trademarks, source code, proprietary wording, imagery, or advertising surfaces | Critical |
| FR-013.3 | Rebuild tour detail around a responsive gallery, trust summary, structured content sections, sticky section navigation, and desktop/mobile booking CTAs | Critical |
| FR-013.4 | Add the structured itinerary, complete gallery, operator summary, difficulty, and related-tour API fields required by the redesigned tour experience | Critical |
| FR-013.5 | Preserve existing authentication, authorization, booking, payment, review-integrity, publishing, URL, canonical, and locale-prefix behavior | Critical |
| FR-013.6 | Deliver complete English, Spanish, and Italian UI copy with no new hardcoded customer-facing strings | High |
| FR-013.7 | Meet WCAG 2.1 AA and verify primary journeys at 390px, 768px, 1024px, and 1440px | Critical |
| FR-013.8 | Retain Bookly navy `#0A2540` and gold `#FFB800` as brand anchors through semantic tokens; reserve green for trust and success states | High |

---

### FR-014: Private Reservation Integrity (A)

| ID | Requirement | Priority |
|---|---|---|
| FR-014.1 | Every option is private; separate customer bookings cannot share an experience. Support private-party participant bounds and EGM-005 D5 contiguous participant-count tiered per-person pricing; no fixed group or flat-party pricing absent explicit amendment | Critical |
| FR-014.2 | Supplier opens/closes option/date/time slots and bulk date ranges. Default one exclusive reservation per slot; numeric parallel reservation control only after owner-approved specification, never seat or resource counts | Critical |
| FR-014.3 | Validate approval, publication, option eligibility, cutoff, participant count, availability and authoritative price before atomic hold. Confirmation consumes no additional unit; late payments reconcile safely | Critical |
| FR-014.4 | Manual sales closure is independent of computed availability; existing confirmations remain valid; expiry/cancellation cannot override manual closure | Critical |
| FR-014.5 | Stable departure identifiers, UTC instants, IANA timezones, DST validation, recurring schedules and immutable commercial snapshots; no shared capacity pools | Critical |
| FR-014.6 | Server-backed wizard resume, versioned reviews, changes requested and correct-version approval; new options reviewed as required | High |

**FR-014 acceptance clarification (v3.2.0):** retain EGM-005 D1/D2/D3/D5/D6 and EGM-001–004. The merged D4 participant-sum inventory and legacy option/day fallback are incompatible with FR-014.1–4 and must be corrected before Gate A. Existing participant-count price tiers are not shared-tour pricing. Keep confirmed booking snapshots unchanged. The target is documented in the [alignment plan](private-marketplace-alignment-plan.md); no migration or deployment is authorized by this PRD.

### FR-015: Supplier Booking Experience & Governance (B/E)

| ID | Requirement | Priority |
|---|---|---|
| FR-015.1 | Action center with actual upcoming bookings, product/availability warnings, account and payment issues, unread messages and actionable links | High |
| FR-015.2 | Booking search/filter/detail, audit timeline, resend confirmation and role-scoped reads of immutable purchased meeting/pickup information (B3 owner revision, December 7, 2026) | High |
| FR-015.3 | Authenticated traveler and supplier booking messaging, bounded inbox and unread state, durable notifications, abuse reporting and restricted audited review. [B4 owner revision](../specs/012-partner-dashboard/phase-b4/spec.md) | High |
| FR-015.4 | Quality issues and admin corrective actions/sales suspension; preserve access to existing reservations | High |
| FR-015.5 | Spec 031: team invitations, role permissions, revocation, tenant isolation and restricted accountant access; compliance documents and expiry tracking; no staff scheduling | High |
| FR-015.6 | Booking support and commercial reliability metrics with documented denominators; no attendance/no-show tracking of travelers | Medium |

### FR-016: Commercial Growth & Analytics (C)

| ID | Requirement | Priority |
|---|---|---|
| FR-016.1 | Special offers and flash sales with eligible options, purchase window, departure dates, discount, activation/pause/expiry and preview | High |
| FR-016.2 | Seasonal, weekend, holiday and date-specific pricing; early-bird and last-minute rules based on lead time and sales cutoff | High |
| FR-016.3 | Promotional codes with scope, validity and atomic usage limits, including safe release/retry | High |
| FR-016.4 | Single server quote engine, versioned rule snapshots, deterministic priority, explicit rounding/currency, price-drift consent and truthful reference prices | Critical |
| FR-016.5 | Spec 034: measured organic funnel, booking window, sales/refunds, product comparisons and governed commercial exports by currency; unknown metrics remain unavailable | High |
| FR-016.6 | No sponsored listings, paid rank boosts, sponsored commission, advertising campaigns or ad-specific infrastructure in A–H | Critical |

Proposed pricing default for specification review: one dated/seasonal base override then at most one eligible promotion; reject ambiguous overlaps. No stacking unless separately approved. Define boundary timestamps, discount funding and refund basis before activation.

### FR-017: Advanced Booking Management (D)

| ID | Requirement | Priority |
|---|---|---|
| FR-017.1 | Booking amendments/rescheduling with availability recheck, quote, consent, atomic transfer and audit trail | High |
| FR-017.2 | Spec 029: cancellation policies, full/partial refunds, bulk disruptions with preview, deduplication and provider reconciliation | High |
| FR-017.3 | Necessary booking/participant questions and related extras; minimum data collection, permissions, pricing and refund snapshots | Medium |
| FR-017.4 | Spec 033: opt-in transactional SMS/push, and approved WhatsApp reminders where supported; no unapproved contact disclosure | Medium |

### FR-018: Finance & Settlement (F)

| ID | Requirement | Priority |
|---|---|---|
| FR-018.1 | Extend Spec 028: per-booking gross, discounts, commission, refunds, taxes/adjustments where applicable, net earnings and settlement balances, backed by append-only audit records | Critical |
| FR-018.2 | Admin-defined default, supplier-specific, product-specific, effective-dated temporary and performance-based commission tiers; basis points, prospective changes, rule snapshots and audit | High |
| FR-018.3 | Distinguish charge, earnings obligation, transfer and actual payout; Stripe reconciliation, payout failures, holds/releases and disputes where supported | Critical |
| FR-018.4 | Monthly settlement statements, transaction detail, PDF/CSV/Excel exports, balances and document corrections from reconciled records | High |
| FR-018.5 | Self-billing invoices only after jurisdiction, agreement, tax/e-invoicing and legal approval; no mislabeling statements as tax invoices | High / gated |
| FR-018.6 | Plan local bank transfers, eligible SEPA, SWIFT/IBAN international wire and eligible InstaPay alongside Stripe Connect; alternative routes disabled until provider/legal/finance/architecture approval | High / gated |
| FR-018.7 | Configurable payout schedules subject to provider, balance, clearing, refund/hold and contract constraints; manual external settlement recording with evidence, dual approval and independent verification | High / gated |
| FR-018.8 | Prevent cross-method duplicate payouts including destination charges already transferred; idempotent retries, audited corrections, restricted sensitive bank/tax data and explicit FX policy if approved | Critical |

Proposed commission precedence for specification review: product override > supplier override > qualifying performance tier > platform default. Temporary rules are effective-dated within scope. Reject ambiguous ties; no fixed default rate is approved here. Define taxes, fees, discounts and partial refund treatment before activation. Stripe remains the approved traveler payment gateway.

### FR-019: Bookly Intelligence & Deferred Connectivity (G/H)

| ID | Requirement | Priority |
|---|---|---|
| FR-019.1 | Human-reviewed AI tour drafts, itinerary, translation review, image guidance, transparent product health, message drafts, review analysis, business and pricing insights | Planned / gated |
| FR-019.2 | OCTO reseller/provider connectivity for exclusive private products; retained as future backlog only, no implementation or speculative infrastructure before separate owner approval | Deferred |
| FR-019.3 | Supplier-facing external API, webhooks and affiliate/B2B distribution remain independent future proposals; OCTO-dependent work deferred; preserve existing internal APIs/webhooks | Future |
| FR-019.4 | Bookly funds bounded basic supplier AI access and owns backend-only Gemini credentials; no supplier key or account required; paid AI plans, credits and BYOK deferred | High / G |
| FR-019.5 | Configurable provider gateway and Flash-Lite/Flash/Pro-class routing; paid production tier; other providers separately approved; preserve revision-bound translation workflow | High / G |
| FR-019.6 | Authorized Laravel tools supply scoped catalog, booking/sales aggregates, reviews, supplier inputs and approved knowledge base; Laravel calculates metrics; external search off by default | Critical / G |
| FR-019.7 | Filament controls global/per-supplier access, model selection, feature flags, daily/monthly quotas, token limits, cost tracking and hard spending caps; reserve budget atomically before calls and reconcile actual usage | Critical / G |
| FR-019.8 | Minimize provider inputs, no unnecessary PII/secrets or direct DB access; tenant isolation, retention, prompt-injection and output validation; no autonomous writes; human review before applying suggestions | Critical / G |
| FR-019.9 | Supplier chat and contextual actions in wizard/content, pricing/offers, reviews/messages, dashboard and performance; truthful unavailable-data states and safe provider failure fallback | High / G |

---

## 6. Non-Functional Requirements

### Performance

| Requirement | Target |
|-------------|--------|
| Lighthouse Performance score (public pages) | ≥ 90 |
| Lighthouse Accessibility score (public pages) | ≥ 95 |
| First Contentful Paint | < 1.5s |
| Time to Interactive | < 3.5s |
| API response time (95th percentile) | < 500ms |
| Search query response time | < 200ms |

### Scalability

| Requirement | Detail |
|-------------|--------|
| Concurrent users | Support 1,000+ concurrent users |
| Database | PostgreSQL with connection pooling (PgBouncer) |
| Caching | Redis for application caching and queue processing |
| Search | Meilisearch for fast full-text search |

### Availability

| Requirement | Target |
|-------------|--------|
| Uptime SLA | 99.9% |
| Planned maintenance windows | Off-peak hours with advance notice |
| Database backups | Automated daily backups |

### Reliability

| Requirement | Detail |
|-------------|--------|
| Queue retry | 3 attempts with exponential backoff (10s, 60s, 300s) |
| Webhook idempotency | Deduplication by event ID |
| Financial consistency | Immutable ledger, no data loss |
| Booking integrity | Atomic private reservation-unit holds prevent overbooking; verify against PostgreSQL concurrency |

---

## 7. System Architecture

### Three-Surface Architecture

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                          CLOUDFLARE CDN / EDGE                              │
│              (SSL Termination · Edge Caching · DDoS Protection)             │
└───────────────────────┬─────────────────────────────┬───────────────────────┘
                        │                             │
        ┌───────────────▼───────────────┐ ┌───────────▼───────────┐
        │   Next.js 16 (SSR / CSR)      │ │    Laravel Filament 3 │
        │ ┌───────────────────────────┐ │ │   (Admin Dashboard)   │
        │ │ Public Surface (SSR/SSG)  │ │ │   Server-Rendered     │
        │ │ Tours, Blog, Booking, SEO │ │ └───────────┬───────────┘
        │ ├───────────────────────────┤ │             │
        │ │ Traveler Area (CSR)       │ │             │
        │ │ Account, Bookings, Favs   │ │             │
        │ ├───────────────────────────┤ │             │
        │ │ Partner Portal (CSR)      │ │             │
        │ │ Tours, Pricing, Analytics │ │             │
        │ └─────────────┬─────────────┘ │             │
        └───────────────┼───────────────┘             │
                        │                             │
        ┌───────────────▼─────────────────────────────▼───────────┐
        │                 LARAVEL 11 API BACKEND                  │
        │ ┌─────────────────────────────────────────────────────┐ │
        │ │ REST API Endpoints: /api/public, /api/partner, ...  │ │
        │ ├─────────────────────────────────────────────────────┤ │
        │ │ Domain Services:                                    │ │
        │ │ Auth · Search · Booking · Payment · Reviews · Tour  │ │
        │ │ Partner · Pricing · Notifications · Blog · Admin    │ │
        │ └──────────────┬────────────┬────────────┬────────────┘ │
        └────────────────┼────────────┼────────────┼──────────────┘
                         │            │            │
             ┌───────────▼──┐  ┌──────▼─────┐ ┌────▼──────────┐
             │  PostgreSQL  │  │   Redis    │ │  Meilisearch  │
             │  (Primary DB)│  │Cache/Queues│ │ (Search Index)│
             └──────────────┘  └────────────┘ └───────────────┘
```

### Surface Mapping (documented baseline, target retirement marked)

| Surface | Technology | Route Prefix | Rendering | Target Audience |
|---------|-----------|-------------|-----------|-----------------|
| **Public traveler website** | Next.js 16 (App Router) | `/[locale]/` | SSR/SSG | Travelers, Public Visitors |
| **Traveler account** | Next.js 16 (App Router) | `/[locale]/my-*`, `/profile` | CSR (Auth-Guarded) | Authenticated Travelers |
| **Partner dashboard** | Next.js 16 (App Router) | `/[locale]/partner/` | CSR (Role-Guarded) | Verified Tour Partners |
| **Admin operations** | Laravel Filament 3 | `/admin/` | Server-rendered | Platform Operators, Moderators |
| **Legacy public verification (retire)** | Next.js 16 (App Router) | `/v/{reference}` | Existing historical surface | No new use; A6 compatibility plan |
| **Backend REST API** | Laravel 11 (PHP 8.3+) | `/api/public/*`, `/api/partner/*`, `/api/admin/*` | JSON REST | Frontend Clients & Webhooks |

### Technology Stack

#### Backend
| Component | Technology | Version | Detail |
|-----------|-----------|---------|--------|
| **Framework** | Laravel | 11.x | Robust domain-driven REST API backend |
| **PHP Runtime** | PHP | 8.3+ | Strict typing, typed properties, readonly classes |
| **Admin Panel** | Laravel Filament | 3.x | Back-office management, CMS, moderation |
| **Authentication** | Laravel Sanctum | 4.x | Token-based API auth, stateful SPA session support |
| **Database** | PostgreSQL | 15 / 16 | Primary relational storage with JSONB support |
| **Cache & Queue** | Redis | 7.x | Tagged caching, job queues, session store |
| **Search Engine** | Meilisearch | 1.10+ | Fast full-text search via Laravel Scout |
| **Payment Gateway** | Stripe (stripe-php) | 13.x | Payment Intents API, webhook processing |
| **Testing** | Pest PHP | 3.x | Expressive unit and feature testing framework |

#### Frontend
| Component | Technology | Version | Detail |
|-----------|-----------|---------|--------|
| **Framework** | Next.js (App Router) | 16.x | React Server Components, SSR, dynamic routing |
| **Language** | TypeScript | 5.x | Strict mode type checking |
| **UI Library** | React | 19.x | Modern concurrent rendering, server actions |
| **Styling** | Tailwind CSS | 4.x | Design token utility-first CSS |
| **Internationalization** | next-intl | 4.x | Localized routing and message catalog management |
| **Server State** | TanStack React Query | 5.x | Asynchronous data fetching, mutation, caching |
| **Client State** | Zustand | 5.x | Lightweight client UI state management |
| **Form Handling** | React Hook Form + Zod | 7.x / 4.x | Schema-driven form validation |
| **Payments Form** | @stripe/react-stripe-js | 6.x | Secure client-side Stripe Elements integration |
| **Testing** | Jest + Playwright | 30.x / 1.x | Unit, component, and full browser E2E tests |

#### Infrastructure & Cloud
| Component | Technology | Detail |
|-----------|-----------|--------|
| **Edge CDN** | Cloudflare | SSL termination, DDoS protection, edge caching |
| **Media Storage** | Cloudflare R2 | S3-compatible object storage for tour media and assets |
| **Web Server** | Nginx Alpine | Reverse proxy and static file server |
| **Containers** | Docker Compose | Reproducible local and deployment environment orchestration |

### Domain Boundaries

```
app/Domains/
├── Admin         → Governance audit logging, static CMS pages, system settings, permissions
├── Auth          → Registration, authentication, brute-force protection, guest identity conversion
├── Blog          → Articles, categories, author profiles, related tours, preview tokens, scheduling
├── Booking       → Lifecycle state machine, concurrency row locking, checkout, booking confirmation (legacy voucher retirement pending)
├── Partner       → Onboarding, invitations, company profiles, tour authoring wizard, analytics
├── Payment       → Stripe Payment Intents, Elements, webhook deduplication, immutable ledger
├── Reviews       → Verified submissions, ratings, 48h editing, partner responses, moderation
├── Search        → Meilisearch indexing, multi-parameter filtering, localized listings
├── Traveler      → User profile, session token revocation, wishlist collections
└── Wishlist      → Saved tours and traveler bookmarking
```

---

## 8. Data Model Overview & Schema

The following ERD and table catalog describe the documented historical schema, not a mandate to preserve seat semantics. A0 verifies actual schema and data before additive migration. Target private options/departures have stable IDs, supplier-controlled open/close, cutoff, timezone and exclusive reservation-unit holds; no `tour_capacity_pools` or resource allocation. Legacy `capacity`, `override_capacity`, `min_group_size` and `max_group_size` fields must be audited by meaning and migrated additively. Never reinterpret numeric seat capacity as private reservation count. Separate party-size bounds from one-unit-per-booking inventory and manual sales closure. Keep historical booking/payment records. Commission/pricing rules and settlement records require versioned snapshots and separate approved specs; do not invent deployed tables.

### Entity-Relationship Diagram

```mermaid
erDiagram
    USERS ||--o{ BOOKINGS : "places"
    USERS ||--o{ REVIEWS : "writes"
    USERS ||--o{ WISHLISTS : "saves"
    USERS ||--o| PARTNERS : "operates"
    PARTNERS ||--o{ TOURS : "owns"
    PARTNERS ||--o| PARTNER_PROFILES : "has"
    PARTNERS ||--o{ NOTIFICATIONS : "receives"
    CATEGORIES ||--o{ TOURS : "categorizes"
    TOURS ||--o{ TOUR_TRANSLATIONS : "translates"
    TOURS ||--o{ PRICING_TIERS : "prices"
    TOURS ||--o{ AVAILABILITY_RULES : "schedules"
    TOURS ||--o{ AVAILABILITY_EXCEPTIONS : "overrides"
    TOURS ||--o{ BOOKINGS : "booked in"
    TOURS ||--o{ REVIEWS : "reviewed in"
    BOOKINGS ||--o| PAYMENTS : "paid with"
    BOOKINGS ||--o{ FINANCIAL_LEDGER_ENTRIES : "recorded in"
    BOOKINGS ||--o| REVIEWS : "generates"
    REVIEWS ||--o| REVIEW_RESPONSES : "replied to"
    BLOG_CATEGORIES ||--o{ BLOG_CATEGORY_POST : "tags"
    BLOG_POSTS ||--o{ BLOG_CATEGORY_POST : "belongs to"
    AUTHOR_PROFILES ||--o{ BLOG_POSTS : "authors"
    BLOG_POSTS ||--o{ BLOG_POST_TOURS : "cross-links"
    TOURS ||--o{ BLOG_POST_TOURS : "linked from"
```

### Core Database Entities

| Table | Domain | Description & Key Columns |
|-------|--------|---------------------------|
| `users` | Auth | Central user entity (`id`, `email`, `password`, `name`, `phone`, `role: traveler\|partner\|admin`, `locale`, `email_verified_at`, `login_attempts`, `locked_until`, `created_at`, `updated_at`) |
| `guest_identities` | Auth | Unregistered checkout identities (`id`, `email`, `name`, `phone`, `device_fingerprint`, `ip_address`, `user_id`, `created_at`) |
| `personal_access_tokens` | Auth | Laravel Sanctum API tokens (`id`, `tokenable_type`, `tokenable_id`, `name`, `token`, `abilities`, `last_used_at`, `expires_at`) |
| `auth_audit_logs` | Auth | Security audit logs for login, logout, lockouts (`id`, `user_id`, `action`, `ip_address`, `user_agent`, `metadata`, `created_at`) |
| `partners` | Partner | Registered tour operator accounts (`id`, `user_id`, `status: pending\|approved\|rejected\|suspended`, `company_name`, `invited_by_admin`, `created_at`) |
| `partner_profiles` | Partner | Partner business credentials (`id`, `partner_id`, `business_registration_number`, `website`, `bio`, `contact_email`, `phone`, `rejection_reason`, `created_at`) |
| `partner_settings` | Partner | Partner notification & operational preferences (`id`, `partner_id`, `email_notifications`, `instant_booking`) |
| `partner_invitations` | Partner | Admin-initiated onboarding invitations (`id`, `email`, `company_name`, `token`, `expires_at`, `accepted_at`, `created_at`) |
| `categories` | Catalog | Tour taxonomy (`id`, `name`, `slug`, `icon`, `sort_order`, `created_at`) |
| `tours` | Catalog | Main tour catalog listing (`id`, `partner_id`, `category_id`, `status: draft\|pending_review\|published\|rejected\|archived`, `slug`, `duration_minutes`, `location`, `destination`, `meeting_point`, `min_group_size`, `max_group_size`, `price_cents`, `currency`, `cover_image_url`, `average_rating`, `review_count`, `is_featured`, `created_at`) |
| `tour_translations` | Catalog | Normalized multilingual tour content (`id`, `tour_id`, `locale: en\|es\|it`, `title`, `description`, `highlights`, `inclusions`, `exclusions`, `meeting_point`, `created_at`) |
| `tour_media` | Catalog | Image gallery assets (`id`, `tour_id`, `file_url`, `file_type`, `sort_order`, `is_cover`, `created_at`) |
| `tour_drafts` | Catalog | In-progress tour authoring wizard drafts (`id`, `tour_id`, `partner_id`, `draft_data_json`, `step`, `created_at`) |
| `pricing_tiers` | Pricing | Custom pricing options (`id`, `tour_id`, `name`, `price_cents`, `currency`, `min_participants`, `max_participants`, `created_at`) |
| `availability_rules` | Availability | Recurring schedule configurations (`id`, `tour_id`, `frequency: daily\|weekly\|monthly\|once`, `days_of_week`, `start_time`, `end_time`, `capacity`, `start_date`, `end_date`, `created_at`) |
| `availability_exceptions` | Availability | Blackouts and schedule overrides (`id`, `tour_id`, `date`, `is_blackout`, `override_capacity`, `override_price_cents`, `created_at`) |
| `bookings` | Booking | Tour reservation records (`id`, `tour_id`, `traveler_id`, `guest_email`, `guest_name`, `guest_phone`, `participant_count`, `booking_date`, `start_time`, `status: created\|pending_payment\|confirmed\|completed\|cancelled\|expired\|refunded`, `total_amount_cents`, `currency`, `idempotency_key`, `booking_reference`, `stripe_payment_intent_id`, `stripe_invoice_id`, `stripe_invoice_url`, `stripe_invoice_pdf`, `stripe_invoice_status`, `confirmed_at`, `cancelled_at`, `completed_at`, `anonymized_at`, `created_at`) |
| `booking_audit_logs` | Booking | State transition audit logs (`id`, `booking_id`, `action`, `actor_type`, `actor_id`, `before_state`, `after_state`, `created_at`) |
| `payments` | Payment | Gateway payment records (`id`, `booking_id`, `stripe_payment_intent_id`, `stripe_charge_id`, `amount_cents`, `currency`, `status`, `type`, `metadata`, `created_at`) |
| `financial_ledger_entries` | Payment | Append-only immutable financial records (`id`, `booking_id`, `type: charge\|refund`, `amount_cents`, `currency`, `stripe_payment_intent_id`, `stripe_charge_id`, `status`, `metadata`, `created_at`) |
| `stripe_webhook_events` | Payment | Webhook deduplication log (`id`, `stripe_event_id`, `type`, `payload`, `processed_at`, `created_at`) |
| `reviews` | Reviews | Post-trip traveler reviews (`id`, `booking_id`, `traveler_id`, `tour_id`, `rating: 1-5`, `comment`, `locale`, `is_visible`, `is_hidden_by_admin`, `submitted_at`, `edited_at`, `created_at`) |
| `review_audit_trails` | Reviews | Review modification history (`id`, `review_id`, `old_rating`, `new_rating`, `old_comment`, `new_comment`, `edited_by`, `created_at`) |
| `review_responses` | Reviews | Partner public responses to reviews (`id`, `review_id`, `partner_id`, `response_text`, `responded_at`, `created_at`) |
| `wishlists` | Wishlist | Traveler bookmarked tours (`id`, `user_id`, `tour_id`, `created_at`) |
| `notifications` | Notification | In-app user notifications (`id`, `user_id`, `type`, `title`, `message`, `data`, `read_at`, `created_at`) |
| `blog_categories` | Blog | Blog taxonomy (`id`, `slug`, `name_jsonb`, `description_jsonb`, `sort_order`, `created_at`) |
| `blog_posts` | Blog | Travel insights articles (`id`, `author_profile_id`, `slug`, `status: draft\|scheduled\|published\|archived`, `title_jsonb`, `body_jsonb`, `summary_jsonb`, `meta_title_jsonb`, `meta_description_jsonb`, `cover_image_url`, `published_at`, `scheduled_at`, `created_at`) |
| `author_profiles` | Blog | Article author credentials (`id`, `user_id`, `name`, `bio_jsonb`, `avatar_url`, `role_title`, `created_at`) |
| `blog_post_tours` | Blog | Article to tour relation (`id`, `blog_post_id`, `tour_id`, `sort_order`) |
| `blog_category_post` | Blog | Article to category pivot (`id`, `blog_post_id`, `blog_category_id`) |
| `governance_audit_logs` | Admin | Administrative oversight audit trail (`id`, `admin_id`, `action`, `target_type`, `target_id`, `before_state`, `after_state`, `ip_address`, `created_at`) |
| `admin_permissions` | Admin | Granular admin staff capability flags (`id`, `user_id`, `permission`, `created_at`) |
| `static_pages` | Admin | Localized legal and static CMS pages (`id`, `slug`, `title_jsonb`, `content_jsonb`, `is_published`, `created_at`) |
| `settings` | Admin | Global platform configuration (`id`, `group`, `name`, `payload`, `created_at`) |

---

## 9. API Design

Endpoint catalog below is historical except for explicitly labeled target changes. A0/A3/A6 must verify current contracts, introduce additive private availability and confirmation contracts, update consumers and retire legacy endpoints safely. Do not allocate new endpoint names without spec review.

### URL Prefix Conventions

- `/api/public/*`: Public visitor, catalog, blog, and authenticated traveler actions.
- `/api/partner/*`: Authenticated partner operations (protected by `auth:sanctum` and `partner` middleware).
- `/api/admin/*`: Specialized admin endpoints (augmented by Laravel Filament control panel at `/admin`).

### Core Endpoints

#### 1. Public & Traveler API (`/api/public/`)

| Method | Endpoint | Description | Rate Limit |
|--------|---------|-------------|------------|
| POST | `/auth/register` | Register traveler account | 10 req/min |
| POST | `/auth/login` | Traveler / Partner login (returns Sanctum bearer token) | 10 req/min |
| POST | `/auth/logout` | Revoke active Sanctum session token | 10 req/min |
| POST | `/auth/forgot-password` | Send password reset email | 10 req/min |
| POST | `/auth/reset-password` | Reset password using email token | 10 req/min |
| GET | `/auth/email/verify/{id}/{hash}` | Verify traveler email address | 10 req/min |
| POST | `/auth/resend-verification` | Resend verification email (auth required) | 10 req/min |
| PUT | `/auth/change-password` | Change password (auth required) | 10 req/min |
| POST | `/auth/guest/identity` | Store or match guest checkout identity | 10 req/min |
| POST | `/auth/guest/convert` | Convert guest bookings to newly created account | 10 req/min |
| POST | `/auth/partners/register` | Public partner self-registration | 10 req/min |
| GET | `/auth/partners/invitation/{token}` | Validate admin partner invitation token | 10 req/min |
| POST | `/auth/partners/invitation/{token}/complete` | Complete invited partner registration | 10 req/min |
| GET | `/auth/me` | Fetch authenticated user profile & role | 120 req/min |
| GET | `/search/tours` | Search catalog with filters, sort, and pagination | 60 req/min |
| GET | `/tours/{slug}` | Detailed tour information, gallery, and pricing | 120 req/min |
| GET | `/categories` | List active tour categories | 120 req/min |
| GET | `/categories/{slug}/tours` | Tours filtered by category | 120 req/min |
| GET | `/destinations` | List featured destinations | 120 req/min |
| GET | `/destinations/{slug}/tours` | Tours filtered by destination | 120 req/min |
| GET | `/homepage` | Curated homepage payload | 120 req/min |
| GET | `/sitemap.xml` | Dynamic multi-language XML sitemap | 10 req/min |
| GET | `/blog` | Paginated Travel Insights articles | 60 req/min |
| GET | `/blog/{slug}` | Full article detail with related tours and author | 120 req/min |
| GET | `/blog/category/{slug}` | Articles filtered by category | 60 req/min |
| GET | `/blog/{slug}/preview` | Token-authorized draft article preview | 120 req/min |
| POST | `/bookings` | Create tour booking & Stripe PaymentIntent | 5 req/min |
| GET | `/v/{reference}` | Legacy public voucher verification — retire under A6 | Historical: 60 req/min |
| POST | `/webhooks/stripe` | Stripe webhook event receiver (signature verified) | Unlimited |
| GET | `/tours/{slug}/reviews` | Paginated public reviews for a tour | 120 req/min |
| POST | `/reviews` | Submit post-trip review (auth required) | 10 req/hr |
| PUT | `/reviews/{review}` | Update review within 48h window (auth required) | 10 req/hr |
| GET | `/traveler/bookings` | Traveler booking history (auth required) | 60 req/min |
| GET | `/traveler/bookings/summary` | Traveler booking counts summary | 60 req/min |
| GET | `/traveler/bookings/{reference}` | Traveler booking detail (auth required) | 60 req/min |
| GET | `/traveler/bookings/{reference}/voucher` | Legacy PDF voucher download — retire under A6 | Historical: 60 req/min |
| POST | `/traveler/bookings/{reference}/cancel` | Cancel booking before tour date | 5 req/min |
| GET | `/traveler/profile` | View traveler profile | 120 req/min |
| PUT | `/traveler/profile` | Update profile information | 120 req/min |
| POST | `/traveler/profile/change-password` | Update account password | 10 req/min |
| GET | `/traveler/sessions` | View active login sessions | 120 req/min |
| DELETE | `/traveler/sessions/{tokenId}` | Revoke specific session token | 120 req/min |
| GET | `/traveler/wishlist` | View traveler saved wishlist tours | 120 req/min |
| POST | `/traveler/wishlist` | Add tour to wishlist | 120 req/min |
| DELETE | `/traveler/wishlist/{tour_id}` | Remove tour from wishlist | 120 req/min |
| GET | `/traveler/wishlist/status` | Check saved status for tour IDs | 120 req/min |
| GET | `/traveler/reviews` | View traveler's submitted reviews | 120 req/min |

#### 2. Partner API (`/api/partner/`)

| Method | Endpoint | Description |
|--------|---------|-------------|
| POST | `/uploads/signed-url` | Generate Cloudflare R2 direct upload URL |
| GET | `/tours` | List partner's tours with status filters |
| POST | `/tours` | Create new tour listing |
| GET | `/tours/{id}` | Get full tour data for editing |
| PUT | `/tours/{id}` | Update tour details |
| DELETE | `/tours/{id}` | Delete unpublished draft |
| POST | `/tours/{id}/drafts/save` | Save in-progress wizard draft |
| GET | `/tours/{id}/drafts/latest` | Retrieve latest draft data |
| POST | `/tours/{id}/submit` | Submit tour draft for admin review |
| POST | `/tours/{id}/archive` | Archive published tour |
| GET | `/tours/{tourId}/pricing` | List pricing tiers for tour |
| POST | `/tours/{tourId}/pricing` | Create pricing tier |
| PUT | `/tours/{tourId}/pricing/{tierId}` | Update pricing tier |
| DELETE | `/tours/{tourId}/pricing/{tierId}` | Delete pricing tier |
| GET | `/tours/{tourId}/availability` | List availability rules and exceptions |
| POST | `/tours/{tourId}/availability/rules` | Create recurring availability rule |
| PUT | `/tours/{tourId}/availability/rules/{ruleId}` | Update availability rule |
| DELETE | `/tours/{tourId}/availability/rules/{ruleId}` | Delete availability rule |
| POST | `/tours/{tourId}/availability/exceptions` | Create blackout/open-close override (legacy capacity contract to migrate) |
| PUT | `/tours/{tourId}/availability/exceptions/{id}` | Update availability exception |
| DELETE | `/tours/{tourId}/availability/exceptions/{id}` | Delete availability exception |
| GET | `/bookings` | List partner bookings across all tours |
| GET | `/bookings/{reference}` | View booking details and traveler contact |
| PATCH | `/bookings/{reference}/status` | Update booking status (`completed`) |
| POST | `/bookings/{reference}/cancellation-request` | Request booking cancellation with evidence |
| GET | `/reviews` | List reviews for partner's tours |
| POST | `/reviews/{id}/responses` | Post public response to traveler review |
| PUT | `/reviews/{id}/responses` | Update existing review response |
| GET | `/analytics` | Business analytics (booking volume, revenue metrics) |
| GET | `/financial-summary` | Partner earnings and ledger overview |
| GET | `/profile` | View partner company profile |
| PUT | `/profile` | Update partner company profile |
| GET | `/settings` | View partner operational settings |
| PUT | `/settings` | Update partner operational settings |
| GET | `/onboarding-status` | View partner onboarding review status |
| POST | `/onboarding/resubmit` | Resubmit rejected application with updated profile |
| GET | `/notifications` | List partner in-app notifications |
| POST | `/notifications/{id}/read` | Mark notification as read |
| POST | `/notifications/read-all` | Mark all notifications as read |

#### 3. Admin Operations & Filament Panel

| Interface | Resource / Route | Description |
|-----------|-----------------|-------------|
| Filament Resource | `PartnerResource` | Approve, reject (with reason), suspend, reinstate partners |
| Filament Resource | `TourResource` | Review pending tours, approve/publish, reject with reason |
| Filament Resource | `BookingResource` | Read-only audit inspection of all platform bookings |
| Filament Resource | `ReviewResource` | Review moderation queue (hide/reinstate, audit actions) |
| Filament Resource | `BlogPostResource` | Full editorial CMS (create, edit, JSONB localize, schedule, preview) |
| Filament Resource | `BlogCategoryResource` | Manage blog categories and descriptions |
| Filament Resource | `StaticPageResource` | Manage static CMS pages (Terms, Privacy Policy) |
| Filament Resource | `GovernanceAuditResource` | Search and inspect immutable operational audit logs |
| Filament Resource | `AvailabilityResource` | Read-only oversight of tour availability calendars |
| Filament Page | `Dashboard` | High-level platform KPIs, revenue, and active bookings |
| Filament Page | `Settings` | Platform-wide operational, booking, and SEO settings |
| GET | `/api/admin/audit/bookings` | API endpoint for booking audit trail |
| GET | `/api/admin/audit/bookings/{reference}` | API endpoint for single booking audit detail |
| GET | `/api/admin/financial-ledger` | API endpoint for immutable financial ledger |
| GET | `/api/admin/reviews` | API endpoint for review moderation queue |
| POST | `/api/admin/reviews/{review}/hide` | API endpoint to hide review |
| POST | `/api/admin/reviews/{review}/reinstate`| API endpoint to reinstate review |

---

## 10. User Flows

### 10.1 Traveler Booking & Confirmation Flow

```
┌──────────────┐     ┌──────────────┐     ┌──────────────┐     ┌──────────────┐
│ Search /     │────▶│ Tour Detail  │────▶│ Select Date  │────▶│ Traveler     │
│ Discovery    │     │ Page         │     │ & Travelers  │     │ Details Form │
└──────────────┘     └──────────────┘     └──────────────┘     └──────┬───────┘
                                                                      │
┌──────────────┐     ┌──────────────┐     ┌──────────────┐            │
│ Confirmation │◀────│ Stripe Card  │◀────│ Availability │◀───────────┘
│  & Reference │     │ Payment      │     │ Locked (15m) │
└──────────────┘     └──────────────┘     └──────────────┘
```

### 10.2 Booking Lifecycle State Transitions

```
                    ┌─────────┐
                    │ created │
                    └────┬────┘
                         │ Stripe PaymentIntent created
                    ┌────▼──────────┐
                    │pending_payment│
                    └──┬─────────┬──┘
                       │         │
        payment        │         │ 15-minute timeout
        succeeds       │         │
              ┌────────▼┐  ┌─────▼───┐
              │confirmed│  │ expired │
              └──┬───┬──┘  └─────────┘
                 │   │
      traveler   │   │ tour date passes
      cancels    │   │ (auto-complete job)
        ┌────────▼┐ ┌▼──────────┐
        │cancelled│ │ completed │
        └────────┬┘ └───────────┘
                 │
        admin manual refund
        (Stripe webhook)
        ┌────────▼┐
        │refunded │
        └─────────┘
```

### 10.3 Partner Onboarding & Invitation Flow

```
┌─────────────────────────────────┐
│ Self-Registration / Invite Link │
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Business Profile Submission     │ ──▶ Status: pending
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Admin Review in Filament        │ ──▶ Approved / Rejected (with reason)
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Partner Workspace Unlocked      │ ──▶ Status: approved (can author tours)
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Tour Authoring Wizard (5 Steps) │ ──▶ Draft saved (resumable)
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Submit Tour for Review          │ ──▶ Status: pending_review
└────────────────┬────────────────┘
                 ▼
┌─────────────────────────────────┐
│ Admin Approves Listing          │ ──▶ Status: published (Searchable)
└─────────────────────────────────┘
```

### 10.4 Booking Confirmation Flow (target)

Authoritative reservation + successful payment → idempotent confirmation →
localized email and secure booking detail → optional resend, cancellation or
support via authorized paths. A booking reference alone is not an access
credential. Supplier executes the tour outside Bookly; completion is a
booking lifecycle event, not attendance proof. Legacy QR/voucher verification
is historical and must be retired through A6 without deleting financial data.

### 10.5 Editorial Blog Publishing Flow

```
┌───────────────────────────┐
│ Editor Authors Article in │
│ Filament CMS (JSONB body) │
└─────────────┬─────────────┘
              ▼
┌───────────────────────────┐
│ Attach Author, Categories │
│ & Cross-Link Related Tours│
└─────────────┬─────────────┘
              ▼
┌───────────────────────────┐
│ Preview Draft via Secure  │
│ Signed Token URL          │
└─────────────┬─────────────┘
              ▼
┌───────────────────────────┐
│ Publish Immediately or    │
│ Schedule via Worker Job   │
└─────────────┬─────────────┘
              ▼
┌───────────────────────────┐
│ Live on Travel Insights   │
│ + Sitemap XML Regenerated │
└───────────────────────────┘
```

---

## 11. Frontend Architecture & Design System

### Route Map (documented baseline, with target changes labeled)

```text
frontend/src/app/
├── [locale]/
│   ├── (public)/
│   │   ├── page.tsx                           → Homepage
│   │   ├── search/page.tsx                    → Tour search & filters
│   │   ├── tours/[slug]/page.tsx              → Tour detail view
│   │   ├── categories/[slug]/page.tsx         → Category landing
│   │   ├── destinations/[slug]/page.tsx       → Destination landing
│   │   ├── blog/page.tsx                      → Travel Insights blog feed
│   │   ├── blog/[slug]/page.tsx               → Article detail view
│   │   ├── blog/category/[category]/page.tsx  → Blog category feed
│   │   ├── booking/[slug]/page.tsx            → 4-Step checkout flow
│   │   ├── privacy/page.tsx                   → Privacy policy
│   │   └── terms/page.tsx                     → Terms of service
│   ├── (auth)/
│   │   ├── auth/login/page.tsx                → Traveler/Partner login
│   │   ├── auth/register/page.tsx             → Traveler registration
│   │   ├── auth/partner-register/page.tsx     → Partner self-registration
│   │   ├── auth/forgot-password/page.tsx      → Password reset request
│   │   ├── auth/reset-password/page.tsx       → Password reset complete
│   │   ├── auth/verify-email/page.tsx         → Email verification notice
│   │   └── partner-invite/[token]/page.tsx    → Invitation onboarding
│   ├── (traveler)/
│   │   ├── my-bookings/page.tsx               → Booking history
│   │   ├── my-bookings/[reference]/page.tsx   → Booking detail & confirmation (target)
│   │   ├── my-reviews/page.tsx                → Reviews management
│   │   ├── wishlist/page.tsx                  → Saved tours
│   │   └── profile/page.tsx                   → Traveler settings
│   └── (partner)/
│       └── partner/
│           ├── page.tsx                       → Partner dashboard
│           ├── tours/page.tsx                 → Tour listings & status
│           ├── tours/create/page.tsx          → Multi-step tour wizard
│           ├── tours/[id]/edit/page.tsx       → Tour editor
│           ├── bookings/page.tsx              → Partner booking management
│           ├── reviews/page.tsx               → Review response center
│           ├── analytics/page.tsx             → Performance metrics
│           ├── profile/page.tsx               → Partner profile & credentials
│           └── onboarding/page.tsx            → Application status view
├── v/
│   └── [reference]/page.tsx                   → Legacy public verification (retire in A6)
└── robots.ts / sitemap.xml                    → SEO crawl directives
```

### Rendering Strategy

| Route Group | Rendering | Rationale |
|-------------|-----------|-----------|
| `(public)` | SSR/SSG | SEO-critical, crawlable HTML |
| `(auth)` | SSR + client forms | Fast first paint |
| `(traveler)` | CSR with auth guard | Protected user data, no SEO |
| `(partner)` | CSR with role guard | Protected partner data |

### Design Tokens

| Category | Tokens |
|----------|--------|
| **Brand** | Navy `#0A2540`, Gold `#FFB800` |
| **Background** | Page `#F7F9FB`, Surface `#FFFFFF` |
| **Text** | Primary `#102033`, Secondary `#5D6B7A`, Inverse `#FFFFFF` |
| **State** | Success `#11845B`, Warning `#B76E00`, Danger `#C62828` |
| **Typography** | Plus Jakarta Sans target for Spec 018; Inter remains legacy until the redesign migration is complete |
| **Spacing** | 8px base grid: 4, 8, 12, 16, 24, 32, 48, 64px |
| **Radius** | sm 8px, default 12px, lg 16px, full 9999px |
| **Shadows** | sm, card, dropdown, modal elevation levels |
| **Acceptance Viewports** | 390px, 768px, 1024px, 1440px |
| **Transitions** | Fast 150ms, Default 200ms, Slow 300ms |

### Component Library

Built in-house with Tailwind CSS:

| Category | Components |
|----------|-----------|
| **UI primitives** | Button, Card, Input, Select, Modal, Toast, Badge, Avatar, Tabs, EmptyState, ErrorState, LoadingSkeleton |
| **Layout** | Header, Footer, Sidebar, MobileNav, ProtectedLayout, AuthGuard |
| **Tour** | TourCard, TourGrid, TourDetail, TourGallery, TourFilters, SearchBar |
| **Booking** | CheckoutStepper, BookingCard, BookingDetail, PaymentForm, CancelBookingModal |
| **Account** | DashboardStats, BookingList, ProfileForm, PasswordChangeForm, WishlistGrid, WishlistButton |
| **Reviews** | ReviewList, AggregateRating, ReviewCard, StarRating, ReviewForm, MyReviewsList |
| **Partner** | PartnerStats, TourForm, TourList, AvailabilityCalendar |

---

## 12. Internationalization (i18n)

### Supported Locales

| Language | Code | URL Prefix | Status |
|----------|------|------------|--------|
| **English** | `en` | `/en/` | Primary / Default Canonical |
| **Spanish** | `es` | `/es/` | Fully Supported |
| **Italian** | `it` | `/it/` | Fully Supported |

### Tour Content Source Policy

Under Spec 019 as amended by EGM-001 Option B (approved 2026-11-10 under Constitution v3.0.0, preserved by v4.1.0), each tour has one canonical partner-authored source locale — `en`, `es`, or `it` — selected at creation and fixed for that tour. Submission and admin publication validate the title and description in the canonical source locale. Gemini generates the two other locales asynchronously from the current source revision. Superseded results cannot overwrite current data. Missing, pending, stale, or failed derivatives do not block publication; public display uses the current derivative or the current canonical source with a visible notice localized to the page language. Content and itinerary may fall back independently; actual display languages are disclosed and SEO reflects displayed content. Legacy `en` defaults are compatibility defaults only. Guide-language metadata is independent. Interface copy ships in all three locales. See [Spec 019 Amendment Record](../specs/019-tour-content-data/spec.md).

### Multi-Tier Localization Architecture

| Layer | Approach | Implementation Detail |
|-------|----------|-----------------------|
| **Frontend routing** | `next-intl` middleware | Path prefixing with automatic locale detection and cookie preference storage |
| **Static UI messages** | JSON message catalogs | Per-locale catalogs in `frontend/src/messages/{locale}.json` |
| **Catalog content** | Relational `tour_translations` | Normalized translations for titles, descriptions, highlights, inclusions, meeting points |
| **Editorial blog content** | PostgreSQL JSONB columns | Direct JSONB localization on `blog_posts`, `blog_categories`, `author_profiles` with automatic English fallback |
| **Transactional emails** | Multilingual Blade templates | Rendered and queued according to traveler/partner preferred locale |
| **SEO & hreflang** | Next.js Metadata API | Localized canonical URLs, `hreflang` alternate tags, and per-locale OpenGraph tags |

---

## 13. SEO & Content Marketing Strategy

| Technique | Implementation & Standards |
|-----------|----------------------------|
| **Server-Side Rendering (SSR)** | All public pages (tours, categories, destinations, blog) rendered server-side for crawlability |
| **Dynamic Meta Tags** | Unique localized `<title>`, `<meta description>`, OpenGraph cards, and Twitter summary cards |
| **Structured Data (JSON-LD)** | `TouristAttraction` & `Product` on tour detail; `BlogPosting` & `BreadcrumbList` on blog articles |
| **Content Cross-Linking** | Travel Insights articles surface up to 6 published related tours with interactive pricing cards |
| **Automated XML Sitemap** | Endpoint `/api/public/sitemap.xml` automatically indexing all tours, destinations, categories, and published blog posts |
| **Canonical URLs & hreflang** | Explicit canonical link tags and `hreflang` references across English, Spanish, and Italian versions |
| **Image Optimization** | Next.js `<Image>` component delivering WebP formats with responsive widths and lazy loading |
| **Performance Target** | Lighthouse Performance ≥ 90, Accessibility ≥ 95, SEO ≥ 95 |

---

## 14. Payment & Financial Requirements

### Stripe Payment Processing

| Aspect | Technical Specification |
|--------|-------------------------|
| **API** | Stripe Payment Intents API |
| **Client Form** | Stripe Elements via `@stripe/react-stripe-js` (PCI-DSS compliant, zero card storage) |
| **Idempotency** | Client-generated UUID idempotency key attached to checkout requests |
| **Webhooks** | Secure signature-verified handling: `payment_intent.succeeded`, `payment_intent.payment_failed`, `charge.refunded` |
| **Currency Support** | EUR (base operational currency), USD, GBP |
| **Monetary Storage** | Integer cents in database columns (e.g. `price_cents`, `amount_cents`) preventing floating-point errors |
| **Payment Methods** | Stripe automatic payment methods enabled; Stripe determines eligible methods for the active account, currency, and customer context |
| **Marketplace Routing** | Eligible connected partners use destination charges with `transfer_data.destination` and `application_fee_amount` |
| **Connect Onboarding** | Stripe Express account creation, hosted onboarding, account status sync, and Express Dashboard login links |
| **Invoicing Foundation** | Hosted Stripe invoice creation plus `invoice.paid`, `invoice.payment_failed`, and `invoice.finalized` webhook handling |

### Immutable Financial Ledger

| Invariant | Operational Rule |
|-----------|------------------|
| **Immutability** | Append-only: `UPDATE` and `DELETE` operations are prohibited on `financial_ledger_entries` |
| **Entry Types** | `charge`, `refund` |
| **Audit Linking** | Every ledger row is strictly linked to a `booking_id`, `stripe_payment_intent_id`, and `stripe_charge_id` |
| **Reconciliation** | Webhook deduplication in `stripe_webhook_events` ensures exactly-once ledger insertion |

Spec 017 delivers the Stripe Connect and invoicing foundation. It does **not**
yet provide Bookly-owned `partner_earnings`, settlement-history, payout-batch,
hold/release, or payout-reconciliation records; that remaining operational
scope is assigned to Spec 028. Extend it under roadmap F for versioned performance/supplier/product/temporary commissions, monthly statements, legally gated self-billing and alternative disbursements. See FR-018. Stripe collection remains unchanged; never duplicate a payout already transferred via destination charges. Alternative methods are planned, not provider-approved or implemented.

---

## 15. Security & Compliance

### Authentication & Access Control

| Layer | Implementation |
|-------|----------------|
| **API Authentication** | Laravel Sanctum token-based authentication with bearer token storage and revocation |
| **Admin Panel Auth** | Secure session-based authentication for Laravel Filament with CSRF protection |
| **Role-Based Authorization** | Explicit Laravel Policies per model; `traveler`, `partner`, `admin` roles enforced via route middleware |
| **Brute Force Defense** | Automatic 15-minute account lockout triggered after 5 consecutive failed login attempts |
| **Rate Limiting** | Strict per-route throttle middleware (10 req/min auth, 60 req/min search, 5 req/min booking creation) |

### Data Protection & Privacy

| Area | Detail |
|------|--------|
| **Password Hashing** | Bcrypt hashing with configurable work factor; plaintext passwords never logged |
| **PII Minimization** | Booking confirmation is access-controlled; no public reference-only PII access. Legacy verification remains privacy-minimized until retirement |
| **Draft Security** | Blog and tour draft previews protected by cryptographically signed tokens bound to slug and expiration |
| **GDPR Compliance** | Right-to-be-forgotten booking anonymization (`anonymized_at` timestamp with PII scrubbing) |
| **Audit Trails** | `auth_audit_logs`, `booking_audit_logs`, and `governance_audit_logs` record actor, IP, before/after states |

---

## 16. Testing Strategy

### Test Pyramid

```
          ╱╲     E2E Tests (Playwright 1.x)
         ╱  ╲    → Critical traveler booking, partner onboarding, blog reading
        ╱────╲
       ╱      ╲   Integration Tests (Pest PHP 3.x & Jest 30.x)
      ╱        ╲  → REST API endpoints, state machines, webhooks, auth policies
     ╱──────────╲
    ╱            ╲  Unit Tests (Pest PHP 3.x & Jest 30.x)
   ╱              ╲ → Actions, transformers, policy engines, UI components
  ───────────────────
```

### Critical Flow Test Coverage

| Test Area | Scope & Assertions | Priority |
|-----------|--------------------|:--------:|
| **Traveler Auth & Lockout** | Registration, email verification, session restore, 5-attempt lockout, password reset | Critical |
| **Search & Filtering** | Meilisearch querying, category/destination filters, price ranges, localized slugs | High |
| **Booking & Concurrency** | Row-level locking overbooking prevention, idempotency key deduplication, 15-min timeout | Critical |
| **Payments & Webhooks** | Stripe PaymentIntent orchestration, webhook signature validation, ledger append | Critical |
| **Reviews & Ratings** | Post-trip eligibility check, 48h editing window, partner responses, aggregate calculation | High |
| **Partner Onboarding** | Self-registration, admin invite validation, auto-approval, rejection resubmission | Critical |
| **Partner Tour Wizard** | Multi-step wizard validation, draft saving, pricing tier CRUD, availability rules | Critical |
| **Admin Governance** | Tour approval/rejection, partner review, review moderation, governance audit logging | Critical |
| **Notifications & Confirmation** | Queued localized email, secure guest access, confirmation snapshot; A6 retirement regression for legacy voucher/QR routes | Critical |
| **Blog & Travel Insights** | JSONB localization, draft preview tokens, scheduled publishing, sitemap integration | High |

---

### Additional private-tour release gates

- Concurrent last-unit holds on PostgreSQL, expiry and late-payment recovery, manual closure without invalidating existing reservations, DST/cutoff and participant bounds.
- Price/discount overlap, code limits and price drift; commission precedence, historic snapshots, partial refunds, statements and reconciliation; no organic ranking change from commission alone.
- Guest and cross-supplier access, revoked team permissions, no ticket/QR in new confirmation, legacy migration compatibility and rollback. Provider sandbox and legal approvals required before regulated extensions; no claimed test pass without evidence.

---

## 17. Deployment & Infrastructure

### Containerized Environment (Docker Compose)

| Container Service | Base Image | Port / Mapping | Responsibility |
|-------------------|------------|----------------|----------------|
| `bookly-frontend` | Node 20 Alpine | `3000` | Next.js 16 App Router (SSR & CSR) |
| `bookly-backend` | PHP 8.3 FPM | `9000` | Laravel 11 REST API & Filament Admin |
| `bookly-nginx` | Nginx Alpine | `80 / 443` | Reverse proxy, static file routing, SSL termination |
| `bookly-queue` | PHP 8.3 CLI | Background | Redis queue worker (emails, PDF, cache, auto-complete) |
| `bookly-scheduler` | PHP 8.3 CLI | Background | Laravel task scheduler (scheduled jobs, cleanups) |
| `bookly-postgres` | PostgreSQL 15 | `5432` | Relational database storage |
| `bookly-redis` | Redis 7 Alpine | `6379` | Application cache, sessions, and queue broker |
| `bookly-meilisearch`| Meilisearch 1.10| `7700` | Full-text search engine index |

---

## 18. Feature Status & Roadmap

### Phase 1 (Delivered Specifications) — Historical reported completion (16/16)

| Spec # | Feature Title | Backend | Frontend | Admin | Status |
|:------:|---------------|:-------:|:--------:|:-----:|:------:|
| `001` | Traveler Auth (Architecture) | ✅ Done | — | — | ✅ Complete |
| `002` | Foundational Implementation | ✅ Done | ✅ Done | — | ✅ Complete |
| `003` | Traveler Registration | ✅ Done | ✅ Done | — | ✅ Complete |
| `004` | Traveler Sign-In & Sessions | ✅ Done | ✅ Done | — | ✅ Complete |
| `005` | Brute Force Protection | ✅ Done | — | — | ✅ Complete |
| `006` | Public Search & Discovery | ✅ Done | ✅ Done | — | ✅ Complete |
| `007` | Tour Booking & Checkout | ✅ Done | ✅ Done | — | ✅ Complete |
| `008` | Payment Processing & Ledger | ✅ Done | ✅ Done | — | ✅ Complete |
| `009` | Reviews & Ratings | ✅ Done | ✅ Done | ✅ Done | ✅ Complete |
| `010` | Public Frontend Design System | — | ✅ Done | — | ✅ Complete |
| `011` | Tour Management (Traveler Account) | ✅ Done | ✅ Done | — | ✅ Complete |
| `012` | Partner Dashboard & Catalog | ✅ Done | ✅ Done | — | ✅ Complete |
| `013` | Admin Moderation & Governance | ✅ Done | — | ✅ Done | ✅ Complete |
| `014` | Notifications & Vouchers (historical title) | ✅ Done | ✅ Done | ✅ Done | Historically complete; A6 retirement planned |
| `015` | Partner Onboarding & Invitations | ✅ Done | ✅ Done | ✅ Done | ✅ Complete |
| `016` | Blog & Travel Insights | ✅ Done | ✅ Done | ✅ Done | ✅ Complete |

---

### Phase 2 Roadmap — Historical spec reservations and delivery baseline

The prior PRD records the following Phase 2 baseline rather than the original pre-implementation
proposal. Stripe foundation work was delivered outside the numbered Spec Kit
workflow and is normalized as Spec 017. The full-product redesign spans Specs 018-027: Spec 018 owns the bootstrap and shared foundations, and UI master-plan Phase 2 is Spec 019 (Tour Content Data Model and API).
Previously planned features are renumbered and reduced where Phase 1 already
delivered equivalent functionality.

```text
┌──────────────────────────────────────────────────────────────────────────────┐
│                     PHASE 2 HISTORICAL EXECUTION MAP                         │
├──────────────────────────────────────────────────────────────────────────────┤
│ Delivered baseline                                                          │
│ └── Spec 017: Stripe Payments, Connect & Invoicing Foundation               │
├──────────────────────────────────────────────────────────────────────────────┤
│ Wave 1 — Current priority                                                   │
│ └── Specs 018-027: Bookly Full-Product UI Redesign                           │
├──────────────────────────────────────────────────────────────────────────────┤
│ Wave 2 — Financial completion & growth                                      │
│ ├── Spec 028: Partner Earnings & Settlement Operations                      │
│ ├── Spec 029: Cancellation Policies & Partial Refunds                       │
│ └── Spec 030: Social Login (OAuth)                                          │
├──────────────────────────────────────────────────────────────────────────────┤
│ Wave 3 — Partner operations & pricing                                       │
│ ├── Spec 031: Multi-Staff Partner Accounts                                  │
│ └── Spec 032: Participant Category Pricing                                  │
├──────────────────────────────────────────────────────────────────────────────┤
│ Wave 4 — Engagement & intelligence                                          │
│ ├── Spec 033: SMS & Push Notifications                                      │
│ └── Spec 034: Advanced Analytics & Reporting Exports                        │
└──────────────────────────────────────────────────────────────────────────────┘
```

#### Phase 2 Specification Summary (verified merge references and reservations)

| Spec | Title | Status | Key Deliverables |
|:----:|-------|:------:|------------------|
| `017` | Stripe Payments, Connect & Invoicing Foundation | ✅ Delivered and hardened | Automatic payment methods, Stripe Express onboarding/status/dashboard, destination charges, integer-only platform fees, audited account changes, and idempotent hosted invoicing |
| `018` | UI Bootstrap, Design System and Shared Shells | PR #28 merged | Original redesign baseline, semantic tokens, primitives and shared shells |
| `019` | Tour Content Data Model and API | PR #29 merged, EGM-001 amendment retained | Fixed canonical source en/es/it, two revision-bound derivatives, itinerary, media, operator privacy, related tours and compatible contracts (EGM-001 preserved) |
| `020` | Tour Detail Experience | PR #31 merged | Dated task and verification evidence retained in the UI master plan |
| `021` | Homepage and Discovery | Spec exists on main | Discovery implementation and integration evidence retained |
| `022-027` | Remaining UI Redesign Phases | Reserved | Supporting pages through deployment; see master-plan mapping |
| `028` | Partner Earnings & Settlement Operations | Planned | Bookly-owned earnings and settlement records, partner history, admin controls, Stripe reconciliation, operational audit trail |
| `029` | Cancellation Policies & Partial Refunds | Planned | Extend the existing idempotent full-refund flow with tour policies, refund previews, partial-refund calculations, and policy snapshots |
| `030` | Social Login (OAuth) | Planned | Google and Facebook OAuth, secure account linking, Sanctum session issuance |
| `031` | Multi-Staff Partner Accounts | Planned | Team invitations and owner/manager/staff authorization while preserving current single-owner partners |
| `032` | Participant Category Pricing | Planned | Extend existing generic pricing tiers with adult/child/infant categories and booking price snapshots |
| `033` | SMS & Push Notifications | Planned | Opt-in transactional SMS and browser push with delivery preferences and retry safety |
| `034` | Advanced Analytics & Reporting Exports | Planned | Extend existing partner summary/charts with view tracking, funnels, cohorts, and governed CSV/PDF exports |

Partner review responses are not a future Phase 2 specification: the
`review_responses` table, partner response APIs, and partner review UI already
exist. Generic `pricing_tiers`, idempotent full refunds, and basic partner
analytics also exist; Specs 029, 032, and 034 extend those baselines rather than
replacing them. Spec 032 also preserves the merged EGM-005 D5 count-tiered
per-person pricing and immutable snapshots while proposing category pricing.

---

**2026-11-29 merged baseline:** PR #42 (EGM-003/005 and payment hardening) and PR #43 (root 301) are merged into `main` at `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`. See [baseline report](reports/private-marketplace-baseline-2026-11-29.md). Historical delivery tables above are retained; the merged functionality must be reused and not marked production-ready. The existing S1–S8 staging gates remain unverified. A3/A5/A6 are blocking scope reconciliation, not a new product expansion.

### Supplier Ecosystem Roadmap v1.4.0 — target workstreams

| Workstream | Scope | Existing spec trace / dependency |
|---|---|---|
| A — Private Tour Foundation | A0 audit, wizard, private availability, exclusive booking, confirmation, ticket retirement | 007/012/014/015/019; actual active spec to verify |
| B — Supplier Booking Experience | Action center, booking details, meeting instructions, messages, quality, basic finance | 012/013/014/017; A foundation |
| C — Commercial Growth & Analytics | Offers/flash sales, seasonal/last-minute/early-bird, codes, rule engine, organic analytics | 032/034; price integrity and commission foundation |
| D — Advanced Booking Management | Amendments, cancellation/refunds, questions/extras, reminders | 029/033; A and finance/refund contracts |
| E — Supplier Account & Governance | Team permissions, compliance, commercial reliability | 031; permissions before delegated actions |
| F — Finance & Settlement | Commission, earnings, statements, gated self-billing and alternative payouts | 017/028/029; legal/provider approval for regulated extensions |
| G — Bookly Intelligence | Bookly-funded Gemini assistant, content, quality, business insights, admin budget/privacy controls | 019 translation baseline; G release gates |
| H — Connectivity & Distribution | OCTO deferred; other external distribution proposals not authorized for implementation | Future owner decision; no OCTO dependencies in current delivery |

A–H are workstreams, not spec numbers or a strict sequential release order. A0 precedes implementation; advance permission, pricing and finance foundations before dependent work. Preserve all existing IDs, reservations and historical evidence, including unrelated social login and the existing Spec 035 Admin 2.0. Verify current branches and active pointers before mapping new specs; no new ID is assigned here. Sponsored listings and OCTO connectivity are future backlog only. See roadmap for detailed work packages, gates and dependencies.

---

## 19. Out of Scope (Phase 1 vs Phase 2 vs Future)

| Capability | Delivered Baseline | Phase 2 / A–H Target Roadmap | Future / Deferred |
|------------|:------------------:|:-----------------------:|:-----------------:|
| Email / Password Auth | ✅ Included | — | — |
| Social Login (OAuth) | ❌ Not implemented | ✅ Spec 030 | Additional identity providers |
| Stripe Payment Intents | ✅ Included | — | — |
| Stripe Connect & Invoicing Foundation | ✅ Spec 017, including retry/audit hardening | Settlement operations extend in Spec 028 | — |
| Partner Earnings & Settlement Records | ❌ Not implemented | ✅ Spec 028 | Automated tax reporting |
| Idempotent Full Refunds | ✅ Included | — | — |
| Configurable / Partial Refund Policies | ❌ Not implemented | ✅ Spec 029 | Insurance products |
| Existing Generic Pricing Tiers | ✅ Included | — | — |
| Participant Category Pricing | ❌ Not implemented | ✅ Spec 032 | Dynamic yield pricing |
| Single-User Partner Account | ✅ Included | — | — |
| Multi-Staff Partner Accounts | ❌ Not implemented | ✅ Spec 031 | Enterprise SSO |
| Transactional Emails | ✅ Included | — | — |
| SMS / Push Notifications | ❌ Email/in-app only | ✅ Spec 033 | Native-app notifications |
| Partner Review Responses | ✅ Included | — | AI sentiment analysis |
| Basic Partner Analytics | ✅ Included | ✅ Extended by Spec 034 | Dedicated data warehouse |
| Full-Product UI Redesign | Existing UI baseline | ✅ Specs 018-027 | Continuous experimentation |
| Editorial Blog & Insights | ✅ Spec 016 | — | User-generated travel stories |
| Native Mobile Apps | ❌ Web-only | ❌ Web-only | iOS / Android native apps |
| Multi-Currency Checkout | Fixed booking currency | ❌ Not in current Phase 2 | Dynamic multi-currency forex |
| Shared/group tours and seat pools | Legacy assumptions to audit | Excluded; migrate safely | Requires scope amendment |
| Ticketing, QR, scanner, redemption, check-in | Legacy voucher/verification documented | Retire in A6; no new ticket features | Requires scope amendment |
| Fleet/resources/dispatch/staff scheduling | Not in target | Excluded | Requires scope amendment |
| Offers and pricing rules | Basic prices/overrides documented | C planned | Approved extensions |
| Tiered commission and settlement statements | Stripe foundation documented | F planned | Approved extensions |
| Self-billing and alternative payouts | Not established by baseline | F gated, disabled until approval | Provider/legal dependent |
| OCTO connectivity | Not authorized | Deferred; no infrastructure | Separate owner approval |
| Sponsored listings and sponsored commission | Not authorized | Deferred; no infrastructure | Separate owner approval |

---

## 20. Risk Register

| Risk Event | Severity | Likelihood | Mitigation Strategy |
|------------|:--------:|:----------:|---------------------|
| **Overbooking Race Condition** | High | Low (historical assessment) | Atomic private reservation-unit hold under row-level locking; verify PostgreSQL concurrency and manual closure. |
| **Payment Success / Booking Drop** | High | Low | Webhook reconciliation worker checks Stripe against booking states to auto-heal orphaned intents. |
| **Webhook Delivery Failure** | Medium | Low | Webhook event logging in `stripe_webhook_events` with idempotency deduplication and retry queues. |
| **Media Upload Failures** | Medium | Low | Cloudflare R2 direct uploads via signed URLs with client-side retries and validation. |
| **Search Index Drift** | Medium | Low | Laravel Scout model observers handle real-time sync; scheduled nightly full re-index job. |
| **Email Delivery Failures** | Low | Medium | Asynchronous Redis queue with 3-attempt exponential backoff; dead-letter alerting without blocking bookings. |
| **Preview Token Leakage** | Medium | Low | Cryptographically signed preview tokens bound to post slug with tight expiration timestamps. |
| **Partner Verification Fraud** | High | Low | Mandatory admin review workflow and document vetting before tour creation capabilities are enabled. |

---

## 21. Success Metrics

### Technical SLA Metrics

- **Core Web Vitals**: Lighthouse Performance ≥ 90, Accessibility ≥ 95, SEO ≥ 95 on all public pages.
- **Latency**: API response time (p95) < 500ms; Meilisearch response time < 200ms.
- **Financial Reliability**: 100% reconciliation accuracy between Stripe transactions and `financial_ledger_entries`.
- **System Uptime**: 99.9% uptime SLA across web surfaces and APIs.

### Business & Conversion Metrics

- **Booking Conversion**: Ratio of unique tour detail views converting into completed bookings.
- **Guest-to-Account Conversion**: Percentage of guest checkout users who activate full accounts post-booking.
- **Partner Onboarding Speed**: Median duration from partner registration submission to admin verification approval.
- **Content Marketing Engagement**: Blog article organic search traffic, reading completion rates, and click-throughs to related tour detail pages.

---

## 22. Glossary

| Term | Definition |
|------|------------|
| **Traveler** | Public end user searching, exploring, and purchasing tour bookings. |
| **Partner** | Verified tour operator or guide managing listings, schedules, and operations. |
| **Admin** | Platform operator utilizing the Laravel Filament control panel for governance. |
| **Booking Reference** | Unique 8-character alphanumeric identifier generated for each booking (e.g., `BK-8X9P2L`). |
| **Financial Ledger** | Append-only, immutable transaction ledger tracking all charges, refunds, and adjustments. |
| **Idempotency Key** | Client-generated unique UUID preventing duplicate transaction executions. |
| **Payment Intent** | Stripe entity representing the end-to-end lifecycle of a customer payment attempt. |
| **Sanctum Token** | Cryptographically hashed bearer API token issued by Laravel Sanctum for authenticated sessions. |
| **Scout** | Laravel Scout driver synchronizing Eloquent models with the Meilisearch full-text search index. |
| **Stripe Connect** | Stripe infrastructure used by Bookly for Express onboarding, connected-account status, destination charges, platform application fees, and payout-readiness signals. Bookly-owned settlement operations remain Spec 028. |
| **Legacy Voucher QR Code** | Historical Spec 014 verification credential; retire in A6, not a target feature. |
| **Private Reservation Unit** | One supplier-declared sellable exclusive booking, independent of participant count; not a seat or resource. |
| **Booking Confirmation** | Ordinary reservation reference/details and email; not a redeemable ticket. |
| **Self-Billing** | Supplier invoice issued on its behalf only under approved legal/tax conditions; distinct from settlement statement. |
| **Settlement** | Audited discharge/reconciliation of supplier earnings obligation; not synonymous with a Stripe transfer or bank payout. |
| **Preview Token** | Cryptographically signed token granting temporary read access to unpublished blog articles or tour drafts. |

---

*PRD v3.2.0 records the owner-directed private-tour target and preserves the historical v2.2.0 delivery baseline. The accompanying Constitution v4.1.0 and Supplier Ecosystem Master Roadmap v1.4.0 define the target for repository adoption. The documentation review synchronizes the governing plans. Formal adoption, active-spec reconciliation, migration and release verification remain pending. No implementation, CI, merge or legal/provider approval is claimed.*
