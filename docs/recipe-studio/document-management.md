# Documents and attachments [PROPOSED]

## 1. What exists today [CONFIRMED]

| Capability | Where | Fit |
|---|---|---|
| Browser printing with `@media print` | `resources/views/layouts/thermal.blade.php`, `reports/production-card.blade.php`, `sales/receipt.blade.php` | Good base for A4 print views; "Save as PDF" in the browser gives a PDF with no server dependency |
| Thermal ESC/POS printing | `PrintController` (port 9100) | Receipts only; not suitable for A4 documents |
| Excel | `App\Helpers\ExcelExport` (PhpSpreadsheet) | Costing sheets and comparisons as `.xlsx` |
| Server-side PDF | **None installed** | Not added in Phase 0, as the brief requires |
| Uploads | Only the printer logo (`image|mimes:png,jpg,jpeg,svg+xml|max:2048`, public disk) | Attachments need a new, private design |
| Upload size limits | Neither `docker/nginx/default.conf` nor `docker/php` sets one, so nginx's default `client_max_body_size` of **1 MB** and PHP's defaults (2 MB per file, 8 MB per POST) apply | Must be raised deliberately in Phase 5, through the normal deploy, before attachments larger than 1 MB can work |

**Recommendation ([D-09](roadmap-and-decisions.md#decision-log)):**
- Phases 2–4 use Blade **print views** (A4 `@page` rules, the brand header, a watermark through CSS) and Excel.
- Phase 5 then decides on server-side PDF, based on measured needs: archived PDFs with a hash, or emailing documents. The candidates are `dompdf` (pure PHP, limited CSS) and a headless-Chromium renderer (accurate output, but a heavy container addition on a 16 GB host shared with Zabbix).
- Nothing is installed until that decision.

## 2. The ten document types

Variants: **O** = operational (no purchase prices, costs, percentages or contribution), suitable for the kitchen. **F** = financial, which requires `recipeStudio.costs`.

| # | Document | Variants | Main content |
|---|---|---|---|
| 1 | Recipe Development Form | O, F | Header, reason, ingredients and UOM, method, yield and portion, photos; F adds the cost summary |
| 2 | Recipe Costing Sheet | F | Lines with source, date, unit cost and line cost; batch, portion, cost %, guest price; status chips; issues |
| 3 | Bulk Production Costing Sheet | F (O = production sheet) | Batch inputs, measured output, yield and basis, output unit cost, scaling table |
| 4 | Ingredient Conversion Form | O, F | Raw → usable, edible yield, conversion evidence and density |
| 5 | Sub-Recipe Specification | O, F | As 1, plus "used in" (parents and the versions they pin) |
| 6 | Modifier Costing Sheet | F | Groups and options, effects, incremental costs, configured min / default / max |
| 7 | Current vs Proposed Comparison | O (ingredients and method), F (plus costs) | Side by side with differences highlighted, using the Quinos read time |
| 8 | Recipe Approval Form | F (O when the policy allows) | Version, snapshot hash, stages with signature boxes, decision history |
| 9 | Approved Standard Recipe | O, F | The approved version only; "APPROVED" status line; superseded copies watermarked |
| 10 | Quinos Implementation Request | O plus item price | Exactly what to type into Quinos: item, recipe lines in *Quinos* recipe UOMs and quantities, production quantity, price levels; checkboxes; operator signature |

Every document carries:
- the Gundaling Farmstead branding (`config('brand')`);
- a **controlled reference** (`RSD-YYYY-NNNNNN`, from `rs_documents`) and the recipe reference with version (`RS-2027-0042 v3`);
- the generation date and time and the generating staff member;
- recipe name and code, department, ingredients and UOM, batch yield and portion, method;
- the cost summary (F only), proposed selling price, approval history, signature sections (8 and 10);
- a **watermark**: DRAFT, SUBMITTED, APPROVED or SUPERSEDED, taken from the version status at generation;
- a **QR code** linking to `/recipe-studio/documents/verify/{reference}`. That page shows *after login* whether the reference exists, its version and hash, and whether the version is still current. QR generation needs either a small library or an inline SVG encoder, decided in Phase 5 with the PDF question.

Generating a document writes a row in `rs_documents` (type, variant, version, snapshot, hash). Reprints reuse the reference only if the content hash is unchanged.

## 3. Private attachments

| Rule | Design |
|---|---|
| Storage | `local` disk (`storage/app/private`), path `recipe-studio/{project_id}/{uuid}.{ext}`, generated on the server. The user's filename is kept only in `original_name` |
| Never public | Not on the `public` disk and no symlink. The `local` disk has `'serve' => true`, which serves files only through Laravel's *signed temporary URLs*. Recipe Studio **does not issue temporary URLs**; every download goes through a controller |
| Download | `recipeStudio.attachments.download`: checks `staff.auth`, the `recipeStudio.documents` (or `index`) permission and project visibility; streams with `Content-Disposition: attachment`, a sanitised name and `X-Content-Type-Options: nosniff`; logged in `rs_events` |
| Allowed types | JPEG, PNG, WebP (photos); PDF (quotes, signed forms). Checked by extension **and** detected MIME (`mimes:` plus `mimetypes:`). SVG, HTML and Office macros are refused |
| Size | 10 MB per file, 50 files per project (configurable). Requires the server upload limits noted in §1 |
| Images | Re-encoded with GD (installed), which strips metadata and caps the longest side at 2,000 px |
| Integrity | SHA-256 stored; duplicate uploads of the same file to a project are detected |
| Deletion | Soft delete only. Files referenced by an approval decision can never be deleted. Physical removal is an administrative retention task (Q-05) |
| Backups | The `storage/app/private` volume must be included in the server's backup routine before Phase 5 goes live ([Q-13](roadmap-and-decisions.md#open-questions)) |
| Malware scanning | Not available on the host; uploads are limited to authenticated staff with permission. Accepted risk, recorded as [Q-14](roadmap-and-decisions.md#open-questions) |
