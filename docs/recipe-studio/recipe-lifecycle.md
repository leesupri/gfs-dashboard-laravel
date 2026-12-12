# Recipe lifecycle and versioning [PROPOSED]

## 1. Four separate statuses (D-05)

The brief's single list, from Draft to Archived, mixes four different things. One field holding all of them produces impossible combinations, such as "Approved" and "Pending Implementation" at once, or a project "Rejected" while another of its versions is approved. They are therefore kept apart:

| Status | Belongs to | Values |
|---|---|---|
| **Project** | `rs_projects.status` | `open`, `on_hold`, `completed`, `cancelled`, `archived` |
| **Version** | `rs_recipe_versions.status` | `draft`, `submitted`, `revision_requested`, `approved`, `rejected`, `withdrawn`, `superseded` |
| **Approval request** | `rs_approval_requests.status`, plus `current_stage` | `in_review`, `revision_requested`, `approved`, `rejected`, `withdrawn` |
| **Implementation** | `rs_implementations.status` (approved main / sub-recipe versions that map to Quinos) | `pending`, `entered`, `verified`, `discrepancy`, `not_required` |

The brief's labels map like this:
- "Under Department Review", "Under Cost Review" and "Pending Management Approval" are approval stages (`current_stage`), shown to staff with those names;
- "Pending Implementation", "Implemented" and "Implementation Verified" are implementation statuses;
- "Archived" is a project status and deletes nothing.

## 2. Version state machine

```
          edit ┌───────┐ submit (author/editor)
        ┌─────▶│ draft │────────────────────────────┐
        └──────└───────┘                            ▼
                  ▲  ▲                      ┌─────────────┐  approve last stage  ┌──────────┐ newer approved ┌────────────┐
   "new version"  │  │ withdraw (submitter) │  submitted  │─────────────────────▶│ approved │───────────────▶│ superseded │
   (copy, v+1)    │  └──────────────────────│ (immutable) │                      └──────────┘                └────────────┘
                  │                         └─────────────┘
                  │                    request revision │ reject
                  │                                     ▼
                  │               ┌────────────────────┐   ┌──────────┐
                  └───────────────│ revision_requested │   │ rejected │
                                  └────────────────────┘   └──────────┘
```

| Transition | Actor (permission) | Validations | Side effects | Audit |
|---|---|---|---|---|
| create draft | `recipeStudio.edit` | project `open` | version number = max + 1 | `version.created` |
| edit draft | `recipeStudio.edit` | status `draft`; `lock_version` matches | `lock_version` + 1 | `version.edited` (field diff summary) |
| submit | `recipeStudio.submit` | draft; all lines valid; no cycles; every required field set; a cost snapshot taken now; each line verified or an acknowledged estimate, fallback or override | status `submitted`; content locked; snapshot frozen; approval request created with a **copy of the workflow definition** | `version.submitted` with snapshot hash |
| withdraw | the submitter, or `recipeStudio.manage` | `submitted` and no stage decided yet | request `withdrawn`; version `withdrawn` | reason required |
| request revision | reviewer of the current stage | reason required | version `revision_requested`; request `revision_requested` | decision row |
| new version | `recipeStudio.edit` | source is `revision_requested`, `rejected`, `withdrawn` or `approved` | copies content into a new `draft` (v + 1) with `based_on_version_id`; **the source is never modified** | `version.created` |
| reject | reviewer of the current stage | reason required | version `rejected`; request `rejected` | decision row |
| approve stage | reviewer of the current stage | not the author, submitter or any editor of this version (§3); stage still open; snapshot hash unchanged | next stage opens, or after the last stage the version is `approved` and the request `approved` | decision row |
| supersede | system, on approval of a newer version of the same recipe | — | older approved version `superseded` (still readable and comparable) | `version.superseded` |

Any transition not listed returns HTTP 409, with the current state shown.

## 3. Rules

- **Immutability.** After submit, the version's content, its lines and its cost snapshot are read-only. This is enforced in three places:
  - the application service refuses the change;
  - an Eloquent `updating` guard on `rs_recipe_versions` and `rs_version_lines` throws unless the status is `draft`;
  - tests attempt each mutation.
- **Materiality.** Any change to an approved recipe goes through a new version and a new approval cycle. Policies may later route some changes through a shorter workflow ([Q-04](roadmap-and-decisions.md#open-questions)), for example a text-only correction to instructions.
- **Frozen evidence.** Approval decisions store the snapshot hash they approved. Implementation never edits the approval or the snapshot; it adds rows in `rs_implementations`.
- **Archiving.** A project in `archived` state is hidden from default lists. Nothing is deleted. Retention: indefinite, at least as long as the dish is sold ([Q-05](roadmap-and-decisions.md#open-questions)).
- **Who counts as an editor.** Anyone recorded in `rs_events` as having edited the version, plus its creator and submitter. None of them may approve it.

## 4. Concurrency

- **Drafts use optimistic locking.** `rs_recipe_versions.lock_version` (unsigned int) is sent with every save. The update is `UPDATE … WHERE id = ? AND lock_version = ?`; zero rows affected means 409 "Changed by NAME at HH:MM", with a reload and diff offer. Nothing is overwritten silently.
- **Line edits** are saved through the version (the whole line set, or a line patch carrying the version's `lock_version`), so two people cannot interleave line changes unnoticed.
- **Transitions** run in `DB::connection('mysql')->transaction()` and lock the request and version rows with `lockForUpdate()`. Then they re-check the status and stage.
- **Duplicate decisions** are prevented by:
  - a unique key `(approval_request_id, stage_no, staff_user_id)` on decisions;
  - a stage check inside the lock;
  - a double-submit-safe form (the button disables, and a one-time token is checked per form).

## 5. Implementation tracking (manual Quinos entry)

1. Approval of a version mapped to a Quinos item creates an `rs_implementations` row (`pending`). Concept-only or unmapped versions get `not_required`, or stay blocked under [I4](requirements.md).
2. An authorised Quinos operator (`recipeStudio.implement`) enters the recipe in Quinos **by hand** using the *Quinos Implementation Request* document. Then they mark the row `entered`, with the date and notes.
3. **Verification**, run on demand by a different person, reads the item's current Quinos recipe through the adapter and compares it with the approved version:
   - ingredient set;
   - quantities after unit conversion, with a tolerance of 0.5 % or 0.01 unit;
   - production quantity;
   - price at the chosen level.

   A match sets `verified`; otherwise `discrepancy` with a diff. Both store the read-back as evidence.
4. Only after `verified` does Menu Engineering's own Quinos-based cost reflect the change, and that happens naturally because Menu Engineering reads Quinos. Recipe Studio never changes Menu Engineering numbers.
