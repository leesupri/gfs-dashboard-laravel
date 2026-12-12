# Approval workflow and permissions [PROPOSED]

Recipe Studio uses the existing security model:
- `security_permissions` rows of `(staff_user_id, route_name, can_view)`;
- `StaffUser::hasAccess()`;
- the `route.permission` middleware with its `$permissionMap`;
- the grantable catalogue in `SecuritySettingController::$availableRoutes`.

There are no roles in GFS, so "Head Chef" or "Cost Control" are **assignments of staff to approval stages**, not new roles. No new authentication or role framework is added.

## 1. Permission matrix

New catalogue entries. Each is granted explicitly per staff member, and **none is granted automatically** by a migration, seeder or the feature flag.

| Permission (catalogue key) | Allows | Typical holders (business to confirm, Q-02) |
|---|---|---|
| `recipeStudio.index` | Open Recipe Studio; view recipes **without costs** (operational fields only) | Kitchen leads, chefs, operators |
| `recipeStudio.costs` | See costs, prices, cost %, contribution; financial documents | Head chef, cost control, management |
| `recipeStudio.edit` | Create projects and recipes; edit drafts; create new versions | Recipe creators |
| `recipeStudio.submit` | Submit a draft for approval; withdraw own submission | Recipe creators, supervisors |
| `recipeStudio.review` | Act on approval stages they are *assigned* to | Supervisors, head chef, cost control, management |
| `recipeStudio.manageIngredients` | Create and edit custom ingredients and quotes; maintain UOM aliases and densities (renamed in 0.1 so it cannot be confused with the `recipeStudio.ingredients.*` route names) | Purchasing / store, cost control |
| `recipeStudio.costOverride` | Choose a fallback cost source or enter a manual cost on a Quinos ingredient | Cost control |
| `recipeStudio.verifyCost` | Verify **financial** values: manual costs, supplier quotes, zero costs, purchase and package conversions (never one they entered) | Purchasing, Finance / Cost Control (Q-20, D-25) |
| `recipeStudio.verifyMeasurement` | Verify **preparation and yield measurements**: density, inventory-to-recipe and portion factors; from Phase 2 edible yield, production yield, measured output and portion size (never one they entered) | Authorised operational staff, for example head chef or production lead (Q-20, D-25) |
| `recipeStudio.documents` | Generate and print documents; upload attachments and signed forms | Creators, reviewers |
| `recipeStudio.verifySignature` | Validate an uploaded signed form against a version | Cost control, management |
| `recipeStudio.implement` | Register a manual Quinos implementation; run verification | Authorised Quinos operator |
| `recipeStudio.audit` | Read the full event history and the audit export | Auditor, management |
| `recipeStudio.manage` | Approval policies and stage assignments, archive, administrative withdraw | Administrator / GM |

Rules:
- `recipeStudio.costs` is required **in addition** to any other permission whenever money is shown. Without it, the same pages render with cost columns removed on the server (not hidden with CSS), and financial exports return 403.
- A verification is always by someone other than the person who entered the value. A financial value cannot be verified with `verifyMeasurement`, and a measurement cannot be verified with `verifyCost`.
- Holding `recipeStudio.review` does nothing by itself. The staff member must also be assigned to the current stage of that request.
- The Security Settings page groups these under one "Recipe Studio" heading.

## 2. Route naming

- **URLs:** `/recipe-studio/...`. **Names:** `recipeStudio.<area>.<action>`, camelCase like `reports.menuCostAlerts.*`.
- **Middleware:**
  - every route sits in `Route::middleware(['staff.auth', 'route.permission'])`;
  - plus a small `recipe.studio.enabled` middleware that returns 404 when the flag is off;
  - when the flag is on, the permission check still runs.
- **`$permissionMap`** maps each sub-route to the permission that guards it. Controllers then perform the **object-level** checks: stage assignment, self-approval, ownership and `costs` visibility.

