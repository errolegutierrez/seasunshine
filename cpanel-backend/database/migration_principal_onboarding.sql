-- ============================================================================
-- Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
-- Idempotent Migration: Principal Self-Registration, Due Diligence &
-- 2026 DMW 150-Day Provisional Onboarding Engine
-- Safe to execute on existing MySQL 8.0 / MariaDB 10.5+ production databases.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- 1. Link rfq_inquiries to principal_applications (skip if column exists on MySQL 8.0.x)
-- NOTE: MariaDB 10.5+ supports ADD COLUMN IF NOT EXISTS natively.
-- On strict MySQL 8.0 where IF NOT EXISTS on ADD COLUMN is unavailable, run:
--   ALTER TABLE `rfq_inquiries`
--     ADD COLUMN `principal_application_id` BIGINT UNSIGNED DEFAULT NULL,
--     ADD KEY `idx_rfq_principal_app` (`principal_application_id`);
ALTER TABLE `rfq_inquiries`
  ADD COLUMN IF NOT EXISTS `principal_application_id` BIGINT UNSIGNED DEFAULT NULL,
  ADD KEY IF NOT EXISTS `idx_rfq_principal_app` (`principal_application_id`);

-- 2. Principal Applications & Due Diligence Matrix
CREATE TABLE IF NOT EXISTS `principal_applications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `app_code` VARCHAR(32) NOT NULL,
  `access_token_hash` CHAR(128) NOT NULL,
  `access_token_preview` VARCHAR(16) NOT NULL DEFAULT '',
  `token_expires_at` DATETIME NOT NULL,
  `company_name` VARCHAR(190) NOT NULL,
  `imo_company_no` VARCHAR(32) DEFAULT NULL,
  `country_region` VARCHAR(100) NOT NULL,
  `business_address` VARCHAR(500) DEFAULT NULL,
  `website_url` VARCHAR(255) DEFAULT NULL,
  `principal_name` VARCHAR(160) NOT NULL,
  `principal_title` VARCHAR(120) DEFAULT NULL,
  `contact_email` VARCHAR(255) NOT NULL,
  `email_blind_idx` CHAR(128) DEFAULT NULL,
  `contact_phone` VARCHAR(255) DEFAULT NULL,
  `contact_wechat` VARCHAR(255) DEFAULT NULL,
  `preferred_channel` VARCHAR(64) NOT NULL DEFAULT 'Direct Email',
  `fleet_size` VARCHAR(64) DEFAULT NULL,
  `flag_states` VARCHAR(255) DEFAULT NULL,
  `vessel_classes_json` JSON NOT NULL,
  `pi_club_insurer` VARCHAR(190) DEFAULT NULL,
  `onboarding_track` ENUM('provisional_150_day','existing_dmw_accredited') NOT NULL DEFAULT 'provisional_150_day',
  `track_stage` ENUM('intake_submitted','due_diligence','provisional_filing','provisional_active','audit_review','full_accredited','rejected') NOT NULL DEFAULT 'intake_submitted',
  `dd_corporate_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_sanctions_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_fleet_scope_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_mlc_financial_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_wage_compliance_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_docs_status` ENUM('pending','pass','flag','fail') NOT NULL DEFAULT 'pending',
  `dd_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `dd_risk_tier` ENUM('unassessed','low','medium','high','blocked') NOT NULL DEFAULT 'unassessed',
  `dd_reviewer_id` INT UNSIGNED DEFAULT NULL,
  `dd_reviewed_at` DATETIME DEFAULT NULL,
  `dd_notes` TEXT DEFAULT NULL,
  `attestation_mlc` TINYINT(1) NOT NULL DEFAULT 0,
  `attestation_ra12021` TINYINT(1) NOT NULL DEFAULT 0,
  `attestation_non_hazardous` TINYINT(1) NOT NULL DEFAULT 0,
  `dpa_consent_at` DATETIME NOT NULL,
  `dmw_accreditation_id` BIGINT UNSIGNED DEFAULT NULL,
  `assigned_to` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_papp_code` (`app_code`),
  UNIQUE KEY `uq_papp_token_hash` (`access_token_hash`),
  KEY `idx_papp_email_idx` (`email_blind_idx`),
  KEY `idx_papp_stage_risk` (`track_stage`, `dd_risk_tier`),
  KEY `idx_papp_dmw` (`dmw_accreditation_id`),
  KEY `idx_papp_assigned` (`assigned_to`),
  CONSTRAINT `fk_papp_dd_reviewer`
    FOREIGN KEY (`dd_reviewer_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_papp_dmw_acc`
    FOREIGN KEY (`dmw_accreditation_id`) REFERENCES `dmw_accreditations` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_papp_assigned_to`
    FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Encrypted Principal Onboarding Documents Vault
CREATE TABLE IF NOT EXISTS `principal_documents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `application_id` BIGINT UNSIGNED NOT NULL,
  `doc_type` ENUM(
    'spa',
    'manning_agreement',
    'vessel_registry',
    'safe_manning',
    'crew_complement_wages',
    'mlc_financial_security',
    'company_incorporation'
  ) NOT NULL,
  `original_label` VARCHAR(160) NOT NULL DEFAULT '',
  `stored_filename` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(80) NOT NULL,
  `file_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
  `uploaded_by_actor` VARCHAR(160) NOT NULL DEFAULT 'Principal',
  `review_status` ENUM('uploaded','verified','revision_requested') NOT NULL DEFAULT 'uploaded',
  `review_note` VARCHAR(500) DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pdoc_app_type` (`application_id`, `doc_type`),
  KEY `idx_pdoc_status` (`review_status`),
  KEY `idx_pdoc_reviewer` (`reviewed_by`),
  CONSTRAINT `fk_pdoc_app`
    FOREIGN KEY (`application_id`) REFERENCES `principal_applications` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pdoc_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
