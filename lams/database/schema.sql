-- ============================================================================
-- Simple Library Access Management System (LAMS)
-- Database Schema for MariaDB 10.4+ / MySQL 8.0+ (WampServer / XAMPP)
-- Single-institution, single-library deployment
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `lams_db`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `lams_db`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ----------------------------------------------------------------------------
-- 1. roles
-- Strictly three roles: admin, librarian, student
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
    `id`           TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`         VARCHAR(30)      NOT NULL,
    `display_name` VARCHAR(60)      NOT NULL,
    `description`  VARCHAR(255)     DEFAULT NULL,
    `created_at`   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_roles_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. students
-- Registered university students and their opaque QR access identifier
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `students` (
    `id`             INT UNSIGNED                       NOT NULL AUTO_INCREMENT,
    `student_number` VARCHAR(40)                        NOT NULL,
    `full_name`      VARCHAR(150)                       NOT NULL,
    `gender`         ENUM('Male', 'Female', 'Other')    NOT NULL,
    `programme`      VARCHAR(150)                       NOT NULL,
    `department`     VARCHAR(150)                       NOT NULL,
    `academic_year`  VARCHAR(30)                        NOT NULL,
    `phone`          VARCHAR(30)                        DEFAULT NULL,
    `photo_path`     VARCHAR(255)                       DEFAULT NULL,
    `qr_token`       VARCHAR(64)                        NOT NULL,
    `status`         ENUM('Active', 'Suspended', 'Inactive') NOT NULL DEFAULT 'Active',
    `created_by`     INT UNSIGNED                       DEFAULT NULL,
    `created_at`     TIMESTAMP                          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP                          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_students_number` (`student_number`),
    UNIQUE KEY `uq_students_qr_token` (`qr_token`),
    KEY `idx_students_status` (`status`),
    KEY `idx_students_full_name` (`full_name`),
    KEY `idx_students_department` (`department`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. users
-- Authenticated system accounts linked to one role (and optionally one student)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id`            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `role_id`       TINYINT UNSIGNED NOT NULL,
    `student_id`    INT UNSIGNED     DEFAULT NULL,
    `full_name`     VARCHAR(150)     NOT NULL,
    `username`      VARCHAR(60)      NOT NULL,
    `email`         VARCHAR(150)     NOT NULL,
    `password_hash` VARCHAR(255)     NOT NULL,
    `is_active`     TINYINT(1)       NOT NULL DEFAULT 1,
    `last_login_at` DATETIME         DEFAULT NULL,
    `created_at`    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`),
    UNIQUE KEY `uq_users_student_id` (`student_id`),
    KEY `idx_users_role_id` (`role_id`),
    KEY `idx_users_is_active` (`is_active`),
    CONSTRAINT `fk_users_role`
        FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT `fk_users_student`
        FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Link students.created_by after users table exists
