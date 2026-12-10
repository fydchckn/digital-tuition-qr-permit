# Backend Integration Guide (Member 1 Shared Services)

**Project:** Digital Tuition Payment and QR Exam Permit System (native PHP/MySQL, XAMPP)  
**Branch context:** `host` (documentation only)  
**Source of truth:** actual service code in `services/*.php`, `includes/auth.php`, `config/database.php`.

## 1. Backend overview

- **Member 1** owns the shared backend services and database/business rules: payments, receipts, overpayment credit/refunds, permits, and QR token generation/scan validation.
- **Members 2 and 3 must consume these services** instead of duplicating payment, credit, permit, or QR business logic in pages/controllers.
- Services use the shared PDO connection (`getDatabaseConnection()` from `config/database.php`), prepared statements, and structured array returns. Services do **not** enforce UI role authorization; callers must enforce RBAC.

## 2. Member 2 integration (Student portal / checkout / receipts / permit / QR display)

### Relevant existing methods
- **Assessment/balance display:** no assessment-listing service exists. Read assessments with existing DB queries/PDO prepared statements; use service results where available (`PermitService::evaluateEligibility()`, `PaymentService::recalculateAssessmentPaymentStatus()`).
- **Pending gateway payment:** `PaymentService::createPendingGatewayPayment()`.
- **Payment confirmation boundary:** `PaymentService::confirmPendingPayment()` (only after proper server-side gateway verification by an authorized caller). `PaymentService::markPaymentFailed()` for verified failed pending payments.
- **Receipts:** `ReceiptService::issueReceipt()`, `ReceiptService::getReceiptByPaymentId()`, `ReceiptService::getReceiptByNumber()`.
- **Permit:** `PermitService::evaluateEligibility()`, `PermitService::getPermitByAssessmentId()`, `PermitService::getPermitById()`.
- **QR token generation/display:** `QRService::generateTokenForPermit()`.

### Required boundaries (must follow)
- **A browser redirect is not proof of payment.** Do not confirm based on return URL/callback page alone.
- **Payment confirmation must only happen after proper gateway verification** (verified event/signature/reference/amount/status from provider, handled server-side by authorized code).
- **No gateway webhook/signature verification service currently exists.** `payment_gateway_events` exists in schema, but there is no service for webhook signature verification/event processing.
- **Member 2 must not invent or bypass that verification boundary.** Do not call `confirmPendingPayment()` from an unverified browser redirect.
- **Raw QR tokens** are returned once by `generateTokenForPermit()` as `raw_token` for QR rendering/display. Handle only as needed for display; **do not store raw QR tokens in DB, session logs, audit logs, app logs, or scan logs**. If re-display is needed, generate a new token via the existing service (which revokes active tokens for the permit).

### Additional QR authorization rule
1. Member 2 may request QR token generation only through a server-side flow that verifies the logged-in student owns the associated permit and is authorized to access it.
2. Never expose unrestricted permit IDs or QR generation directly to the browser without server-side ownership checks.
3. Students must not call `PermitService::issuePermit()` themselves. Permit issuance remains under an authorized backend workflow.
4. Generating a replacement QR token revokes the previous active token. The student interface must communicate this behavior and avoid unnecessary regeneration.

## 3. Member 3 integration (Refunds / permits / teacher scan)

### Relevant existing methods
- **Cashier payment posting (service retained; cashier UI removed from scope):** `PaymentService::recordCashierPayment()`.
- **Receipt issuance:** `ReceiptService::issueReceipt()` (separate call after confirmed payment).
- **Refund requests / issued refunds:** `CreditService::getAvailableCreditBalance()`, `CreditService::createRefundRequest()`, `CreditService::markRefundIssued()`.
- **Permit issue/revoke:** `PermitService::issuePermit()`, `PermitService::revokePermit()`, `PermitService::evaluateEligibility()`.
- **Teacher QR scanning:** `QRService::validateAndRecordScan()`.

