-- ============================================================================
-- Sea Sunshine Shipping, Inc. (seasunshineshipping.com.ph)
-- Mission Control & Standby Pool Engine — MySQL 8 / MariaDB Schema
-- Compliance: RA 10173, RA 12021 Sec. 31 & 57, 2026 DMW Rules, Zero-Hazardous Fleet
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ----------------------------------------------------------------------------
-- 1. Dynamic RBAC Roles
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(64) NOT NULL,
  `label` VARCHAR(120) NOT NULL,
  `is_system` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Dynamic Role-Permission Matrix (10 Granular Keys)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id` INT UNSIGNED NOT NULL,
  `permission_key` VARCHAR(64) NOT NULL,
  PRIMARY KEY (`role_id`, `permission_key`),
  KEY `idx_rp_permission_key` (`permission_key`),
  CONSTRAINT `fk_rp_role`
    FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Mission Control Staff Users (Argon2id + RFC 6238 TOTP 2FA)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role_id` INT UNSIGNED NOT NULL,
  `totp_secret` VARCHAR(255) DEFAULT NULL,
  `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_active` (`role_id`, `is_active`),
  CONSTRAINT `fk_users_role`
    FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Seafarers (Quarantine Gate + 5-Stage ISO 9001 Vetting + Expiry Radar)
