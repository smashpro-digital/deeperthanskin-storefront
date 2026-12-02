-- Square catalog sync hardening (issue #23).
--
-- Additive and idempotent: safe to run more than once on MySQL/MariaDB.
-- It never drops or rewrites existing rows. Take a database backup first
-- (see docs/operations/square-sync-runbook.md, "Deploy").
--
-- Adds:
--   * inventory / sold-out columns on spd_square_product_variations
--   * last_synced_at on spd_square_products
--   * spd_square_sync_state   (lock, last success, failure counter)
--   * spd_square_sync_runs    (history of every sync run)
--   * spd_square_webhook_events (idempotency + audit for Square webhooks)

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

DELIMITER $$

DROP PROCEDURE IF EXISTS spd_add_square_sync_columns $$
CREATE PROCEDURE spd_add_square_sync_columns()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spd_square_products' AND COLUMN_NAME = 'last_synced_at') THEN
    ALTER TABLE spd_square_products ADD COLUMN last_synced_at DATETIME NULL;
  END IF;

  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spd_square_product_variations' AND COLUMN_NAME = 'track_inventory') THEN
    ALTER TABLE spd_square_product_variations ADD COLUMN track_inventory TINYINT(1) NOT NULL DEFAULT 0;
  END IF;

  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spd_square_product_variations' AND COLUMN_NAME = 'sold_out') THEN
    ALTER TABLE spd_square_product_variations ADD COLUMN sold_out TINYINT(1) NOT NULL DEFAULT 0;
  END IF;

  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spd_square_product_variations' AND COLUMN_NAME = 'inventory_quantity') THEN
    ALTER TABLE spd_square_product_variations ADD COLUMN inventory_quantity DECIMAL(14,4) NULL;
  END IF;

  IF NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spd_square_product_variations' AND COLUMN_NAME = 'inventory_updated_at') THEN
    ALTER TABLE spd_square_product_variations ADD COLUMN inventory_updated_at DATETIME NULL;
  END IF;
END $$

CALL spd_add_square_sync_columns() $$
DROP PROCEDURE IF EXISTS spd_add_square_sync_columns $$

DELIMITER ;
