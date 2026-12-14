# GFS Portal

**GFS Portal** (Gundaling Farmstead Portal): Integrated Business Management & Intelligence for **Gundaling Farmstead**, designed and developed in-house. Built on Laravel 12. Provides real-time sales analytics, cost monitoring, production tracking, purchasing, inventory, and a staff helpdesk, all sourced from the Quinos POS database (read-only).

* Public address: `https://portal.pimsgundaling.com` (Cloudflare Tunnel, HTTPS). LAN: `http://<server LAN IP>:8090` (plain HTTP).
* Names shown in the app, e-mails, print layouts and exports come from `config/brand.php`.
* Version **1.1.3**, set in `config/brand.php` (`version`), the single source of truth. Changes: [CHANGELOG.md](CHANGELOG.md).

---

## Tech Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 12 / PHP 8.2+ |
| Frontend | Alpine.js v3, Tailwind CSS (via Vite) |
| Charts | Chart.js 4.4.4 (CDN) |
| Excel export | PhpOffice/PhpSpreadsheet v5.7 |
| Log viewer | opcodesio/log-viewer v3 |
| Mail | Office 365 SMTP (smtp.office365.com) |
| Database (app) | MySQL — `db_gfs_dashboard` |
| Database (reports) | MySQL — `db_gundaling` (POS, read-only) |
| Timezone | Asia/Jakarta (WIB) |

---

## Requirements

- PHP 8.2+ with extensions: `pdo_mysql`, `mbstring`, `gd`, `zip`, `openssl`
- MySQL 8.0+
- Node.js 18+ / npm
- Composer 2

---

## Installation

### 1. Clone and install dependencies

```bash
git clone <repo-url> gfs-dashboard-laravel
cd gfs-dashboard-laravel
composer install
npm install
```

### 2. Environment configuration

```bash
cp .env.example .env
php artisan key:generate    # NEW install only: never on an existing install (signs everyone out, breaks encrypted data)
```