### Notes
- Cashier UI was removed from scope. `PaymentService::recordCashierPayment()` remains in the shared service for compatibility/history but has no user-facing cashier page.
- Teacher/proctor scan UI must enforce `requireRole(['teacher','admin'])` as appropriate; service does not check role.
- Scan history listing service does not exist; use prepared DB query on `scan_logs` if needed (coordinate before adding shared service).

## 4. Method reference (existing only)

Common return convention: associative array with at least `ok` (`bool`) and `message` (`string`) on normal success/failure paths; some methods also return domain data/flags.

### PaymentService (`services/PaymentService.php`)

#### `public static function recordCashierPayment(PDO $pdo, array $data): array`
- **Args:** `$pdo`; `$data` keys: `assessment_id` (int), `amount` (string/int decimal-safe; **float rejected**), `actor_user_id` (int|null), `received_by_user_id` (int|null, optional), `currency_code` (string, default `PHP`), `payment_method` (string: `cash|gcash|maya|card|bank_transfer|other`), `provider_reference` (string|null), `remarks` (string|null).
- **Validation:** valid assessment, positive amount (2 dp max), valid 3-letter currency, allowed cashier method, assessment not cancelled. Inserts **confirmed** cashier payment and updates assessment from confirmed totals.
- **Success:** `['ok'=>true,'message'=>'Payment recorded successfully.','payment'=>..., 'assessment'=>..., 'overpayment_credit'=>...]`.
- **Failure:** `['ok'=>false,'message'=>...]` (e.g. invalid amount, assessment not found/cancelled, etc.). On exception rolls back and returns generic failure.
- **Transaction:** **owns transaction**.
- **Security:** caller enforces RBAC; never trust client amount/status; do not pass floats.

#### `public static function createPendingGatewayPayment(PDO $pdo, array $data): array`
- **Args:** `assessment_id` (int), `amount` (string/int, 2 dp), `actor_user_id` (int|null), `currency_code` (default `PHP`), `payment_method` (`gcash|maya|card|bank_transfer|other`), `provider` (string, required), `provider_reference` (string, required), `remarks` (string|null).
- **Validation:** valid assessment, positive amount, valid currency, allowed gateway method, provider+reference required, assessment not cancelled.
- **Behavior:** creates **pending** gateway payment (`paid_at` NULL), no assessment recalc/credit.
- **Success:** `['ok'=>true,'message'=>'Pending gateway payment created.','payment'=>...]`.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.

#### `public static function confirmPendingPayment(PDO $pdo, int $paymentId, array $data = []): array`
- **Args:** `$paymentId` (int); `$data`: `actor_user_id` (int|null), `provider` (string|null), `provider_reference` (string|null), `notes` (string|null).
- **Validation:** payment exists, must be pending (already confirmed returns success/idempotent), assessment not cancelled.
- **Behavior:** marks payment confirmed (sets paid_at UTC now), recalculates assessment from confirmed totals, records overpayment credit atomically via CreditService.
- **Success:** `['ok'=>true,'message'=>'Payment confirmed successfully.','payment'=>...,'assessment'=>...,'overpayment_credit'=>...]` or `['ok'=>true,'message'=>'Payment is already confirmed.','payment'=>...,'already_confirmed'=>true]`.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.
- **Security:** call only after proper server-side gateway verification by authorized caller.

#### `public static function markPaymentFailed(PDO $pdo, int $paymentId, array $data = []): array`
- **Args:** `$paymentId` (int); `$data`: `actor_user_id` (int|null), `notes` (string|null).
- **Validation:** payment exists, pending only (already failed returns idempotent success).
- **Behavior:** sets status failed, clears paid_at, inserts note event, recalculates assessment.
- **Success:** `['ok'=>true,'message'=>'Payment marked as failed.','payment'=>...,'assessment'=>...]` or already_failed shape.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.

