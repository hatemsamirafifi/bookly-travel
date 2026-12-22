# B6 deferred scope register

| Item | Owner or prerequisite | B6 boundary |
|---|---|---|
| Reconciled earnings, commissions and adjustments, holds, payable and paid balances, transfer and payout history, settlement statements | Spec 028 and Phase F | Use customer payments, completed refunds and readiness only. A capability flag or destination routing supplies no bank payout evidence. |
| Configurable cancellation policies, refund initiation, refund quotes, bulk disruptions | Spec 029 | Read existing commands, observations and completed effects. Support requests never change eligibility or money. |
| Supplier organization membership, staff and manager grants, delegated finance/reporting | Spec 031 and Phase E | Eligible supplier owners only. Existing restricted credentials gain no B6 permissions by default. |
| Supplier CSV/PDF/Excel exports, FX, cross-currency aggregation, self-billing, alternative payout methods | Separate reporting, finance, and applicable legal/provider approvals | Per-currency read views only. |
| Legacy financial-summary mixed-currency fields | Separate compatibility decision | Keep response contract intact. B6 uses independent routes. Possible remediation is a versioned response or separately approved coordinated client migration, with consumer inventory, deprecation and compatibility tests. |
| Support attachments, replies, reopening, email, traveler access, account-only requests | Future support policy approval | Booking-linked plain text request with open/resolved status, audited staff assignment and optional new follow-up. |
| Automated text redaction or deletion | Formal privacy and operational retention approval | Document 12 months after closure, legal holds, disputes and audit policy. Keep destructive automation disabled. |
| Live Stripe, production deployment/configuration and Gate A | Separate authorization and external readiness | Local deterministic and separately approved test environments only. Gate A remains **NO-GO**. |

Parallel financial ledgers, commission, payment, settlement or payout engines and a separate support platform are outside the B6 architecture.

Preserve technical debt [#49](https://github.com/hatemsamirafifi/bookly-travel/issues/49) (Filament search), [#50](https://github.com/hatemsamirafifi/bookly-travel/issues/50) (mobile hydration), [#51](https://github.com/hatemsamirafifi/bookly-travel/issues/51) (lint warning), and [#52](https://github.com/hatemsamirafifi/bookly-travel/issues/52) (PHP 8.5 warning). Also preserve [#53](https://github.com/hatemsamirafifi/bookly-travel/issues/53) (financial recovery retry and quarantine) and [#54](https://github.com/hatemsamirafifi/bookly-travel/issues/54) (Italian blog localization). These are separately tracked from the approved B6 scope. No issue directly blocks the approved scope on the review evidence. A failure of a required candidate gate, including a reproduction of #50, requires evidence, disposition and a passing gate before acceptance. Unrelated fixes remain separate.