| Route name (examples) | Method | Mapped permission |
|---|---|---|
| `recipeStudio.index` (dashboard) | GET | `recipeStudio.index` |
| `recipeStudio.recipes.index` / `.show` | GET | `recipeStudio.index` |
| `recipeStudio.recipes.costs` | GET (partial) | `recipeStudio.costs` |
| `recipeStudio.projects.store`, `recipeStudio.versions.update`, `recipeStudio.versions.newVersion` | POST/PUT | `recipeStudio.edit` |
| `recipeStudio.versions.submit`, `.withdraw` | POST | `recipeStudio.submit` |
| `recipeStudio.approvals.index`, `.decide` | GET/POST | `recipeStudio.review` |
| `recipeStudio.ingredients.*` (GET), `recipeStudio.units.index` | GET | `recipeStudio.index` |
| `recipeStudio.ingredients.*` (POST/PUT), `recipeStudio.units.aliases.store` | POST/PUT | `recipeStudio.manageIngredients` (Phase 1 detail: [phase-1-spec.md §8](phase-1-spec.md#8-permissions-and-access-control-phase-1)) |
| `recipeStudio.lines.override` | POST | `recipeStudio.costOverride` |
| `recipeStudio.costs.verify` | POST | `recipeStudio.verifyCost` |
| `recipeStudio.documents.*`, `recipeStudio.attachments.store`, `.download` | * | `recipeStudio.documents` (financial variants also check `costs`) |
| `recipeStudio.signatures.verify` | POST | `recipeStudio.verifySignature` |
| `recipeStudio.implementations.*` | * | `recipeStudio.implement` |
| `recipeStudio.audit.*` | GET | `recipeStudio.audit` |
| `recipeStudio.settings.*` | * | `recipeStudio.manage` |

## 3. Approval policies

- A **policy** is an ordered list of stages. Each stage has:
  - a name (for example "Department Review");
  - `required` or `optional`;
  - a quorum (default 1);
  - the assigned staff ids.
- **Policy selection** is by rules evaluated at submit, in priority order:
  - department;
  - recipe type;
  - project kind (new or revision);
  - portion-cost change above X %;
  - selling-price change;
  - estimated monthly financial impact (needs sales volume).
- A default policy catches everything else.
- **Freezing.** At submit, the chosen policy and its stages and assignees are **copied** into `rs_approval_requests.workflow_snapshot` (JSON) and the stage rows. Later setting changes do not affect requests already in flight.
- **Stage ordering** is strict: stage *n + 1* opens only when stage *n* is satisfied. Optional stages can be skipped only by a recorded decision `skipped` from an assignee, with a reason.
- **Proposed default for the first release** ([Q-01](roadmap-and-decisions.md#open-questions)): Department Review (supervisor) → Cost Review (cost control) → Management Approval (manager or GM). Revisions with a portion-cost change under 2 % and no price change may skip Management Approval, if the business agrees.
- **Self-approval is blocked on the server.** The author, the submitter and every editor of the version are excluded from every stage of that request. The check runs inside the decision transaction, not only in the view.
- **Administrative override** (for example the GM approving a stage alone) is **off**. If policy later allows it, it is a separate permission, needs a reason, and is labelled "override" in history and on documents.
- **Notifications** (Phase 4) go through the existing mail dispatcher patterns: queued and retried. During testing, `MAIL_MAILER=log` or `array` is used, so no real mail is sent.

## 4. Digital approval

Each decision row stores:
- staff id, and the staff name **as recorded at that moment**;
- decision (`approve`, `request_revision`, `reject`, `skip`) and comment (required unless approving);
- stage number and name;
- the `recipe_version_id` and the **snapshot hash** shown to the approver;
- `decided_at` (Asia/Jakarta);
- the request's IP address and user-agent hash, as audit metadata.

On screen and on documents, this reads as **"Approved in GFS Portal by NAME on DATE (stage)"**. It is never called a digital signature, e-signature or certified signature (C10).

## 5. Physical signature approval

1. A staff member with `recipeStudio.documents` prints the **Recipe Approval Form** for the submitted version. The form carries a controlled reference (`RS-2027-0042 v3 / APR-118`), the snapshot hash (short form), signature boxes for each stage and a QR code linking to the verification page (login required).
2. Signatures are collected on paper.
3. The signed scan is uploaded as an attachment of type `signed_approval_form`, recording the claimed signer and stage, the signature date and who uploaded it. **Nothing changes state.**
4. A different staff member with `recipeStudio.verifySignature` compares the scan with the exact version and reference. Then they record `valid` (with notes), which creates a decision row with `method = physical` and a link to the attachment, or `invalid` (reason required).
5. A physical decision counts for its stage like a digital one. The uploader and the validator must differ, and the validator may not be an editor of the version.