#### `public static function recalculateAssessmentPaymentStatus(PDO $pdo, int $assessmentId): array`
- **Args:** assessment id.
- **Behavior:** recalcs from confirmed payments only; cancelled assessment remains cancelled.
- **Success:** `['ok'=>true,'message'=>'Assessment payment status recalculated.','assessment'=>['id','status','amount_due','paid_amount','balance_due']]`.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.

### ReceiptService (`services/ReceiptService.php`)

#### `public static function issueReceipt(PDO $pdo, int $paymentId, ?int $actorUserId = null): array`
- **Args:** confirmed payment id; actor user id (optional).
- **Validation:** payment exists, must be confirmed, one receipt per payment (existing returned).
- **Success:** `['ok'=>true,'message'=>'Receipt issued.','receipt'=>...,'already_exists'=>false]` or existing receipt with `already_exists=>true`.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.
- **Note:** separate call from payment recording; retry-safe for same payment.

#### `public static function getReceiptByPaymentId(PDO $pdo, int $paymentId): array`
- **Success:** `['ok'=>true,'message'=>'Receipt found.','receipt'=>...]`. Failure: `['ok'=>false,'message'=>...]`.
- **Transaction:** none.

#### `public static function getReceiptByNumber(PDO $pdo, string $receiptNumber): array`
- **Success/failure:** same shape. **Transaction:** none.

### CreditService (`services/CreditService.php`)

#### `public static function recordOverpaymentCredit(PDO $pdo, int $sourcePaymentId, mixed $amount, ?int $actorUserId = null, ?string $note = null): array`
- **Args:** confirmed source payment id; amount as string/int (2 dp, >0; float rejected); actor; note.
- **Validation:** source payment confirmed, actual overpayment available (confirmed total - amount_due - already credited), no duplicate credit for same source.
- **Success:** `ok=true` with message/ledger fields (`ledger_id`, `student_profile_id`, `amount`, `created`/`already_exists` as applicable).
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **tx-aware** (owns tx only if none active).

#### `public static function recordOverpaymentCreditForConfirmedPayment(PDO $pdo, int $sourcePaymentId, ?int $actorUserId = null, ?string $note = null): array`
- **Args:** source payment id, actor, note.
- **Behavior:** computes/records remaining actual overpayment for a confirmed payment; idempotent no-op if none.
- **Transaction:** **tx-aware** (safe inside existing tx; does not commit/rollback caller tx).

#### `public static function getAvailableCreditBalance(PDO $pdo, int $studentProfileId): array`
- **Returns:** `ok`, `student_profile_id`, `credits`, `debits`, `available_credit` (decimal strings). No tx.

#### `public static function applyCreditToAssessment(PDO $pdo, int $studentProfileId, int $targetAssessmentId, mixed $amount, ?int $actorUserId = null, ?string $note = null): array`
- **Args:** student profile id, target assessment id, amount (string/int, 2 dp), actor, note.
- **Validation:** same student owns assessment, assessment not cancelled, amount <= remaining balance and <= available credit, source overpayment row available.
- **Behavior:** creates confirmed credit payment (`payment_source='credit'`, `payment_method='credit'`), inserts ledger debit (`credit_applied`), recalcs assessment.
- **Success:** `ok=true`, `ledger_id`, `resulting_payment_id`, `assessment`, `available_credit`.
- **Transaction:** **owns tx when standalone**.

#### `public static function createRefundRequest(PDO $pdo, array $data): array`
- **Args/data:** `student_profile_id`, `source_payment_id`, `amount`, `idempotency_key` (required), `reason`, `actor_user_id`, `currency_code` (default PHP).
- **Validation:** confirmed source payment belongs to student, overpayment credit exists, amount <= remaining source credit.
- **Success:** `ok=true`, `refund_request`, `already_exists` (idempotent by student+idempotency key).
- **Transaction:** **owns tx when standalone**.

#### `public static function markRefundIssued(PDO $pdo, int $refundRequestId, string $refundReference, ?int $actorUserId = null, ?string $idempotencyKey = null): array`
- **Args:** refund request id, refund reference (required), actor, optional idempotency key.
- **Validation:** request exists and pending (issued returns idempotent success), remaining source credit sufficient.
- **Behavior:** marks request issued, inserts `refund_issued` debit ledger row, audits.
- **Transaction:** **owns tx when standalone**.

