# Santa Fe Beach Club — Refund System Guide

## Overview

The refund system supports **multi-payment bookings** (e.g., 50% downpayment + remaining balance), **Philippine time (`Asia/Manila`) cancellation deadline snapshots**, **PayMongo Dashboard refund verification with failure recovery and timeout reconciliation**, and **secure manual GCash transfers** with expiring single-use links, booking-email OTP verification, private receipt storage, and guest receipt confirmation.

All core refund calculations, lifecycle transitions, concurrency locks, and notification deduplication are centralized in `backend/services/refund_service.php`.

---

## Refund Lifecycle & Server-Enforced Statuses

| Status | Meaning |
|---|---|
| `requested` | Guest or staff submitted a refund request; awaiting administrator review |
| `approved` | Administrator approved the refund; ready for PayMongo or Manual GCash processing |
| `rejected` | Request declined or approval revoked before processing (reason shown to guest) |
| `awaiting_guest_details` | Manual GCash selected; secure 48-hour link sent for email OTP + GCash account entry |
| `details_submitted` | Guest verified email and submitted GCash account details; ready for transfer |
| `processing` | PayMongo refund recorded and currently pending/processing at PayMongo |
| `partially_refunded` | At least one payment item succeeded while remaining payment item(s) are still pending/failed |
| `failed` | Confirmed PayMongo processing failure; payment stays `verified` and item is recoverable |
| `completed` | All required payment refund items succeeded; payments marked `refunded` and booking marked `Cancelled` |

Valid transitions are enforced server-side inside transactions with `SELECT ... FOR UPDATE` row locks. Database locks are never held during external PayMongo HTTP calls.

---

## Cancellation Policy & Eligibility

Evaluated in **Philippine Time (`Asia/Manila`)** using `sf_get_cancellation_policy()` and `sf_refund_evaluate_policy()`:

| Stay Duration | Advance Notice Required (before 2:00 PM check-in) | Eligible Refund |
|---|---|---|
| 1–3 nights | 48 hours | 100% |
| 4–6 nights | 5 days (120 hours) | 100% |
| 7+ nights | 7 days (168 hours) | 100% |
| At or after deadline | Outside policy | 0% |

- Manage Booking and existing cancellation links share the verified review in `refund_request_controller.php`. The guest must confirm the current estimate. Only staff can submit through the separate refund API.
- The refund service locks the booking and payments and checks the review again. It saves the cancellation, policy snapshot and any requested refund together. The snapshot includes `cancelled_at`, `cancellation_policy_name`, `cancellation_deadline_at` and `cancellation_refund_percentage`. Guest emails follow commit.
- Guests track progress at `my_booking#refund`. An expired session requires Manage Booking verification. Approval still requires a separate payout.
- If a guest cancels before the deadline and submits a refund request later (even after the deadline has passed), eligibility is preserved from the server-recorded cancellation snapshot.
- Checked-in and checked-out bookings cannot request refunds.

---

## Multi-Payment & Failure Recovery

- **All eligible verified payments** for a booking are retrieved and converted to integer centavos to avoid floating-point drift.
- Previously refunded amounts are deducted so total refunds never exceed total eligible payments.
- Each eligible payment is tracked independently in `refund_request_items`.
- **PayMongo verification (`process_paymongo` / `sync_paymongo` / `retry_paymongo`)**:
  - Verifies exact `id`, `payment_id`, `amount` (centavos), `currency = PHP`, and `status` directly with PayMongo (`PayMongoService::retrieveRefund`).
  - Prevents duplicate `provider_refund_id` values via unique index and application checks.
  - **Network timeouts** set `reconciliation_required = 1` and block retrying with a new refund ID until the previous transaction is reconciled.
  - **Confirmed failures** transition the item (and parent request when no items succeeded) to `failed`, record `failure_reason`, and keep the payment `verified`.
  - **Partial success** transitions the parent request to `partially_refunded`; retrying only processes the remaining failed/pending item(s) and never refunds succeeded items twice.

---

## Manual GCash Refunds

