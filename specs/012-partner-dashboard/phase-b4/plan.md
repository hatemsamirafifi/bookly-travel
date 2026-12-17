# B4 implementation plan

Continue Spec 012 on `codex/phase-b4-booking-messaging` from `5cba540029bbf96cf0d79a7324d86708d7282c45`. The repository allocates Spec 035 to Admin 2.0 and reserves 018–034 in the existing roadmap. B4 follows the B1/B2 and B3 subphase layout without taking a new number.

[Scope and permission matrix](spec.md), [data model](data-model.md), [API contracts](contracts.md), [retention and threats](retention-and-threats.md) and [task plan](tasks.md) govern this continuation.

Use Laravel 11, Sanctum, PostgreSQL, Filament and the current Next/next-intl shell. Keep all supported work inside the existing app and notification architecture. Commit additive schema/domain, authorization/API, UI, verified tests and documentation independently. Keep existing public booking and SEO behavior, immutable purchased terms and locale contracts. Use synthetic disposable PostgreSQL, Redis/mail resources as applicable, no provider calls. Record local, CI, staging, commercial and release outcomes independently. Gate A and production remain NO-GO.

The exact checkpoint passed GitHub [Tests](https://github.com/hatemsamirafifi/bookly-travel/actions/runs/47718720970) and [Lighthouse](https://github.com/hatemsamirafifi/bookly-travel/actions/runs/47718720960) using merge `2e40f1a1dff14f986c5d5d8e499c7d3907337c5a` and tree `f9b379d2052b7898c5ff17972dec35498caa8caf`. Missing or failed checkpoint evidence blocks B4. B4 changes stay local. The project constitution's isolation, proper financial ownership, multilingual delivery and verified precedent gates apply.