ALTER TABLE `students`
    ADD CONSTRAINT `fk_students_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL;

-- ----------------------------------------------------------------------------
-- 4. access_sessions
-- Tracks active (OPEN) and completed (CLOSED) library visits per student
-- The generated open_lock column guarantees at most one OPEN session per student
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `access_sessions` (
    `id`               BIGINT UNSIGNED          NOT NULL AUTO_INCREMENT,
    `student_id`       INT UNSIGNED             NOT NULL,
    `entry_time`       DATETIME                 NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `exit_time`        DATETIME                 DEFAULT NULL,
    `duration_minutes` INT UNSIGNED             DEFAULT NULL,
    `entry_method`     ENUM('QR', 'MANUAL')     NOT NULL DEFAULT 'QR',
    `exit_method`      ENUM('QR', 'MANUAL')     DEFAULT NULL,
    `checked_in_by`    INT UNSIGNED             DEFAULT NULL,
    `checked_out_by`   INT UNSIGNED             DEFAULT NULL,
    `status`           ENUM('OPEN', 'CLOSED')   NOT NULL DEFAULT 'OPEN',
    `open_lock`        TINYINT                  GENERATED ALWAYS AS (CASE WHEN `status` = 'OPEN' THEN 1 ELSE NULL END) STORED,
    `notes`            VARCHAR(255)             DEFAULT NULL,
    `created_at`       TIMESTAMP                NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       TIMESTAMP                NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_student_single_open_session` (`student_id`, `open_lock`),
    KEY `idx_sessions_status_entry` (`status`, `entry_time`),
    KEY `idx_sessions_student_entry` (`student_id`, `entry_time`),
    KEY `idx_sessions_entry_time` (`entry_time`),
    KEY `idx_sessions_exit_time` (`exit_time`),
    CONSTRAINT `fk_sessions_student`
        FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT `fk_sessions_checked_in_by`
        FOREIGN KEY (`checked_in_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT `fk_sessions_checked_out_by`
        FOREIGN KEY (`checked_out_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. access_logs
-- Immutable ledger of every scan or manual entry/exit attempt (granted & denied)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `access_logs` (
    `id`                   BIGINT UNSIGNED            NOT NULL AUTO_INCREMENT,
    `student_id`           INT UNSIGNED               DEFAULT NULL,
    `session_id`           BIGINT UNSIGNED            DEFAULT NULL,
    `identifier_submitted` VARCHAR(120)               NOT NULL,
    `action_type`          ENUM('ENTRY', 'EXIT')      NOT NULL,
    `method`               ENUM('QR', 'MANUAL')       NOT NULL DEFAULT 'QR',
    `decision`             ENUM('GRANTED', 'DENIED')  NOT NULL,
    `reason`               VARCHAR(255)               NOT NULL,
    `processed_by`         INT UNSIGNED               DEFAULT NULL,
    `ip_address`           VARCHAR(45)                DEFAULT NULL,
    `logged_at`            DATETIME                   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at`           TIMESTAMP                  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_logs_logged_decision` (`logged_at`, `decision`),
    KEY `idx_logs_action_decision` (`action_type`, `decision`, `logged_at`),
    KEY `idx_logs_student_logged` (`student_id`, `logged_at`),
    KEY `idx_logs_session` (`session_id`),
    CONSTRAINT `fk_logs_student`
        FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT `fk_logs_session`
        FOREIGN KEY (`session_id`) REFERENCES `access_sessions` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT `fk_logs_processed_by`
        FOREIGN KEY (`processed_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. visitors
-- External guests registered by authorised library or security staff
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `visitors` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `full_name`      VARCHAR(150) NOT NULL,
    `id_number`      VARCHAR(60)  NOT NULL,
    `organization`   VARCHAR(150) NOT NULL,
    `purpose`        VARCHAR(255) NOT NULL,
    `authorized_by`  VARCHAR(150) NOT NULL,
    `entry_time`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `exit_time`      DATETIME     DEFAULT NULL,
    `registered_by`  INT UNSIGNED DEFAULT NULL,
    `checked_out_by` INT UNSIGNED DEFAULT NULL,
    `notes`          VARCHAR(255) DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_visitors_exit_entry` (`exit_time`, `entry_time`),
    KEY `idx_visitors_entry_time` (`entry_time`),
    KEY `idx_visitors_id_number` (`id_number`),
    CONSTRAINT `fk_visitors_registered_by`
        FOREIGN KEY (`registered_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT `fk_visitors_checked_out_by`
        FOREIGN KEY (`checked_out_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. library_settings
-- Single-row configuration table for the one university library
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `library_settings` (
    `id`                        TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    `institution_name`          VARCHAR(150)      NOT NULL DEFAULT 'Alderbrook University',
    `library_name`              VARCHAR(150)      NOT NULL DEFAULT 'Main University Library',
    `max_capacity`              INT UNSIGNED      NOT NULL DEFAULT 300,
    `open_time`                 TIME              NOT NULL DEFAULT '07:30:00',
    `close_time`                TIME              NOT NULL DEFAULT '22:00:00',
    `is_open_weekends`          TINYINT(1)        NOT NULL DEFAULT 1,
    `weekend_open_time`         TIME              NOT NULL DEFAULT '09:00:00',
    `weekend_close_time`        TIME              NOT NULL DEFAULT '18:00:00',
    `allow_entry_outside_hours` TINYINT(1)        NOT NULL DEFAULT 0,
    `enforce_capacity`          TINYINT(1)        NOT NULL DEFAULT 1,
    `scan_cooldown_seconds`     SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `timezone`                  VARCHAR(64)       NOT NULL DEFAULT 'UTC',
    `updated_by`                INT UNSIGNED      DEFAULT NULL,
    `created_at`                TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`                TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `chk_single_library_row` CHECK (`id` = 1),
    CONSTRAINT `fk_settings_updated_by`
        FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. audit_logs
-- Security and administrative event trail
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT UNSIGNED    DEFAULT NULL,
    `action`      VARCHAR(80)     NOT NULL,
    `entity_type` VARCHAR(50)     NOT NULL,
    `entity_id`   BIGINT UNSIGNED DEFAULT NULL,
    `details`     TEXT            DEFAULT NULL,
    `ip_address`  VARCHAR(45)     DEFAULT NULL,
    `user_agent`  VARCHAR(255)    DEFAULT NULL,
    `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_created_at` (`created_at`),
    KEY `idx_audit_user_action` (`user_id`, `action`),
    KEY `idx_audit_entity` (`entity_type`, `entity_id`),
    CONSTRAINT `fk_audit_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Base Seed Data: Roles & Single Library Settings Row
-- User accounts are created securely via setup.php on first launch so every
-- password is chosen by you and hashed with PHP password_hash().
-- ----------------------------------------------------------------------------
INSERT INTO `roles` (`name`, `display_name`, `description`) VALUES
    ('admin', 'Administrator', 'Full system access including users, students, library settings, reports, and audit logs.'),
    ('librarian', 'Librarian / Security Officer', 'Scanning terminal operation, student verification, entry/exit recording, visitor registration, and activity review.'),
    ('student', 'Student', 'Self-service access to personal library status, entry/exit history, operating hours, and personal QR access pass.')
ON DUPLICATE KEY UPDATE
    `display_name` = VALUES(`display_name`),
    `description`  = VALUES(`description`);

INSERT INTO `library_settings` (
    `id`,
    `institution_name`,
    `library_name`,
    `max_capacity`,
    `open_time`,
    `close_time`,
    `is_open_weekends`,
    `weekend_open_time`,
    `weekend_close_time`,
    `allow_entry_outside_hours`,
    `enforce_capacity`,
    `scan_cooldown_seconds`,
    `timezone`
) VALUES (
    1,
    'Alderbrook University',
    'Main University Library',
    300,
    '07:30:00',
    '22:00:00',
    1,
    '09:00:00',
    '18:00:00',
    0,
    1,
    10,
    'UTC'
) ON DUPLICATE KEY UPDATE `id` = `id`;