- Preserves expiring 48-hour single-use links, booking-email 6-digit OTP verification (with rate limits, attempt lockouts, and admin reset), ownership confirmation, private receipt storage (`storage/receipts/`), and separate guest receipt confirmation (`refund_confirmation.php`).
- Enforces payment-method restrictions across all eligible payments (PayMongo card / non-GCash payments must return to their original source).
- Prevents overwriting already-submitted guest GCash details during processing.
- Rejects duplicate GCash transfer references before committing.
- Masks GCash mobile numbers in guest views and admin summaries (with explicit reveal toggle in the transfer modal).

---

## Database Migrations

Run pending migrations from the CLI (never from HTTP requests):

```bash
php backend/scripts/migrate.php
```

Key migration added:
- `backend/database/migrations/202612210002_refund_system_overhaul.php` (backward-compatible, idempotent, MySQL/MariaDB & TiDB compatible)
  - Adds cancellation snapshot columns on `bookings`
  - Adds multi-payment totals, `failure_reason`, `reconciliation_required`, `idempotency_key`, and unique indexes on `refund_requests`
  - Creates `refund_request_items`, `refund_status_history`, `refund_attempts`, and `refund_email_logs`

---

## Financial Reporting (`backend/api/analytics_api.php`)

- **Gross / Collected Revenue**: sums `payments.amount` where `status IN ('verified', 'refunded')` (preserving original payment records).
- **Completed Refunds**: sums `refund_request_items.refunded_amount` where `status = 'completed'` (plus legacy completed `refund_requests` without item rows).
- **Approved / Unpaid Refunds**: reported separately (`approved_unpaid_refunds_amount`, `approved_unpaid_refunds_count`) and never deducted from collected revenue until actually paid.
- **Failed & Rejected Refunds**: excluded from completed refund totals.
- **Net Revenue**: `max(0, gross_revenue - refunded_amount)` with zero duplicate deductions.

---

## Email Notifications

Deduplicated per `(refund_request_id, event_key)` via `refund_email_logs` so retries never send duplicate emails, and wrapped so SMTP failures never roll back committed financial updates:

- Refund request received (`sendRefundRequestConfirmationEmail`)
- Refund approved (`sendRefundApprovedEmail`)
- Refund rejected (`sendRefundRejectedEmail`)
- GCash details required (`sendManualRefundDetailsEmail`)
- GCash details received (`sendRefundDetailsReceivedEmail`)
- Refund processing (`sendRefundProcessingEmail`)
- Partial refund completed (`sendRefundPartialCompletedEmail`)
- Refund delayed or failed (`sendRefundFailedOrDelayedEmail`)
- Refund completed (`sendRefundCompletedEmail`)

---

## Testing

All tests use mocked provider responses and never initiate live payouts.

1. Run existing refund test suite:
   ```powershell
   foreach ($t in Get-ChildItem tests/*refund*.php) { php $t.FullName }
   ```
2. Run unit/policy/lifecycle checks:
   ```bash
   php tests/refund-system-integration.php
   ```
3. Run the database integration tests against a disposable loopback MariaDB instance on `<PORT>`.
   ```bash
   php tests/refund-system-integration.php <PORT>
   ```
4. For the browser tests, use PHP CLI, Node.js with Playwright, and Chrome. Each command needs a fresh loopback MariaDB instance with `sf-fixture-` in its data directory and an empty root password. The runner creates `sf_guest_e2e`, serves a temporary application copy and captures SMTP messages locally. It supplies a registered fixture admin session, mocks reCAPTCHA and records a simulated transfer using a test PNG.

   ```bash
   node tests/guest-refund-e2e.cjs <PORT> 390 paymongo
   node tests/guest-refund-e2e.cjs <PORT> 390 gcash
   node tests/guest-refund-e2e.cjs <PORT> 1280 gcash-mail-failure
   node tests/guest-refund-e2e.cjs <PORT> 390 reject
   node tests/guest-refund-e2e.cjs <PORT> 1280 cancel-approval
   node tests/guest-refund-e2e.cjs <PORT> 390 reject-mail-failure
   ```

   The PayMongo run uses the admin payment controls and a loopback HTTP mock. It checks amount mismatch, provider unavailability, pending and failed results, partial settlement, retry verification, completion, guest tracking and email delivery. Only the temporary application copy uses the mock endpoint.

   The GCash run covers link replacement, email OTP, session isolation, account details, the receipt attachment, confirmation and tracking. The final run rejects the receipt email and checks that staff see a warning while the payout stays recorded.
