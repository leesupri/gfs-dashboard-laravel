# Future requirements (headline level)

The direction agreed in Phase 6E.3A. These are requirements to design from, not a design. The implementation architecture and the mobile plan are written when the project is approved.

## Platform

- **Laravel is the authoritative backend.** Counts, approvals, permissions and the audit trail live in the portal. The app stores nothing as final.
- **Flutter app for Android and iOS.** One code base for both platforms.
- **Versioned API** (for example `/api/v1/...`), so a later app version can change the contract without breaking installed ones.
- **Quinos stays read-only.** Items, units and warehouses are read from Quinos. Nothing is written back to it.

## Access

- **Secure token authentication.** Tokens are stored hashed, expire, are tied to a named device, and can be revoked by an administrator. Signing out on one device does not affect another.
- **Warehouse permissions.** A counter sees and counts only the warehouses they are assigned to. Reviewing and approving are separate permissions.
- Deactivating an account, or removing a permission, takes effect on the next request.

## Counting

- **Daily, weekly and monthly counts**, each with its own item list (for example a short daily list of high-value items and a full monthly count).
- **Blind counting.** The counter does not see the expected quantity until the count is submitted.
- **Offline drafts.** A count can be taken without a connection and kept on the device as a draft. It is sent when the connection returns, and a draft sent twice is saved once.
- **Submission, review and approval.** A submitted count is locked for the counter. A reviewer compares it with the expected stock, can send it back with a reason, and an approver approves it. Each step is audited with who and when.

## Not decided yet

- Whether the web Stock Counts pages are kept, merged into the new review screens, or retired.
- Variance thresholds that need a second count or a manager's approval.
- Barcode scanning, photos and units of measure on the device.
- Reporting on completed counts.