Edit `.env` — see [Environment Variables](#environment-variables) below.

### 3. Migrate the app database

```bash
php artisan migrate
```

### 4. Build frontend assets

```bash
npm run build
# or for development:
npm run dev
```

### 5. Start the server

```bash
php artisan serve
```

### 6. Set up the scheduler (production)

Add to crontab:

```
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

### Docker deployment (Windows server)

The server runs the Docker Compose stack in `docker-compose.yml`:
* `gfs_app` (PHP-FPM);
* `gfs_nginx` on port 8090;
* `gfs_mysql`, the app database, on volume `gfs_mysql_data`, reachable from the host only via 127.0.0.1:3307;
* `gfs_scheduler`, which runs `docker/php/scheduler.sh` (one `schedule:run` per minute).

Credentials come only from the protected `.env`; none are written in tracked files. Use the PowerShell scripts:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1 -Fetch   # read-only checks
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1             # dry run
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply      # backup, scheduler stopped, maintenance mode, update, caches, PHP-FPM restart, checks, reopen
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly   # after every .env edit (no code update)
powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -To <commit>   # dry run of a secure rollback (keeps the current Docker/security files; refuses targets that would change the Quinos connection settings)
powershell -ExecutionPolicy Bypass -File scripts\test-backup-restore.ps1        # restores the newest backup into a disposable container
```

**OPcache in production:** `opcache.validate_timestamps=0` with 256 MB (`docker/php/opcache.ini`), because file checks on the Windows bind mount caused periodic ~4 s responses. Changed PHP files and Laravel caches therefore take effect only after PHP-FPM restarts. The deploy scripts stop the scheduler, put the site in maintenance mode, build the config/route/view caches once as `www-data` (shared by `gfs_app` and `gfs_scheduler`), recreate `gfs_app`, reload nginx, check the running PHP-FPM, warm OPcache up and test `/login` before reopening. Never `git pull`, `config:cache` or `config:clear` on the server without them. After an `.env` edit run `deploy-update.ps1 -Apply -ConfigOnly`. Development keeps automatic file checks. The Quinos connection's production compatibility values live in `.env` ([docs/quinos-connection.md](docs/quinos-connection.md); section 4 there moves an older hand-edited `config/database.php` into `.env` before the first update). Verification and rollback: [docs/opcache-deployment.md](docs/opcache-deployment.md).

**HTTPS through the Cloudflare Tunnel** and plain HTTP on the LAN work side by side, on two Nginx listeners: LAN on `8090` (forwarding headers removed) and the tunnel origin on `127.0.0.1:8091` only (cloudflared must point there). Laravel trusts `X-Forwarded-Proto`/`X-Forwarded-For` only on tunnel requests from the Docker gateway (`TRUSTED_PROXIES`, default `172.19.0.1`). Cookies are Secure on HTTPS only, and e-mail links use `APP_URL`. LAN HTTP is unencrypted. Settings, deployment, checks and rollback: [docs/https-cloudflare.md](docs/https-cloudflare.md).

These are covered in [docs/report-cache.md](docs/report-cache.md): section 5.3 (final Phase 2.3 scope), section 5.2 (Phase 2.3 readiness, verification, secure rollback, pilot) and section 5.0 (credential rotation, backups, resources).

**Monitoring** is built in and needs no external service: Settings → Report Cache Management → **System Health**, plus `php artisan reports:cache-status --json` (generic JSON health output) and `php artisan reports:cache-preflight` (read-only checks). Section 4c of the doc lists the keys and when to act. The app has no Zabbix integration. The standalone Zabbix on port 8080 is a separate system and is not touched; the app stays on port 8090. Never run `docker compose down -v`: it deletes the app database volume. Never run `php artisan key:generate` on a live install.

---

## Environment Variables

```dotenv
# APP_NAME also names the session cookie and cache prefix: changing it on a live install signs
# everyone out once. The displayed branding comes from config/brand.php, not from APP_NAME.
APP_NAME="GFS Portal"
APP_URL=http://127.0.0.1:8000

# App database (read/write)
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=db_gfs_dashboard
DB_USERNAME=gfs_app
DB_PASSWORD=<password>

# POS reporting database (read-only)
DB_REPORTS_HOST=127.0.0.1
DB_REPORTS_PORT=3306
DB_REPORTS_DATABASE=db_gundaling
DB_REPORTS_USERNAME=gfs_read
DB_REPORTS_PASSWORD=<password>
# Quinos compatibility (defaults = development, MySQL 5.7 utf8mb4). Production Quinos is
# MySQL 5.0.21 with latin1: latin1 / latin1_swedish_ci / false / true.
DB_REPORTS_CHARSET=utf8mb4
DB_REPORTS_COLLATION=utf8mb4_unicode_ci
DB_REPORTS_STRICT=true
DB_REPORTS_EMULATE_PREPARES=false

# Mail — Office 365. MAIL_MAILER=graph sends through Microsoft Graph (docs/microsoft-graph-mail.md);
# MAIL_MAILER=smtp uses the SMTP settings below. No automatic fallback between the two. SMTP AUTH is
# blocked by Security Defaults: switching back to smtp does not guarantee delivery.
# Replies go to MAIL_REPLY_TO_ADDRESS (default support@pimsgundaling.com) unless an e-mail sets its own.
MAIL_MAILER=smtp
MAIL_HOST=smtp.office365.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=noreply@pimsgundaling.com
MAIL_PASSWORD=<password>
MAIL_FROM_ADDRESS=noreply@pimsgundaling.com
MAIL_FROM_NAME="PIMS Gundaling"
# Microsoft Graph (MAIL_MAILER=graph): app registration with the Mail.Send application permission,
# limited to the sender mailbox by the Exchange application RBAC scope. MAIL_FROM_ADDRESS must equal GRAPH_MAIL_SENDER.
GRAPH_MAIL_TENANT_ID=<tenant id>
GRAPH_MAIL_CLIENT_ID=<client id>
GRAPH_MAIL_CLIENT_SECRET=<client secret>
GRAPH_MAIL_SENDER=noreply@pimsgundaling.com
GRAPH_MAIL_CONNECT_TIMEOUT=10
GRAPH_MAIL_TIMEOUT=30

# Helpdesk: copy of every new ticket goes to this address
SUPPORT_NOTIFY_EMAIL=support@pimsgundaling.com

# Daily cost alert (comma-separated for multiple recipients)
COST_ALERT_EMAIL=support@pimsgundaling.com
COST_THRESHOLD=45          # overall day cost % that triggers alert
ITEM_COST_THRESHOLD=95     # per-item cost % listed in alert email
```

The three `COST_*` values are only fallbacks: values saved in **Settings → Cost Alert** win. They are read through `config/cost_alert.php` (`config('cost_alert.*')`), so they keep working after `php artisan config:cache`; application code never calls `env()` outside `config/`. When `ITEM_COST_THRESHOLD` is not set, the daily check uses 95 and the settings page shows 80.

---

## Database Architecture

Two separate MySQL connections are used:

| Connection key | Database | Purpose |
|---|---|---|
| `mysql` (default) | `db_gfs_dashboard` | App data: staff, tickets, page logs, cache, jobs |
| `reports_mysql` | `db_gundaling` | POS data: orders, inventory, production (read-only) |

All report controllers query `reports_mysql`. The app database is managed by Laravel migrations.

Sales, Summary Sales (v1.1.2) and the Dashboard (v1.1.3) read the Quinos base tables rather than the Quinos views, and bound every period by the indexed `tbl_sales.dateIndex`. Read by date, the views took seconds whatever the period. Sales payments (Paid Total, Diff, payment cards, receipts) are the bill's recorded payment lines: received minus change, voided payments excluded (`app/Services/Reports/SalesPayments.php`). Measurements, payment rules, reconciliation and production checks: [docs/report-performance.md](docs/report-performance.md).

The Quinos connection's charset, collation, strict mode and prepare emulation come from `DB_REPORTS_CHARSET`, `DB_REPORTS_COLLATION`, `DB_REPORTS_STRICT` and `DB_REPORTS_EMULATE_PREPARES`. The defaults suit development (MySQL 5.7, utf8mb4). Production Quinos (MySQL 5.0.21, latin1) needs the values listed in `.env.example`. These settings never affect the app database. Values, verification and the one-time sync of the production working tree: [docs/quinos-connection.md](docs/quinos-connection.md).

---

## Authentication & Security

The app uses **session-based staff authentication** — not Laravel's built-in Auth system.

- Login at `/login`: layered throttling per username, per username + verified IP, per verified IP and per shared LAN source (`config/auth.php` → `login_throttle`; docs/https-cloudflare.md section 4)
- Session stores `staff_user_id`; middleware `StaffAuth` validates it on every request
- Logout via `POST /logout`
- Passwords are bcrypt-hashed; change password at `/settings/change-password`
- Route-level access is controlled by `CheckRoutePermission` middleware
- Permission assignments are managed in `/settings/security`
- Log Viewer (`/log-viewer`) is gated behind the `log-viewer.index` permission

### Staff roles & permissions

Staff users are managed in `/settings/staff`. Each user has a set of named permissions mapped to route groups. New users have no permissions until explicitly granted.

---

## Navigation

Each staff member can choose how the menu looks on their own device: **user menu (top right) → Navigation appearance**. The choice changes presentation only. Every layout shows the same menu, built from the staff member's permissions, and route permissions are still checked on every request.

**Desktop and tablet (768 px and wider).** The menu button (☰) in the header is present in every layout.

| Layout | Behaviour | Menu button |
|---|---|---|
| Docked (default) | Sidebar beside the page, as before v1.1.0 | Collapses to icons / expands |
| Overlay | Sidebar slides over the page with a backdrop | Opens / closes |
| Push | Sidebar moves the page aside | Hides / shows |
| Reveal | Page slides aside to reveal the menu behind it | Opens / closes |
| Icon rail | Icons with tooltips | Opens the full menu over the page |
| Expanding | Icons that open on hover or click (setting), with a pin to keep it open | Opens / closes, or unpins |
| Floating | Detached rounded panel | Collapses to icons / expands |

**Organisation:** Grouped (default, all sections open), Accordion (one section open at a time; open sections are remembered) or Two-level (sections, then the pages of one section).

**Phones (narrower than 768 px):**

- **Drawer** (default): the menu button opens the menu from the left.
- **Bottom bar** or **Floating pill**: Home plus up to three permitted pages, and **More**, which opens the full menu as a sheet. Settings and support pages are never shortcuts. Bar labels may be shortened (for example *Prod Sum*); the full menu name stays the accessible name and tooltip. The bar sits above a compact footer at the bottom of the screen; page content scrolls above both.

The panel also has **Motion** (turn animations off). The operating system's *reduce motion* setting is always honoured.

**Large screens.** Sidebar widths stay fixed; the Welcome page grid adds columns as space allows, up to 6 (QHD 2560×1440 at 100 % Windows scaling: 6; at 125 %: 5–6; at 150 %: 4–5, depending on the layout).

### Where preferences are stored

- In the browser's `localStorage`, under `gfs-nav:v1:<hash>`, one entry per staff member per browser. The hash is derived from the staff ID and `APP_KEY`, so the ID is not shown and staff sharing a device keep separate settings.
- Nothing is stored on the server: no database table, no migration. A preference does not follow the staff member to another device or browser.
- Values are checked when the page loads. Anything missing, unknown or unreadable falls back to the default: Docked, Grouped, Drawer, motion on.
- Changing the layout does not reload the page or the report, and runs no queries.

### Resetting

- **Staff:** user menu → Navigation appearance → **Reset to default**.
- **Support, for one browser:** clear the site data for the portal (browser settings → site data / cookies for the portal address), or delete the `gfs-nav:v1:…` keys in the browser's developer tools (Application → Local Storage). Clearing site data also signs the staff member out and resets the light/dark theme.
- Rotating `APP_KEY` changes every key, so all staff return to the default layout. Their old entries are ignored.

### For developers

- Menu source: `app/Services/Navigation/NavigationMenu.php` (groups, settings, phone shortcuts, short labels, preference defaults). Sidebar, phone bars and tooltips all render from it.
- Views: `resources/views/partials/sidebar.blade.php` and `resources/views/partials/navigation/`; behaviour: `resources/js/navigation.js`; styles: `resources/css/navigation.css`.
- The inline `prepaint` script applies the saved layout before the first paint, so pages do not flash the default layout.
- Tests: `tests/Feature/NavigationTest.php`.

---

## Reports

All reports support **date range filtering** and **Excel export** (`.xlsx`). Reports query the read-only POS database.

### Sales Operations

| Report | Route | Description |
|---|---|---|
| Sales Transactions | `/sales` | All invoices with receipt viewer and line-item detail |
| Item Sales | `/item-sales` | Sales grouped by item, department, and category |
| Summary Sales | `/summary-sales` | Daily/period revenue and covers summary |
| No Sales | `/no-sales` | Days or sessions with zero sales |
| Void Report | `/reports/void` | All voided transactions |
| No-Sales Receipt Detail | `/reports/no-sales-receipt-detail` | Receipt-level breakdown for no-sale sessions |

### Daily Reports

| Report | Route | Description |
|---|---|---|
| Daily Category | `/reports/daily-category` | Revenue by category per day |
| Daily Hour | `/reports/daily-hour` | Hourly sales breakdown |
| Cashier Shift | `/reports/cashier-shift` | Shift-level sales by cashier |
| Opening Day | `/reports/opening-day` | Opening and closing times per outlet per day |

### Menu & Recipes

| Report | Route | Description |
|---|---|---|
| Recipe Report | `/reports/recipe` | Full recipe cost breakdown by item |
| Recipe Board | `/reports/recipe-board` | Plated recipe view for kitchen reference |
| Order Board | `/reports/order-board` | Live order board grouped by department |
| Market List | `/reports/market-list` | Purchasing list derived from recipes and quantities |
| Menu Engineering | `/reports/item-engineering` | Recipe cost, margin, contribution and Star/Plowhorse/Puzzle/Dog per item, with cost alert badges |
| Menu Cost Alerts | `/reports/menu-cost-alerts` | History and follow-up of menu cost alerts (see below) |

### Production

| Report | Route | Description |
|---|---|---|
| Production Summary | `/reports/production-summary` | Batch production totals by item |
| Production Card | `/reports/production-card` | Individual batch/production card detail |

### Purchasing

| Report | Route | Description |
|---|---|---|
| Purchase Summary | `/reports/purchase-summary` | Purchase totals by supplier and category |
| Purchase Detail | `/reports/purchase-detail` | Line-item purchase transactions |
| Purchase Detail by Partner | `/reports/purchase-detail-partner` | Purchases filtered by supplier/partner |

### Inventory

| Report | Route | Description |
|---|---|---|
| Consumption (Warehouse) | `/reports/consumption-warehouse` | Ingredient consumption from warehouse issues |
| Consumption (Invoice Detail) | `/reports/consumption-detail-invoice` | Consumption broken down by invoice |
| Physical Stock Count | `/reports/physical-stock-count-summary` | Stocktake results vs. system quantities |
| Transfer Detail | `/reports/transfer-detail` | Inter-outlet/warehouse stock transfers |
| Waste Summary | `/reports/waste-summary` | Recorded waste by item and department |

### Analytics

| Report | Route | Description |
|---|---|---|
| Sales Forecast | `/reports/sales-forecast` | Time-series forecast using historical moving average |

---

## Dashboard

Route: `/dashboard`

Displays KPI cards (revenue, covers, average spend, orders), a daily sales trend chart, hourly sales distribution, breakdown by department and category, payment method split, and outlet comparison — all for the selected date range via Chart.js 4.4.4.

---

## Helpdesk / Ticketing System

Anyone (including guests) can submit a support ticket. Staff manage tickets from the internal portal.

### Public (no login required)

| Action | Route |
|---|---|
| Submit a ticket | `GET/POST /tickets/create` |
| Check ticket status by reference number | `GET/POST /tickets/status` |

### Internal staff portal (requires permission)

| Action | Route |
|---|---|
| Ticket list | `/support/tickets` |
| Ticket detail + reply | `/support/tickets/{id}` |
| Update status | `PATCH /support/tickets/{id}/status` |
| Assign to staff member | `PATCH /support/tickets/{id}/assign` |

**Email notifications sent:**

- To `SUPPORT_NOTIFY_EMAIL` when a new ticket is submitted
- To the assigned staff member when a ticket is assigned to them
- To the ticket submitter (if email provided) when a reply is posted

---

## Daily Cost Alert System

An automated artisan command checks whether the End of Day (EOD) has been closed and, if the overall food cost percentage exceeds the configured threshold, sends an alert email.

**Schedule:** every 30 minutes between 18:00–23:59 WIB.

**Logic:**

1. Check cache — if alert already sent today, stop.
2. Query `tbl_daily_procedures` — if EOD not yet closed, stop.
3. Calculate `SUM(quantity × unitCost) / SUM(quantity × unitPrice) × 100` from `v_order_index`.
4. If cost % ≤ threshold, mark as done, stop.
5. Find all items where cost % > `ITEM_COST_THRESHOLD`, ordered worst first.
6. Send alert email to `COST_ALERT_EMAIL` with KPI summary and item table.
7. Cache result to prevent duplicate sends.

**Manual usage:**

```bash
# Check today
php artisan cost:check-daily

# Check a specific date
php artisan cost:check-daily --date=2026-05-30

# Force resend even if already sent today
php artisan cost:check-daily --force
```

---

## Menu Engineering Cost Alerts

Flags menu items whose **current calculated recipe cost** is too high compared with the selling price (default warning 45 %, high 60 %, critical when cost exceeds price; incomplete recipes are data issues, never zero cost). Staff can send single or batch alerts from the Menu Engineering page to configured recipient groups, then acknowledge, review and resolve them. Optional daily and weekly digests, cost-increase detection and cost snapshots are available.

- **E-mail delivery is a separate master switch, off by default**: until it is switched on in Settings → Menu Cost Alerts, alerts can be created and saved as drafts but nothing is e-mailed (manual, scheduled, retries, reminders).
- These alert thresholds are separate from the report's Cost % target (35 %), which only colours the report.
- **Verified costs only**: a recipe is verified only when every ingredient at every sub-recipe level has a cost. Incomplete recipes show a partial cost and the reason (path, item, suggested department) and get no cost %, margin, contribution or class; they appear as data issues. Items without a recipe show a reference cost only.
- An address in several chosen recipient groups receives one e-mail; the send confirmation lists the final recipients.
- Every automatic feature is **off by default**; new permissions (`reports.menuCostAlerts*`, `settings.menuCostAlert*`) are not granted to anyone automatically.
- Independent of the Daily Cost Alert above, which is unchanged.
- All data is stored in the app database; Quinos is read only. Scheduled runs use the Smart Report Cache protections (no heavy work 08:30–18:00 WIB).

Full guide (thresholds, scheduling, permissions, deployment, limitations): [docs/menu-cost-alerts.md](docs/menu-cost-alerts.md).

---

## Activity Logging

Every authenticated page visit is logged to the `user_page_logs` table via `LogPageVisit` terminable middleware. Logs include staff user ID, route name, URL, HTTP method, status code, IP address, and timestamp.

Page log viewer available to admins at `/settings/page-logs`.

---

## Settings

| Page | Route | Description |
|---|---|---|
| Staff management | `/settings/staff` | Create, edit, and deactivate staff accounts |
| Security / permissions | `/settings/security` | Grant and revoke route permissions per staff member |
| Change password | `/settings/change-password` | Self-service password change (all authenticated users) |
| Page activity log | `/settings/page-logs` | View page visit history (admin permission required) |
| Menu cost alerts | `/settings/menu-cost-alert` | Cost thresholds and policies, e-mail delivery and automatic alerts (all off by default) |
| Menu cost alert recipients | `/settings/menu-cost-alert/recipients` | Recipient groups and addresses for menu cost alerts |
| Log viewer | `/log-viewer` | Laravel application log viewer (admin permission required) |

---

## Artisan Commands

```bash
# Daily cost check (usually run by scheduler)
php artisan cost:check-daily [--date=YYYY-MM-DD] [--force]

# Menu cost alerts: retries, snapshots, digests (scheduler, every 10 min; idle while switched off)
php artisan menu-cost:run [--dry-run] [--force]

# Microsoft Graph mail check: --dry-run (no network), --check-token (token only, no e-mail),
# --to=address [--yes] sends ONE test e-mail; HTTP 202 = accepted for processing, not delivered
php artisan mail:graph-test [--dry-run] [--check-token] [--to=address] [--yes]

# Docker production: never run config/route/view cache or clear commands by hand. OPcache
# keeps the old compiled files (validate_timestamps=0), so every cache change needs a PHP-FPM
# restart in maintenance mode. The deploy scripts do this after every code update; after an
# .env edit run:  scripts\deploy-update.ps1 -Apply -ConfigOnly   (docs/opcache-deployment.md)
#
# Development PC only (no caches; no stored data is removed):
php artisan config:clear
php artisan view:clear
php artisan route:clear
#
# NEVER run cache:clear or optimize:clear (optimize:clear runs cache:clear). They empty the
# shared database cache store: Smart Report Cache entries, login throttle counters, the
# Daily Cost Alert once-per-day guard and the scheduler's overlap locks.

# Migrations
php artisan migrate
php artisan migrate:status

# Run scheduler manually (for testing)
php artisan schedule:run
```

---

## Global Toast Notifications

Flash any of these from a controller redirect and the notification appears automatically:

```php
return redirect()->back()->with('success', 'Saved successfully.');
return redirect()->back()->with('error', 'Something went wrong.');
return redirect()->back()->with('warning', 'Please review before continuing.');
return redirect()->back()->with('info', 'Record updated.');
```

JavaScript API also available in the browser console:

```js
window.toast.success('Done!');
window.toast.error('Failed.');
window.toast.warning('Check this.');
window.toast.info('FYI.');
```

---

## Default Login

| Field | Value |
|---|---|
| Username | `admin` |
| Password | `admin123` |

Change the admin password immediately after first login via `/settings/change-password`. `php artisan reports:cache-preflight` reports an `admin` account that still accepts this password (FAIL in production while the account is active).

---

## License

Internal proprietary software — Gundaling Farmstead / PIMS. Not for redistribution.

© Gundaling Farmstead. All rights reserved. Designed & Developed In-House by Gundaling Farmstead.
