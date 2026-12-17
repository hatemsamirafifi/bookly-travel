# WebhookHandlers

<!-- EGM contract -->

## Overview

Local source and public declarations for `backend/app/Domains/Payment/Actions/WebhookHandlers`.

## Interface

- [HandleAccountUpdated.php](./HandleAccountUpdated.php#L11) declares `HandleAccountUpdated`, `HandleAccountUpdated::execute()`.
- [HandleDisputeClosed.php](./HandleDisputeClosed.php#L11) declares `HandleDisputeClosed`, `HandleDisputeClosed::execute()`.
- [HandleDisputeCreated.php](./HandleDisputeCreated.php#L11) declares `HandleDisputeCreated`, `HandleDisputeCreated::execute()`.
- [HandleInvoiceFinalized.php](./HandleInvoiceFinalized.php#L10) declares `HandleInvoiceFinalized`, `HandleInvoiceFinalized::execute()`.
- [HandleInvoicePaid.php](./HandleInvoicePaid.php) records document metadata for an exact owned invoice.
- [HandleInvoicePaymentFailed.php](./HandleInvoicePaymentFailed.php#L10) declares `HandleInvoicePaymentFailed`, `HandleInvoicePaymentFailed::execute()`.
- [HandlePaymentFailed.php](./HandlePaymentFailed.php#L11) declares `HandlePaymentFailed`, `HandlePaymentFailed::execute()`.
- [HandleRefunded.php](./HandleRefunded.php) reconciles verified refunds.

## Invariants

- Verified captures and refunds enter the durable reconciliation scanner. [Stripe financial reconciliation](../ReconcileStripeFinancialEvents.php)
- `HandlePaymentFailed::execute` applies a failure to the matching pending charge. [Failure handler](./HandlePaymentFailed.php)

## Side Effects

- Refund reconciliation records the verified amount, retains partial refunds separately, and changes the charge state when the balance has been returned. [Refund reconciliation](./HandleRefunded.php)
- Dispute handlers record the outcome against the associated payment and preserve the booking's financial disposition. [Dispute reconciliation](./HandleDisputeClosed.php)
- Paid invoice document updates and capture reconciliation use the exact owned invoice ID. [Invoice handler](./HandleInvoicePaid.php)

## Verification

- From `backend/`, run `php artisan test --configuration=phpunit.pgsql.xml` with the PostgreSQL and Meilisearch test services and environment from the CI workflow.

<!-- End EGM contract -->
