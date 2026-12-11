-- Additive migration: period-based scan tracking (no drops, no destructive changes)
-- Apply manually on target DB when ready.

CREATE TABLE IF NOT EXISTS exam_period_scans (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    examination_period_id INT UNSIGNED NOT NULL,
    permit_id          BIGINT UNSIGNED NOT NULL,
    qr_token_id        BIGINT UNSIGNED NULL,
    scanned_by_user_id INT UNSIGNED NULL,
    scanned_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    -- Unlimited successful scans per period are allowed; keep a non-unique lookup index (no UNIQUE restriction).
    KEY idx_exam_period_scans_period_permit (examination_period_id, permit_id),
    KEY idx_exam_period_scans_permit (permit_id),
    KEY idx_exam_period_scans_token (qr_token_id),
    KEY idx_exam_period_scans_scanned_by (scanned_by_user_id),

    CONSTRAINT fk_exam_period_scans_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_period_scans_permit
        FOREIGN KEY (permit_id) REFERENCES permits (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_period_scans_token
        FOREIGN KEY (qr_token_id) REFERENCES qr_tokens (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_period_scans_user
        FOREIGN KEY (scanned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional additive column for period context on scan logs (nullable; preserves existing rows)
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'scan_logs' AND column_name = 'examination_period_id'
);
SET @ddl := IF(@col_exists = 0,
    'ALTER TABLE scan_logs ADD COLUMN examination_period_id INT UNSIGNED NULL AFTER exam_session_id, ADD KEY idx_scan_logs_period (examination_period_id)',
    'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
