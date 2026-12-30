-- ============================================================================
-- Sea Sunshine Shipping, Inc. — Migration: Lightweight Blogging CMS Engine
-- Adds categories, keyword tagging, cover media, featured pinning, reading time,
-- author byline, SEO meta description, and scheduled/archived statuses.
-- Compatible with MySQL 8.0+ / MariaDB 10.6+ (run once on existing installs;
-- Mission Control PHP also checks columns defensively via mc_ensure_cms_blog_schema()).
-- ============================================================================

ALTER TABLE `cms_posts`
  MODIFY COLUMN `audience` ENUM('All','For Principals','For Seafarers') NOT NULL,
  MODIFY COLUMN `status` ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
  MODIFY COLUMN `video_url` VARCHAR(500) DEFAULT NULL,
  ADD COLUMN `category` VARCHAR(48) NOT NULL DEFAULT 'News' AFTER `title`,
  ADD COLUMN `tags_json` TEXT DEFAULT NULL AFTER `circular_code`,
  ADD COLUMN `tags_search` VARCHAR(500) NOT NULL DEFAULT '' AFTER `tags_json`,
  ADD COLUMN `author_name` VARCHAR(120) DEFAULT NULL AFTER `tags_search`,
  ADD COLUMN `cover_image_url` VARCHAR(255) DEFAULT NULL AFTER `author_name`,
  ADD COLUMN `cover_image_alt` VARCHAR(200) DEFAULT NULL AFTER `cover_image_url`,
  ADD COLUMN `is_featured` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cover_image_alt`,
  ADD COLUMN `reading_time_min` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `is_featured`,
  ADD COLUMN `meta_description` VARCHAR(300) DEFAULT NULL AFTER `reading_time_min`,
  ADD KEY `idx_cms_feed` (`status`, `is_featured`, `published_at`),
  ADD KEY `idx_cms_category` (`category`, `status`);