--    Strict non-hazardous vessel classes only (Wave 1, Wave 2, Wave 3).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `seafarers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ref_id` VARCHAR(32) NOT NULL,
  `anon_code` VARCHAR(32) DEFAULT NULL,
  `approval_status` ENUM('pending_ops','approved','rejected') NOT NULL DEFAULT 'pending_ops',
  `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL,
  `rejection_note` VARCHAR(500) DEFAULT NULL,
  `full_name` VARCHAR(160) NOT NULL,
  `passport_no` VARCHAR(255) DEFAULT NULL,
  `passport_blind_idx` CHAR(128) DEFAULT NULL,
  `sirb_no` VARCHAR(255) DEFAULT NULL,
  `sirb_blind_idx` CHAR(128) DEFAULT NULL,
  `rank_title` VARCHAR(100) NOT NULL,
  `department` VARCHAR(64) NOT NULL,
  `vessel_class` ENUM(
    'Bulk Carrier',
    'Capesize',
    'Wood Chip',
    'Container',
    'General Cargo',
    'Car Carrier',
    'Offshore Rig',
    'Cruise Ship',
    'Private Yacht'
  ) NOT NULL,
  `availability_window` VARCHAR(64) NOT NULL DEFAULT 'Immediate',
  `vetting_stage` ENUM(
    'intake',
    'doc_audit',
    'interview',
    'medical',
    'standby',
    'deployed',
    'archived'
  ) NOT NULL DEFAULT 'intake',
  `vetting_score` DECIMAL(3,1) NOT NULL DEFAULT 0.0,
  `phone_whatsapp` VARCHAR(255) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `email_blind_idx` CHAR(128) DEFAULT NULL,
  `cv_filename` VARCHAR(255) DEFAULT NULL,
  `passport_expiry` DATE DEFAULT NULL,
  `sirb_expiry` DATE DEFAULT NULL,
  `coc_cop_expiry` DATE DEFAULT NULL,
  `visa_us_expiry` DATE DEFAULT NULL,
  `visa_schengen_expiry` DATE DEFAULT NULL,
  `medical_expiry` DATE DEFAULT NULL,
  `opito_bosiet_expiry` DATE DEFAULT NULL,
  `peme_clinic` VARCHAR(160) DEFAULT NULL,
  `peme_status` ENUM('pending','fit','unfit','third_doctor') NOT NULL DEFAULT 'pending',
  `peme_date` DATE DEFAULT NULL,
  `third_doctor_log` TEXT DEFAULT NULL,
  `dpa_consent_at` DATETIME NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_seafarers_ref_id` (`ref_id`),
  UNIQUE KEY `uq_seafarers_anon_code` (`anon_code`),
  UNIQUE KEY `uq_seafarers_passport_idx` (`passport_blind_idx`),
  UNIQUE KEY `uq_seafarers_sirb_idx` (`sirb_blind_idx`),
  KEY `idx_seafarers_email_idx` (`email_blind_idx`),
  KEY `idx_seafarers_approval_stage` (`approval_status`, `vetting_stage`),
  KEY `idx_seafarers_vessel_dept` (`vessel_class`, `department`),
  KEY `idx_seafarers_expiries` (`passport_expiry`, `sirb_expiry`, `coc_cop_expiry`, `medical_expiry`),
  KEY `idx_seafarers_approved_by` (`approved_by`),
  CONSTRAINT `fk_seafarers_approved_by`
    FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. B2B Principal RFQ Inquiries
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rfq_inquiries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rfq_code` VARCHAR(32) NOT NULL,
  `principal_name` VARCHAR(160) NOT NULL,
  `company_name` VARCHAR(190) NOT NULL,
  `fleet_size` VARCHAR(64) DEFAULT NULL,
  `country_region` VARCHAR(100) DEFAULT NULL,
  `preferred_channel` VARCHAR(64) NOT NULL DEFAULT 'WhatsApp Business',
  `vessel_class` ENUM(
    'Bulk Carrier',
    'Capesize',
    'Wood Chip',
    'Container',
    'General Cargo',
    'Car Carrier',
    'Offshore Rig',
    'Cruise Ship',
    'Private Yacht'
  ) NOT NULL,
  `requested_ranks` VARCHAR(500) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `status` ENUM('new','shortlisted','contacted','closed') NOT NULL DEFAULT 'new',
  `assigned_to` INT UNSIGNED DEFAULT NULL,
  `principal_application_id` BIGINT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rfq_code` (`rfq_code`),
  KEY `idx_rfq_status_created` (`status`, `created_at`),
  KEY `idx_rfq_assigned_to` (`assigned_to`),
  KEY `idx_rfq_principal_app` (`principal_application_id`),
  CONSTRAINT `fk_rfq_assigned_to`
    FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Tokenized Zero-PII Principal Shortlist Rooms (72-Hour Expiry)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shortlist_rooms` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token_hash` CHAR(128) NOT NULL,
  `token_preview` VARCHAR(16) NOT NULL DEFAULT '',
  `rfq_id` BIGINT UNSIGNED NOT NULL,
  `seafarer_ids_json` JSON NOT NULL,
  `principal_feedback_json` JSON DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shortlist_token_hash` (`token_hash`),
  KEY `idx_shortlist_rfq_expires` (`rfq_id`, `expires_at`),
  KEY `idx_shortlist_created_by` (`created_by`),
  CONSTRAINT `fk_shortlist_rfq`
    FOREIGN KEY (`rfq_id`) REFERENCES `rfq_inquiries` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_shortlist_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. 150-Day DMW Provisional Principal Accreditation Tracker
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `dmw_accreditations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `principal_name` VARCHAR(190) NOT NULL,
  `country` VARCHAR(100) NOT NULL,
  `vessel_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `provisional_start_date` DATE NOT NULL,
  `deadline_150_day` DATE NOT NULL,
  `stage` ENUM('filing','provisional_active','audit_review','full_accredited') NOT NULL DEFAULT 'filing',
  `notes` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_dmw_stage_deadline` (`stage`, `deadline_150_day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. Lightweight Blogging CMS Posts (News, Updates, Compliance, Regulations & Stories)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `cms_posts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(160) NOT NULL,
  `title` VARCHAR(220) NOT NULL,
  `category` VARCHAR(48) NOT NULL DEFAULT 'News',
  `audience` ENUM('All','For Principals','For Seafarers') NOT NULL,
  `circular_code` VARCHAR(80) NOT NULL,
  `tags_json` TEXT DEFAULT NULL,
  `tags_search` VARCHAR(500) NOT NULL DEFAULT '',
  `author_name` VARCHAR(120) DEFAULT NULL,
  `cover_image_url` VARCHAR(255) DEFAULT NULL,
  `cover_image_alt` VARCHAR(200) DEFAULT NULL,
  `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
  `reading_time_min` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `meta_description` VARCHAR(300) DEFAULT NULL,
  `summary` VARCHAR(500) NOT NULL,
  `body_html` MEDIUMTEXT NOT NULL,
  `video_url` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
  `author_id` INT UNSIGNED DEFAULT NULL,
  `published_at` DATETIME DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cms_slug` (`slug`),
  KEY `idx_cms_status_audience` (`status`, `audience`, `published_at`),
  KEY `idx_cms_feed` (`status`, `is_featured`, `published_at`),
  KEY `idx_cms_category` (`category`, `status`),
  KEY `idx_cms_author` (`author_id`),
  CONSTRAINT `fk_cms_author`
    FOREIGN KEY (`author_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Live Public Site Controls
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` MEDIUMTEXT NOT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`),
  KEY `idx_settings_updated_by` (`updated_by`),
  CONSTRAINT `fk_settings_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. RA 10173 Data Privacy Requests (DPO Queue)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `privacy_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ref_code` VARCHAR(32) NOT NULL,
  `requester_name` VARCHAR(160) NOT NULL,
  `requester_email` VARCHAR(190) NOT NULL,
  `request_type` ENUM('access','correction','deletion') NOT NULL,
  `target_seafarer_id` BIGINT UNSIGNED DEFAULT NULL,
  `details` TEXT NOT NULL,
  `status` ENUM('open','in_review','resolved') NOT NULL DEFAULT 'open',
  `resolved_by` INT UNSIGNED DEFAULT NULL,
  `resolved_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_privacy_ref` (`ref_code`),
  KEY `idx_privacy_status_created` (`status`, `created_at`),
  KEY `idx_privacy_target_sf` (`target_seafarer_id`),
  KEY `idx_privacy_resolved_by` (`resolved_by`),
  CONSTRAINT `fk_privacy_seafarer`
    FOREIGN KEY (`target_seafarer_id`) REFERENCES `seafarers` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_privacy_resolved_by`
    FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. Immutable Security & Compliance Audit Vault
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `actor_label` VARCHAR(160) NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `target` VARCHAR(220) NOT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
  `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
  `prev_hash` CHAR(128) NOT NULL DEFAULT '',
  `row_hmac` CHAR(128) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_action_created` (`action`, `created_at`),
  KEY `idx_audit_user_created` (`user_id`, `created_at`),
  CONSTRAINT `fk_audit_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. Login Brute-Force Lockout Tracking
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(190) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `attempted_at` DATETIME NOT NULL,
  `was_success` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_login_email_time` (`email`, `attempted_at`),
  KEY `idx_login_ip_time` (`ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. Principal Self-Registration, Due Diligence & 150-Day Provisional Onboarding
-- ----------------------------------------------------------------------------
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

-- ----------------------------------------------------------------------------
-- 14. Principal Onboarding Documents (Encrypted Outside-Webroot Vault)
-- ----------------------------------------------------------------------------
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
