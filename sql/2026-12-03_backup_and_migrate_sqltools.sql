-- Issue #23: backup + Square sync migration, written for VS Code SQLTools
-- (no DELIMITER / stored procedures). Run the whole file once on the
-- "SmashPro Digital DB" connection.
--
-- PART 1 copies the five catalog tables the sync writes to into dated
-- backup tables in the same database. Nothing is deleted or modified.
-- PART 2 is the same change as sql/2026-12-02_square_catalog_sync.sql:
-- new tables plus new columns. It is additive.
--
-- If PART 2 is ever run a second time, the ALTER TABLE lines fail with
-- "Duplicate column name". That is harmless: the columns already exist.
--
-- RESTORE (only if needed), per table, e.g.:
--   RENAME TABLE spd_square_products TO spd_square_products_broken,
--                spd_square_products_bak_20261203 TO spd_square_products;

-- ---------------------------------------------------------------
-- PART 1: backups
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS spd_square_products_bak_20261203 AS SELECT * FROM spd_square_products;
CREATE TABLE IF NOT EXISTS spd_square_product_variations_bak_20261203 AS SELECT * FROM spd_square_product_variations;
CREATE TABLE IF NOT EXISTS spd_square_product_images_bak_20261203 AS SELECT * FROM spd_square_product_images;
CREATE TABLE IF NOT EXISTS spd_square_product_categories_bak_20261203 AS SELECT * FROM spd_square_product_categories;
CREATE TABLE IF NOT EXISTS spd_square_categories_bak_20261203 AS SELECT * FROM spd_square_categories;

-- Check: each pair of counts must match.
SELECT 'products' AS t, (SELECT COUNT(*) FROM spd_square_products) AS live, (SELECT COUNT(*) FROM spd_square_products_bak_20261203) AS backup
UNION ALL SELECT 'variations', (SELECT COUNT(*) FROM spd_square_product_variations), (SELECT COUNT(*) FROM spd_square_product_variations_bak_20261203)
UNION ALL SELECT 'images', (SELECT COUNT(*) FROM spd_square_product_images), (SELECT COUNT(*) FROM spd_square_product_images_bak_20261203)
UNION ALL SELECT 'product_categories', (SELECT COUNT(*) FROM spd_square_product_categories), (SELECT COUNT(*) FROM spd_square_product_categories_bak_20261203)
UNION ALL SELECT 'categories', (SELECT COUNT(*) FROM spd_square_categories), (SELECT COUNT(*) FROM spd_square_categories_bak_20261203);

-- ---------------------------------------------------------------
-- PART 2: migration (new tables)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS spd_square_sync_state (
  app_slug VARCHAR(50) NOT NULL,
  last_success_at DATETIME NULL,
  last_attempt_at DATETIME NULL,
  last_status VARCHAR(20) NULL,
  last_error TEXT NULL,
  consecutive_failures INT NOT NULL DEFAULT 0,
  last_run_id BIGINT UNSIGNED NULL,
  lock_owner VARCHAR(32) NULL,
  locked_until DATETIME NULL,
  resync_requested TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (app_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS spd_square_sync_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_slug VARCHAR(50) NOT NULL,
  trigger_source VARCHAR(40) NOT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  status VARCHAR(20) NOT NULL,
  stats_json TEXT NULL,
  error TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_sync_runs_app_started (app_slug, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS spd_square_webhook_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_slug VARCHAR(50) NOT NULL,
  event_id VARCHAR(128) NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  signature_verified TINYINT(1) NOT NULL DEFAULT 0,
  received_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  status VARCHAR(20) NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  error TEXT NULL,
  payload_json MEDIUMTEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_webhook_event (app_slug, event_id),
  KEY idx_webhook_status (app_slug, status, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------
-- PART 2: migration (new columns)
-- ---------------------------------------------------------------
ALTER TABLE spd_square_products ADD COLUMN last_synced_at DATETIME NULL;
ALTER TABLE spd_square_product_variations ADD COLUMN track_inventory TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE spd_square_product_variations ADD COLUMN sold_out TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE spd_square_product_variations ADD COLUMN inventory_quantity DECIMAL(14,4) NULL;
ALTER TABLE spd_square_product_variations ADD COLUMN inventory_updated_at DATETIME NULL;

-- Check: should list 3 new tables and 5 new columns.
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('spd_square_sync_state', 'spd_square_sync_runs', 'spd_square_webhook_events');
SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND ((TABLE_NAME = 'spd_square_products' AND COLUMN_NAME = 'last_synced_at')
     OR (TABLE_NAME = 'spd_square_product_variations' AND COLUMN_NAME IN ('track_inventory', 'sold_out', 'inventory_quantity', 'inventory_updated_at')));
