-- Phase 1 (additive): semester calendar storage for admin-configurable semester dates.
-- Safe for existing databases: creates a new table only. No DROP/ALTER of existing tables, no data deletion.
-- Back up the real database before applying to a non-disposable environment.

CREATE TABLE IF NOT EXISTS semester_calendars (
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
