-- Sea Sunshine Shipping, Inc. — Migration: Add 'All' target audience to cms_posts
-- Safe to re-run on MySQL 8.0+ / MariaDB 10.6+
ALTER TABLE `cms_posts`
  MODIFY COLUMN `audience` ENUM('All','For Principals','For Seafarers') NOT NULL;
