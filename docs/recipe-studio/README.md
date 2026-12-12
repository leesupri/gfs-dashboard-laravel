# Recipe Studio (GFS Portal v1.1.0)

Recipe Studio is a planned module for controlled recipe development:
- simulation drafts imported from Quinos or created from scratch;
- versioned recipes, sub-recipes, bulk production, ingredient conversions and modifiers;
- traceable costing;
- multi-level approval;
- printable controlled documents;
- tracking of the *manual* entry of approved changes into Quinos.

**Status: Phase 0 and Phase 0.1 accepted.** Nothing usable by staff exists yet, and Recipe Studio stays disabled in production. **Phase 1 is blocked** until both of these hold:
- Q-09, Q-10 and Q-12 are recorded as PASS on production ([production-verification.md](production-verification.md), run with [operator-procedure.md](operator-procedure.md)); on 2026-12-11 Q-10 and Q-12 passed, and Q-09 is REVIEW pending a follow-up run;
- the development tester scope is confirmed ([phase-1-spec.md §8.1](phase-1-spec.md#81-development-test-accounts-q-02)).

## What exists in the code today

| Item | State |
|---|---|
| `config/recipe_studio.php` | One flag, `enabled`, read from `RECIPE_STUDIO_ENABLED`; off by default |
| `.env.example` | `RECIPE_STUDIO_ENABLED=false` with a comment |
| `tests/Feature/RecipeStudioFoundationTest.php` | Proves the flag adds no routes, navigation, permissions or tables, and grants nobody access |
| `tests/Unit/RecipeStudioVerificationScriptsTest.php` (0.1) | Proves the verification scripts only read, redact password hashes, mask account names and classify grants correctly |
| `docs/recipe-studio/verify/*.php` (0.1) | Operator scripts for the production checks; documentation, not application code |
| Routes, controllers, models, migrations, views, jobs | **None.** Deliberately not created in Phase 0 or 0.1 |

The flag is not an authorisation switch. When later phases add screens, each route will still require an explicit `recipeStudio.*` permission granted per staff member (see [approval-and-permissions.md](approval-and-permissions.md)).

## Non-negotiable boundaries

1. **Quinos is read-only.** Recipe Studio never writes to `reports_mysql` / `db_gundaling`. It creates no tables, migrations or foreign keys there. An approved recipe is entered into Quinos *by a person*; GFS only reads it back to verify.
2. **All Recipe Studio data lives in the GFS application database** (`mysql` connection), behind the existing `guardAppDatabase()` migration guard.
3. **Production Quinos is MySQL 5.0.21 (latin1).** Every query must run there; see [quinos-integration.md](quinos-integration.md#4-sql-compatibility).
4. **One costing engine.** Recipe Studio reuses and extends the Menu Engineering costing rules; it does not fork them ([costing-and-uom.md](costing-and-uom.md)).
5. **A proposal never replaces the current Menu Engineering cost** until it is implemented in Quinos and Quinos itself reports it.

## Status labels used in these documents

| Label | Meaning |
|---|---|
| **[CONFIRMED]** | Verified in this repository's code or tests |
| **[CONFIRMED-LOCAL]** | Verified read-only against the *local* Quinos copy (MariaDB 10.5.6). Production (MySQL 5.0.21) not checked |
| **[PROPOSED]** | Design decision for later phases; open to change |
| **[UNRESOLVED]** | Needs a business decision or production verification before it is built |

## Documents

| File | Contents |
|---|---|
| [requirements.md](requirements.md) | Business and functional requirements, each labelled |
| [architecture.md](architecture.md) | Repository audit, service boundaries, domain model, Menu Engineering integration, performance |
| [quinos-integration.md](quinos-integration.md) | Verified Quinos schema, read-only adapter, offline behaviour, SQL rules |
| [costing-and-uom.md](costing-and-uom.md) | Cost sources, UOM model, formulas, worked examples, yield, recursion, modifiers |
| [recipe-lifecycle.md](recipe-lifecycle.md) | Separate state machines, versioning, immutability, concurrency |
| [approval-and-permissions.md](approval-and-permissions.md) | Approval policies, digital and physical approvals, permission matrix, route names |
| [database-design.md](database-design.md) | Proposed tables, ER diagram, snapshot strategy, staged migration plan |
| [ui-ux.md](ui-ux.md) | Navigation, page specifications, wireframes |
| [document-management.md](document-management.md) | Ten document types, print/PDF assessment, private attachments |
| [testing-strategy.md](testing-strategy.md) | Existing coverage, Phase 0 tests, future test cases |
| [roadmap-and-decisions.md](roadmap-and-decisions.md) | Phases 0–7, decision log, open questions |
| [production-verification.md](production-verification.md) | Q-09, Q-10, Q-12 read-only checklist, hand-costing worksheet, sign-off (added in 0.1) |
| [operator-procedure.md](operator-procedure.md) | Exact PowerShell steps for the server operator: transfer the two scripts, run Q-10, Q-12 and Q-09, record sanitized results, clean up |
| [phase-1-spec.md](phase-1-spec.md) | Phase 1 implementation specification and entry criteria (added in 0.1) |
| [verify/](verify/) | Read-only operator scripts: `quinos-readonly-check.php` (Q-10, Q-12) and `q09-hand-costing.php` (Q-09). Not part of the application; nothing loads them |

The spec suggested 14 files. Approval and permissions share one file, and so do roadmap and decision log, because each pair would otherwise repeat the other.

## Turning it on (later phases only)

1. Deploy a release that contains Recipe Studio routes (Phase 2 or later) with `deploy-update.ps1`, following [opcache-deployment.md](../opcache-deployment.md). `.env` changes go through `-ConfigOnly`.
2. Set `RECIPE_STUDIO_ENABLED=true`.
3. An administrator grants `recipeStudio.*` permissions to named staff in Security Settings.

Steps 2 and 3 are independent. Neither grants access without the other.