### PermitService (`services/PermitService.php`)

#### `public static function evaluateEligibility(PDO $pdo, int $assessmentId): array`
- **Read-only.** Checks assessment/student active/not cancelled, exam period open, validity window valid, confirmed payment threshold met (settings: `permit_requires_full_payment`; if disabled uses `permit_minimum_payment_percent` 1-100; missing/invalid falls back to 100%).
- **Returns:** `ok, eligible, message, reasons, assessment_id, student_id, examination_period_id, amount_due, paid_amount, balance_due, required_percent, required_amount, permit`.
- **Transaction:** none (read-only).

#### `public static function issuePermit(PDO $pdo, int $assessmentId, ?int $actorUserId = null, ?string $remarks = null, ?string $overrideReason = null): array`
- **Validation:** eligibility rechecked inside tx; locks assessment. Manual override only when `permit_allow_manual_override` enabled and reason provided; **cannot bypass** inactive student, cancelled assessment, non-open period, or invalid validity dates.
- **Behavior:** if existing issued+still-valid permit exists, returns existing (`already_exists=true`); revoked/expired/issued-but-past-valid permits are reissued by updating same permit row and revoking active QR tokens for that permit.
- **Success:** `ok=true`, `message`, `permit`, `reissued`, `already_exists`, `override_used` (and ineligible case may return `reasons`/`eligibility`).
- **Transaction:** **owns transaction**.

#### `public static function revokePermit(PDO $pdo, int $permitId, ?int $actorUserId = null, ?string $reason = null): array`
- **Behavior:** locks permit; idempotent if already revoked; sets permit revoked and revokes active QR tokens; audits.
- **Success:** `ok=true`, `message`, `permit`, `already_revoked`, `revoked_token_count`.
- **Transaction:** **owns transaction**.

#### `public static function getPermitByAssessmentId(PDO $pdo, int $assessmentId): array`
- **Returns:** `ok=true, permit=>...` or failure. No tx.

#### `public static function getPermitById(PDO $pdo, int $permitId): array`
- **Returns:** `ok=true, permit=>...` or failure. No tx.

### QRService (`services/QRService.php`)

#### `public static function generateTokenForPermit(PDO $pdo, int $permitId, ?int $actorUserId = null): array`
- **Args:** permit id, actor.
- **Validation:** permit exists, issued, validity window active/not expired, `valid_until` present.
- **Behavior:** generates 128-bit token (`random_bytes(16)`, 32 lowercase hex), stores SHA-256 hash only, revokes existing active tokens for permit, inserts active token with `expires_at = permit.valid_until`.
- **Success:** `['ok'=>true,'message'=>'QR token generated successfully.','token_id'=>int,'permit_id'=>int,'raw_token'=>string,'expires_at'=>string]`.
- **Failure:** `['ok'=>false,'message'=>...]`.
- **Transaction:** **owns transaction**.
- **Security:** raw token returned once; never store/log it.

#### `public static function validateAndRecordScan(PDO $pdo, string $rawToken, ?int $scannerUserId = null, array $context = []): array`
- **Args:** raw token string; scanner user id; context `examination_period_id` (int), `ip_address`, `user_agent`.
- **Behavior:** hashes token (SHA-256), locks token row, validates permit/assessment/student/period/payment eligibility, records scan log, consumes token only on VALID (`UPDATE ... WHERE status='active'`, rowCount check).
- **Verdicts returned:** `VALID`, `ALREADY_USED`, `EXPIRED`, `REVOKED`, `UNPAID`, `PARTIAL`, `WRONG_PERIOD`, `NOT_FOUND`, `NOT_ENROLLED`, `CANCELLED`.
- **Success/failure shape:** `ok` bool (true only for VALID), `verdict`, `message`, `scanned_at`, plus `token_id/permit_id/assessment_id/student_id` when known.
- **Transaction:** **owns transaction**.
- **Security:** raw token never stored/logged; caller enforces scanner RBAC.

