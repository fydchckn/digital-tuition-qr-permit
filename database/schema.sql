-- =====================================================================
-- DIGITAL TUITION PAYMENT AND QR EXAM PERMIT SYSTEM
-- Database schema for Task 1
-- =====================================================================
-- HOW TO IMPORT
--   1. Open phpMyAdmin.
--   2. Click the "Import" tab.
--   3. Choose this file (database/schema.sql) and click "Import".
--
-- The script creates the database if it does not exist. It expects the
-- database to be empty. To start over, drop the database in phpMyAdmin
-- and import this file again.
--
-- TROUBLESHOOTING:
--   ERROR 1050 (42S01): Table 'programs' already exists
--   This means the schema was already imported. You do NOT need to import
--   it again. Only drop the database and re-import if you intentionally
--   want to reset all data.
--
-- NOTE:
--   - All tables use InnoDB and utf8mb4.
--   - Timestamps are stored and handled in UTC.
--   - Money uses DECIMAL(12,2).
--   - Financial records and audit logs are protected by foreign keys
--     and DELETE-blocking triggers. Correct mistakes by voiding or
--     cancelling records instead of deleting them.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE DATABASE IF NOT EXISTS digital_tuition_qr_permit
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE digital_tuition_qr_permit;

-- ---------------------------------------------------------------------
-- 1. PROGRAMS
-- Academic programs offered by the school.
-- ---------------------------------------------------------------------
CREATE TABLE programs (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(20) NOT NULL,
    name        VARCHAR(150) NOT NULL,
    description TEXT NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_programs_code (code),
    KEY idx_programs_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. USERS
-- One login account per person. The role decides which module the
-- person will use in later tasks.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name     VARCHAR(150) NOT NULL,
    username      VARCHAR(50) NOT NULL,
    email         VARCHAR(150) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin', 'student', 'teacher', 'cashier') NOT NULL,
    status        ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. STUDENT PROFILES
-- Extra information for users whose role is "student".
-- ---------------------------------------------------------------------
CREATE TABLE student_profiles (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        INT UNSIGNED NOT NULL,
    student_number VARCHAR(30) NOT NULL,
    program_id     INT UNSIGNED NOT NULL,
    year_level     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    section        VARCHAR(50) NULL,
    contact_number VARCHAR(30) NULL,
    address        VARCHAR(255) NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_student_profiles_user (user_id),
    UNIQUE KEY uq_student_profiles_number (student_number),
    KEY idx_student_profiles_program (program_id),

    CONSTRAINT fk_student_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_student_profiles_program
        FOREIGN KEY (program_id) REFERENCES programs (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. STAFF PROFILES
-- Extra information for users whose role is admin, teacher, or cashier.
-- ---------------------------------------------------------------------
CREATE TABLE staff_profiles (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    employee_number VARCHAR(30) NOT NULL,
    position        VARCHAR(100) NULL,
    department      VARCHAR(100) NULL,
    contact_number  VARCHAR(30) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_staff_profiles_user (user_id),
    UNIQUE KEY uq_staff_profiles_number (employee_number),

    CONSTRAINT fk_staff_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. SEMESTER CALENDARS
-- Admin-configured school-year semester date ranges (no hardcoded dates).
-- Examination periods for the same school year/semester should fall within
-- the configured semester window when a calendar exists.
-- ---------------------------------------------------------------------
CREATE TABLE semester_calendars (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_year VARCHAR(20) NOT NULL,
    semester    ENUM('first','second','summer') NOT NULL,
    start_date  DATE NOT NULL,
    end_date    DATE NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_semester_calendars_sy_sem (school_year, semester),

    CONSTRAINT chk_semester_calendars_dates
        CHECK (end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. EXAMINATION PERIODS
-- Example: "Preliminary Examination", "2026-2027", "first".
-- ---------------------------------------------------------------------
CREATE TABLE examination_periods (
    id                        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                      VARCHAR(150) NOT NULL,
    school_year               VARCHAR(20) NOT NULL,
    semester                  ENUM('first', 'second', 'summer') NOT NULL,
    assessment_due_date       DATE NULL,
    payment_cutoff_date       DATE NULL,
    exam_start_date           DATE NOT NULL,
    exam_end_date             DATE NOT NULL,
    permit_validity_start_date DATE NULL,
    permit_validity_end_date  DATE NULL,
    status                    ENUM('draft', 'open', 'closed', 'completed') NOT NULL DEFAULT 'draft',
    created_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_exam_periods_name_term (name, school_year, semester),
    KEY idx_exam_periods_status_dates (status, exam_start_date, exam_end_date),

    CONSTRAINT chk_exam_periods_dates
        CHECK (exam_end_date >= exam_start_date),
    CONSTRAINT chk_exam_periods_payment_dates
        CHECK (payment_cutoff_date IS NULL OR assessment_due_date IS NULL OR payment_cutoff_date >= assessment_due_date),
    CONSTRAINT chk_exam_periods_permit_dates
        CHECK (permit_validity_start_date IS NULL OR permit_validity_end_date IS NULL OR permit_validity_end_date >= permit_validity_start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. FEE SCHEDULES
-- The examination fee for one program in one examination period.
-- Optional year_level/section scope allows program-specific differences.
-- NULL year_level/section means "all" for that dimension.
-- ---------------------------------------------------------------------
CREATE TABLE fee_schedules (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    examination_period_id INT UNSIGNED NOT NULL,
    program_id            INT UNSIGNED NOT NULL,
    year_level            TINYINT UNSIGNED NULL,
    section               VARCHAR(50) NULL,
    year_level_key        TINYINT UNSIGNED GENERATED ALWAYS AS (COALESCE(year_level, 0)) STORED,
    section_key           VARCHAR(50) GENERATED ALWAYS AS (COALESCE(section, '')) STORED,
    name                  VARCHAR(100) NOT NULL DEFAULT 'Examination Fee',
    amount                DECIMAL(12,2) NOT NULL,
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_fee_schedules_scope (examination_period_id, program_id, year_level_key, section_key),
    KEY idx_fee_schedules_period (examination_period_id),
    KEY idx_fee_schedules_program (program_id),
    KEY idx_fee_schedules_active (is_active),

    CONSTRAINT fk_fee_schedules_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_fee_schedules_program
        FOREIGN KEY (program_id) REFERENCES programs (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_fee_schedules_amount
        CHECK (amount >= 0),
    CONSTRAINT chk_fee_schedules_year_level
        CHECK (year_level IS NULL OR (year_level >= 1 AND year_level <= 4))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. ASSESSMENTS
-- What a student must pay for one examination period.
-- A student can have only ONE assessment per examination period.
-- ---------------------------------------------------------------------
CREATE TABLE assessments (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id            INT UNSIGNED NOT NULL,
    examination_period_id INT UNSIGNED NOT NULL,
    fee_schedule_id       INT UNSIGNED NOT NULL,
    amount_due            DECIMAL(12,2) NOT NULL,
    status                ENUM('unpaid', 'partial', 'paid', 'cancelled') NOT NULL DEFAULT 'unpaid',
    remarks               VARCHAR(255) NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_assessments_student_period (student_id, examination_period_id),
    KEY idx_assessments_period_status (examination_period_id, status),
    KEY idx_assessments_fee_schedule (fee_schedule_id),

    CONSTRAINT fk_assessments_student
        FOREIGN KEY (student_id) REFERENCES student_profiles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assessments_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assessments_fee_schedule
        FOREIGN KEY (fee_schedule_id) REFERENCES fee_schedules (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_assessments_amount_due
        CHECK (amount_due >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. PAYMENTS
-- Each row is one payment. Partial payments are allowed by inserting
-- multiple payment rows for the same assessment. A payment does NOT
-- automatically create a permit.
-- ---------------------------------------------------------------------
CREATE TABLE payments (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id       BIGINT UNSIGNED NOT NULL,
    received_by_user_id INT UNSIGNED NULL,
    payment_source      ENUM('cashier', 'gateway', 'credit') NOT NULL DEFAULT 'cashier',
    amount              DECIMAL(12,2) NOT NULL,
    currency_code       CHAR(3) NOT NULL DEFAULT 'PHP',
    payment_method      ENUM('cash', 'gcash', 'maya', 'card', 'bank_transfer', 'credit', 'other') NOT NULL DEFAULT 'cash',
    provider            VARCHAR(30) NULL DEFAULT NULL,
    provider_reference  VARCHAR(100) NULL,
    status              ENUM('pending', 'confirmed', 'failed', 'voided') NOT NULL DEFAULT 'confirmed',
    paid_at             TIMESTAMP NULL DEFAULT NULL,
    remarks             VARCHAR(255) NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_payments_provider_reference (provider_reference),
    KEY idx_payments_assessment_status (assessment_id, status),
    KEY idx_payments_paid_at (paid_at),
    KEY idx_payments_received_by (received_by_user_id),
    KEY idx_payments_source_status (payment_source, status),

    CONSTRAINT fk_payments_assessment
        FOREIGN KEY (assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payments_received_by
        FOREIGN KEY (received_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_payments_amount
        CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. PAYMENT EVENTS
-- Append-only history of what happened to a payment (created, voided,
-- confirmed, or a note). This keeps a financial audit trail.
-- ---------------------------------------------------------------------
CREATE TABLE payment_events (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id           BIGINT UNSIGNED NOT NULL,
    event_type           ENUM('created', 'confirmed', 'voided', 'note') NOT NULL DEFAULT 'created',
    performed_by_user_id INT UNSIGNED NULL,
    notes                VARCHAR(255) NULL,
    created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_payment_events_payment_created (payment_id, created_at),
    KEY idx_payment_events_performed_by (performed_by_user_id),

    CONSTRAINT fk_payment_events_payment
        FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payment_events_user
        FOREIGN KEY (performed_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. RECEIPTS
-- One receipt per payment. Receipt numbers must be unique.
-- ---------------------------------------------------------------------
CREATE TABLE receipts (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id         BIGINT UNSIGNED NOT NULL,
    receipt_number     VARCHAR(50) NOT NULL,
    issued_by_user_id  INT UNSIGNED NULL,
    issued_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_receipts_payment (payment_id),
    UNIQUE KEY uq_receipts_number (receipt_number),
    KEY idx_receipts_issued_by (issued_by_user_id),
    KEY idx_receipts_issued_at (issued_at),

    CONSTRAINT fk_receipts_payment
        FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_receipts_issued_by
        FOREIGN KEY (issued_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10A. PAYMENT GATEWAY EVENTS
-- Records verified gateway/webhook events for idempotent processing.
-- Duplicate provider events must not be processed twice.
-- ---------------------------------------------------------------------
CREATE TABLE payment_gateway_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider VARCHAR(30) NOT NULL,
    provider_event_id VARCHAR(100) NOT NULL,
    provider_reference VARCHAR(100) NULL,
    payment_id BIGINT UNSIGNED NULL,
    event_type VARCHAR(50) NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    signature_valid TINYINT(1) NOT NULL DEFAULT 0,
    processing_status ENUM('received', 'processed', 'ignored', 'failed') NOT NULL DEFAULT 'received',
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    notes VARCHAR(255) NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_gateway_events_provider_event (provider, provider_event_id),
    KEY idx_gateway_events_reference (provider, provider_reference),
    KEY idx_gateway_events_payment (payment_id),
    KEY idx_gateway_events_status_received (processing_status, received_at),

    CONSTRAINT fk_gateway_events_payment
        FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10B. CREDIT REFUND REQUESTS
-- Workflow state for refund requests. Pending requests do not reduce
-- available credit; only a confirmed/issued payout creates a ledger debit.
-- ---------------------------------------------------------------------
CREATE TABLE credit_refund_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_profile_id INT UNSIGNED NOT NULL,
    source_payment_id BIGINT UNSIGNED NOT NULL,
    source_assessment_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'PHP',
    status ENUM('pending', 'issued', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    idempotency_key VARCHAR(100) NOT NULL,
    provider_refund_reference VARCHAR(100) NULL,
    reason VARCHAR(255) NULL,
    requested_by_user_id INT UNSIGNED NULL,
    processed_by_user_id INT UNSIGNED NULL,
    requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_refund_request_idempotency (student_profile_id, idempotency_key),
    UNIQUE KEY uq_refund_request_provider_reference (provider_refund_reference),
    KEY idx_refund_request_student_status (student_profile_id, status, requested_at),
    KEY idx_refund_request_source_payment (source_payment_id),

    CONSTRAINT fk_refund_req_student
        FOREIGN KEY (student_profile_id) REFERENCES student_profiles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_refund_req_source_payment
        FOREIGN KEY (source_payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_refund_req_source_assessment
        FOREIGN KEY (source_assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_refund_req_requested_by
        FOREIGN KEY (requested_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_refund_req_processed_by
        FOREIGN KEY (processed_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT chk_refund_req_amount_positive
        CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10C. STUDENT CREDIT LEDGER
-- Append-only ledger for traceable overpayment credit, application,
-- confirmed refund debits, and void reversals.
-- ---------------------------------------------------------------------
CREATE TABLE student_credit_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_profile_id INT UNSIGNED NOT NULL,
    source_payment_id BIGINT UNSIGNED NOT NULL,
    source_assessment_id BIGINT UNSIGNED NOT NULL,
    target_assessment_id BIGINT UNSIGNED NULL,
    resulting_payment_id BIGINT UNSIGNED NULL,
    refund_request_id BIGINT UNSIGNED NULL,
    refund_reference VARCHAR(100) NULL,
    refund_idempotency_key VARCHAR(100) NULL,
    entry_type ENUM('overpayment_credit', 'credit_applied', 'refund_issued', 'void_reversal') NOT NULL,
    direction ENUM('credit', 'debit') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reference_note VARCHAR(255) NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    overpayment_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'overpayment_credit' THEN source_payment_id ELSE NULL END) VIRTUAL,
    void_reversal_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'void_reversal' THEN source_payment_id ELSE NULL END) VIRTUAL,
    credit_applied_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'credit_applied' THEN resulting_payment_id ELSE NULL END) VIRTUAL,
    refund_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'refund_issued' THEN refund_request_id ELSE NULL END) VIRTUAL,

    PRIMARY KEY (id),
    KEY idx_credit_student_created (student_profile_id, created_at),
    KEY idx_credit_source_payment (source_payment_id, entry_type, created_at),
    KEY idx_credit_source_remaining (student_profile_id, source_payment_id, entry_type),
    KEY idx_credit_resulting_payment (resulting_payment_id),
    KEY idx_credit_target_assessment (target_assessment_id),
    KEY idx_credit_refund_request (refund_request_id),
    UNIQUE KEY uq_credit_overpayment_source (overpayment_guard),
    UNIQUE KEY uq_credit_void_reversal_source (void_reversal_guard),
    UNIQUE KEY uq_credit_allocation_result_source (credit_applied_guard, source_payment_id),
    UNIQUE KEY uq_credit_refund_request (refund_guard),

    CONSTRAINT fk_credit_student
        FOREIGN KEY (student_profile_id) REFERENCES student_profiles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_source_payment
        FOREIGN KEY (source_payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_source_assessment
        FOREIGN KEY (source_assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_target_assessment
        FOREIGN KEY (target_assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_resulting_payment
        FOREIGN KEY (resulting_payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_refund_request
        FOREIGN KEY (refund_request_id) REFERENCES credit_refund_requests (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_credit_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 12. PERMITS
-- One exam permit per assessment. A permit is issued only after the
-- assessment is fully paid (enforced by the future payment service and
-- the default setting permit_requires_full_payment = 1).
-- ---------------------------------------------------------------------
CREATE TABLE permits (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id      BIGINT UNSIGNED NOT NULL,
    permit_number      VARCHAR(50) NOT NULL,
    status             ENUM('issued', 'revoked', 'expired') NOT NULL DEFAULT 'issued',
    issued_by_user_id  INT UNSIGNED NULL,
    issued_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    valid_until        TIMESTAMP NULL DEFAULT NULL,
    remarks            VARCHAR(255) NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_permits_assessment (assessment_id),
    UNIQUE KEY uq_permits_number (permit_number),
    KEY idx_permits_status_valid_until (status, valid_until),
    KEY idx_permits_issued_by (issued_by_user_id),

    CONSTRAINT fk_permits_assessment
        FOREIGN KEY (assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_permits_issued_by
        FOREIGN KEY (issued_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. QR TOKENS
-- Only the SHA-256 hash is stored. The raw QR token is never saved in
-- the database. A permit may have multiple tokens over time, but each
-- hash is unique.
-- ---------------------------------------------------------------------
CREATE TABLE qr_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    permit_id  BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status     ENUM('active', 'used', 'revoked', 'expired') NOT NULL DEFAULT 'active',
    expires_at TIMESTAMP NOT NULL,
    used_at    TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_qr_tokens_hash (token_hash),
    KEY idx_qr_tokens_permit_status (permit_id, status),
    KEY idx_qr_tokens_expires_at (expires_at),

    CONSTRAINT fk_qr_tokens_permit
        FOREIGN KEY (permit_id) REFERENCES permits (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13A. EXAM SESSIONS
-- Individual subject/exam sessions under an examination period.
-- A QR permit may be scanned once per session (enforced by exam_session_scans).
-- ---------------------------------------------------------------------
CREATE TABLE exam_sessions (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    examination_period_id INT UNSIGNED NOT NULL,
    session_name          VARCHAR(150) NOT NULL,
    exam_date             DATE NULL,
    start_time            TIME NULL,
    end_time              TIME NULL,
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_exam_sessions_period_active (examination_period_id, is_active),
    KEY idx_exam_sessions_period_date (examination_period_id, exam_date),

    CONSTRAINT fk_exam_sessions_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_exam_sessions_time
        CHECK (start_time IS NULL OR end_time IS NULL OR end_time >= start_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13B. EXAM SESSION SCANS
-- Successful per-session scan records. UNIQUE(exam_session_id, permit_id)
-- prevents duplicate successful scans for the same permit/session.
-- ---------------------------------------------------------------------
CREATE TABLE exam_session_scans (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    exam_session_id    BIGINT UNSIGNED NOT NULL,
    permit_id          BIGINT UNSIGNED NOT NULL,
    qr_token_id        BIGINT UNSIGNED NULL,
    scanned_by_user_id INT UNSIGNED NULL,
    scanned_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_exam_session_scans_session_permit (exam_session_id, permit_id),
    KEY idx_exam_session_scans_permit (permit_id),
    KEY idx_exam_session_scans_token (qr_token_id),
    KEY idx_exam_session_scans_scanned_by (scanned_by_user_id),

    CONSTRAINT fk_exam_session_scans_session
        FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_permit
        FOREIGN KEY (permit_id) REFERENCES permits (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_token
        FOREIGN KEY (qr_token_id) REFERENCES qr_tokens (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_user
        FOREIGN KEY (scanned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. SCAN LOGS
-- Append-only record of every QR scan attempt, including failed ones.
-- exam_session_id is nullable for backward compatibility with pre-Phase-2 logs.
-- ---------------------------------------------------------------------
CREATE TABLE scan_logs (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    qr_token_id           BIGINT UNSIGNED NULL,
    exam_session_id       BIGINT UNSIGNED NULL,
    token_hash_attempted  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    scanned_by_user_id    INT UNSIGNED NULL,
    result                ENUM('valid', 'invalid', 'expired', 'revoked', 'already_used') NOT NULL,
    ip_address            VARCHAR(45) NULL,
    user_agent            VARCHAR(255) NULL,
    notes                 VARCHAR(255) NULL,
    scanned_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_scan_logs_token (qr_token_id),
    KEY idx_scan_logs_session (exam_session_id),
    KEY idx_scan_logs_hash (token_hash_attempted),
    KEY idx_scan_logs_scanned_by (scanned_by_user_id),
    KEY idx_scan_logs_result_time (result, scanned_at),

    CONSTRAINT fk_scan_logs_token
        FOREIGN KEY (qr_token_id) REFERENCES qr_tokens (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_scan_logs_session
        FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_scan_logs_scanned_by
        FOREIGN KEY (scanned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. NOTIFICATIONS
-- Simple in-system messages for users.
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    title      VARCHAR(150) NOT NULL,
    message    TEXT NOT NULL,
    type       VARCHAR(50) NOT NULL DEFAULT 'general',
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    read_at    TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_notifications_user_read_created (user_id, is_read, created_at),

    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 15. AUDIT LOGS
-- Append-only record of important system actions.
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      INT UNSIGNED NULL,
    action       VARCHAR(50) NOT NULL,
    entity_type  VARCHAR(50) NULL,
    entity_id    BIGINT UNSIGNED NULL,
    old_values   JSON NULL,
    new_values   JSON NULL,
    ip_address   VARCHAR(45) NULL,
    user_agent   VARCHAR(255) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_audit_logs_user_created (user_id, created_at),
    KEY idx_audit_logs_entity (entity_type, entity_id),
    KEY idx_audit_logs_action (action),

    CONSTRAINT fk_audit_logs_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 16. SETTINGS
-- Simple key/value settings used by the system.
-- ---------------------------------------------------------------------
CREATE TABLE settings (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_key   VARCHAR(100) NOT NULL,
    setting_value TEXT NOT NULL,
    description   VARCHAR(255) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_settings_key (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DEFAULT SETTINGS
-- =====================================================================
INSERT IGNORE INTO settings (setting_key, setting_value, description) VALUES
    ('system_name', 'Digital Tuition Payment and QR Exam Permit System', 'Name shown in the system interface.'),
    ('currency_code', 'PHP', 'Currency used for assessments and payments.'),
    ('permit_requires_full_payment', '1', 'When 1, a permit may only be issued for a fully paid assessment.'),
    ('default_timezone', 'UTC', 'All timestamps are stored and processed in UTC.');

-- =====================================================================
-- DEFAULT LOCAL TEST DATA (safe seed)
-- ---------------------------------------------------------------------
-- Creates ready-to-use LOCAL TEST accounts on a fresh import so teammates
-- can log in immediately (no extra script/command needed).
--   admin_test   / test123  (admin)
--   student_test / test123  (student)
--   teacher_test / test123  (teacher)
--   cashier_test / test123  (cashier)
--
-- Safety: inserts ONLY when the row does not already exist. Never updates
-- or overwrites existing accounts, passwords, profiles, or programs.
-- Passwords are bcrypt hashes generated with PHP password_hash(..., PASSWORD_DEFAULT).
-- FOR LOCAL TESTING ONLY. Remove/disable these accounts before deployment.
-- =====================================================================

-- Test program (only if missing). Clearly labeled; never modifies existing programs.
INSERT INTO programs (code, name, description, is_active)
SELECT 'TEST-PROG', 'Test Program (Local)', 'Auto-created test program for local testing only. Safe to remove if unused.', 1
WHERE NOT EXISTS (SELECT 1 FROM programs WHERE code = 'TEST-PROG');

-- Test user accounts (only if missing; never overwrites existing users/passwords).
INSERT INTO users (full_name, username, email, password_hash, role, status)
SELECT 'Admin Test User', 'admin_test', 'admin.test@example.com',
       '$2y$12$HgzIcNhd9l5VzTlmcMvAsuY501UzhUzKfMjGBzXJk42/QAqn5w/Mu',
       'admin', 'active'
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'admin_test' OR email = 'admin.test@example.com');

INSERT INTO users (full_name, username, email, password_hash, role, status)
SELECT 'Student Test User', 'student_test', 'student.test@example.com',
       '$2y$12$VzcrMddiOUcN.kFtzYREk.lIGLu9oS8atEarZsRfsycFJAXTPPARi',
       'student', 'active'
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'student_test' OR email = 'student.test@example.com');

INSERT INTO users (full_name, username, email, password_hash, role, status)
SELECT 'Teacher Test User', 'teacher_test', 'teacher.test@example.com',
       '$2y$12$RRovO6xcTuKKIr0T3X75O.000aLUjl1CrUpN6WXBHp6.5/JLgbXs2',
       'teacher', 'active'
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'teacher_test' OR email = 'teacher.test@example.com');

INSERT INTO users (full_name, username, email, password_hash, role, status)
SELECT 'Cashier Test User', 'cashier_test', 'cashier.test@example.com',
       '$2y$12$w8da55wDqII6WKRQ0o8AKOF8prfIDfGTlHgUivHr4xHk1dsuCQWle',
       'cashier', 'active'
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'cashier_test' OR email = 'cashier.test@example.com');

-- Student profile (linked to student_test + TEST-PROG; only if missing).
INSERT INTO student_profiles (user_id, student_number, program_id, year_level, section, contact_number, address)
SELECT u.id, 'TEST-STU-0001', p.id, 1, 'TEST-A', '0000000000', 'Local Test Address'
FROM users u
JOIN programs p ON p.code = 'TEST-PROG'
WHERE u.username = 'student_test'
  AND NOT EXISTS (SELECT 1 FROM student_profiles sp WHERE sp.user_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM student_profiles sp2 WHERE sp2.student_number = 'TEST-STU-0001');

-- Staff profiles (linked to teacher_test / cashier_test; only if missing).
INSERT INTO staff_profiles (user_id, employee_number, position, department, contact_number)
SELECT u.id, 'TEST-TCH-0001', 'Teacher', 'Academics', '0000000000'
FROM users u
WHERE u.username = 'teacher_test'
  AND NOT EXISTS (SELECT 1 FROM staff_profiles sp WHERE sp.user_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM staff_profiles sp2 WHERE sp2.employee_number = 'TEST-TCH-0001');

INSERT INTO staff_profiles (user_id, employee_number, position, department, contact_number)
SELECT u.id, 'TEST-CSH-0001', 'Cashier', 'Finance', '0000000000'
FROM users u
WHERE u.username = 'cashier_test'
  AND NOT EXISTS (SELECT 1 FROM staff_profiles sp WHERE sp.user_id = u.id)
  AND NOT EXISTS (SELECT 1 FROM staff_profiles sp2 WHERE sp2.employee_number = 'TEST-CSH-0001');

-- =====================================================================
-- PROTECTIVE TRIGGERS
-- Financial records, permit records, scan logs, credit ledger rows, and
-- audit logs must not be casually deleted or altered. Void, cancel,
-- revoke, or expire records instead. Triggers are used in addition to
-- ON DELETE RESTRICT foreign keys.
-- =====================================================================
DROP TRIGGER IF EXISTS trg_audit_logs_block_delete;
DROP TRIGGER IF EXISTS trg_audit_logs_block_update;
DROP TRIGGER IF EXISTS trg_credit_ledger_block_delete;
DROP TRIGGER IF EXISTS trg_credit_ledger_block_update;
DROP TRIGGER IF EXISTS trg_credit_ledger_validate_insert;
DROP TRIGGER IF EXISTS trg_scan_logs_block_delete;
DROP TRIGGER IF EXISTS trg_scan_logs_block_update;
DROP TRIGGER IF EXISTS trg_qr_tokens_block_delete;
DROP TRIGGER IF EXISTS trg_permits_block_delete;
DROP TRIGGER IF EXISTS trg_receipts_block_delete;
DROP TRIGGER IF EXISTS trg_receipts_block_update;
DROP TRIGGER IF EXISTS trg_payment_events_block_delete;
DROP TRIGGER IF EXISTS trg_payment_events_block_update;
DROP TRIGGER IF EXISTS trg_payments_block_delete;
DROP TRIGGER IF EXISTS trg_assessments_block_delete;

DELIMITER $$

CREATE TRIGGER trg_assessments_block_delete
BEFORE DELETE ON assessments
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Assessments cannot be deleted. Cancel the assessment instead.';
END$$

CREATE TRIGGER trg_payments_block_delete
BEFORE DELETE ON payments
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payments cannot be deleted. Void the payment instead.';
END$$

CREATE TRIGGER trg_payment_events_block_update
BEFORE UPDATE ON payment_events
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payment events are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_payment_events_block_delete
BEFORE DELETE ON payment_events
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payment events are append-only and cannot be deleted.';
END$$

CREATE TRIGGER trg_receipts_block_update
BEFORE UPDATE ON receipts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Receipts are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_receipts_block_delete
BEFORE DELETE ON receipts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Receipts cannot be deleted.';
END$$

CREATE TRIGGER trg_permits_block_delete
BEFORE DELETE ON permits
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Permits cannot be deleted. Revoke the permit instead.';
END$$

CREATE TRIGGER trg_qr_tokens_block_delete
BEFORE DELETE ON qr_tokens
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'QR tokens cannot be deleted. Revoke or expire the token instead.';
END$$

CREATE TRIGGER trg_scan_logs_block_update
BEFORE UPDATE ON scan_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Scan logs are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_scan_logs_block_delete
BEFORE DELETE ON scan_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Scan logs are append-only and cannot be deleted.';
END$$

-- Row-shape enforcement (DB-level). Uses trigger for MariaDB compatibility with generated/FK columns.
CREATE TRIGGER trg_credit_ledger_validate_insert
BEFORE INSERT ON student_credit_ledger
FOR EACH ROW
BEGIN
    IF NEW.amount <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Credit ledger amount must be greater than zero.';
    END IF;

    IF NEW.entry_type = 'overpayment_credit' THEN
        IF NEW.direction <> 'credit'
            OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL
            OR NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL
            OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid overpayment_credit ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'credit_applied' THEN
        IF NEW.direction <> 'debit'
            OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL
            OR NEW.target_assessment_id IS NULL OR NEW.resulting_payment_id IS NULL
            OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid credit_applied ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'refund_issued' THEN
        IF NEW.direction <> 'debit' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_request_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_reference IS NULL OR CHAR_LENGTH(TRIM(NEW.refund_reference)) = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_idempotency_key IS NULL OR CHAR_LENGTH(TRIM(NEW.refund_idempotency_key)) = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'void_reversal' THEN
        IF NEW.direction <> 'debit'
            OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL
            OR NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL
            OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid void_reversal ledger row shape.';
        END IF;
    ELSE
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid credit ledger entry_type.';
    END IF;
END$$

CREATE TRIGGER trg_credit_ledger_block_update
BEFORE UPDATE ON student_credit_ledger
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Student credit ledger rows are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_credit_ledger_block_delete
BEFORE DELETE ON student_credit_ledger
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Student credit ledger rows are append-only and cannot be deleted.';
END$$

CREATE TRIGGER trg_audit_logs_block_update
BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Audit logs are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_audit_logs_block_delete
BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Audit logs are append-only and cannot be deleted.';
END$$

DELIMITER ;

-- =====================================================================
-- END OF SCHEMA
-- =====================================================================