## 5. Integration sequences

### Cashier payment -> receipt
1. (Cashier UI removed from scope.)
2. Call `PaymentService::recordCashierPayment($pdo, $data)`.
3. If `ok`, call `ReceiptService::issueReceipt($pdo, $paymentId, $actorUserId)` using returned payment id.
4. Handle receipt separately (receipt call is its own transaction; retry safe by payment id).

### Gateway pending payment -> verified gateway event -> confirmation -> receipt
1. Authorize student/user and create pending payment: `PaymentService::createPendingGatewayPayment($pdo, $data)`.
2. Redirect user to gateway (UI concern). **Redirect is not proof of payment.**
3. Receive server-side gateway event/callback and perform proper gateway verification (signature/reference/amount/status). **No webhook/signature verification service currently exists**; do not bypass this boundary.
4. After verification, call `PaymentService::confirmPendingPayment($pdo, $paymentId, $verifiedData)` or `markPaymentFailed()`.
5. If confirmed, call `ReceiptService::issueReceipt($pdo, $paymentId, $actorUserId)`.

### Permit eligibility -> permit issuance -> QR token generation
1. `PermitService::evaluateEligibility($pdo, $assessmentId)`.
2. If eligible (and caller authorized), `PermitService::issuePermit($pdo, $assessmentId, $actorUserId, $remarks, $overrideReason?)` (**staff/admin workflow only; students must not call this**).
3. Use returned permit id to call `QRService::generateTokenForPermit($pdo, $permitId, $actorUserId)` only after server-side ownership/authorization checks.
4. Render QR from returned `raw_token` once; do not store raw token. Warn user that regeneration revokes the previous active token.

### Teacher scan -> server-side validation -> result display
1. Authorize teacher/proctor (`requireRole(['teacher','admin'])`).
2. Read scanned raw token server-side; call `QRService::validateAndRecordScan($pdo, $rawToken, $scannerUserId, ['examination_period_id'=>..., 'ip_address'=>..., 'user_agent'=>...])`.
3. Display returned `verdict/message` (and IDs if needed). Do not mark used in UI logic.

## 6. Missing capabilities (do not implement here)

- Gateway webhook/signature verification and `payment_gateway_events` processing service.
- Payment history listing service.
- Scan history listing service.
- Student assessment listing service.
- Combined payment-and-receipt orchestration method.
- Combined permit-and-QR orchestration method.

Teammates may use existing DB prepared queries only where necessary and should coordinate with Member 1 before adding shared services.

## 7. Important implementation rules

- Use shared PDO connection (`config/database.php`, `getDatabaseConnection()`).
- Use prepared statements for any direct DB access.
- Respect RBAC (`includes/auth.php`: `requireLogin()`, `requireRole()`, `currentUser()`, CSRF helpers).
- Never trust client-submitted payment status or amount.
- Never confirm a payment based on a browser redirect.
- Never store raw QR tokens.
- Do not call transaction-owning services inside another active transaction. (`CreditService` overpayment methods are tx-aware when already in a tx; other service public methods are not designed for nesting.)
- Do not duplicate shared payment/permit eligibility rules.
- **Lock contention note:** there is a known lock-order inconsistency (e.g. confirm locks payment then assessment; scan/other flows lock assessment). This can cause contention/waits; there is **no automatic deadlock retry** in services. The reported QR-scan vs confirm flow is a one-way wait, not a confirmed circular deadlock. Handle DB failures safely and retry only at caller level if needed.

## 8. Ownership boundaries

- **Member 1:** shared backend services and database/business rules.
- **Member 2:** student portal and checkout UI, consuming approved backend methods.
- **Member 3:** teacher/proctor interfaces (and any admin-side tools), consuming approved backend methods.
- Integration changes to shared services must be coordinated with Member 1.
