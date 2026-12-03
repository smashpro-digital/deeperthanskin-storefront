<?php
declare(strict_types=1);

/**
 * MySQL/MariaDB integration test for the migration and sync engine.
 * Skipped unless TEST_MYSQL_DSN is set, e.g.
 *   TEST_MYSQL_DSN="mysql:host=127.0.0.1;dbname=dts_test" TEST_MYSQL_USER=dts TEST_MYSQL_PASS=dts php tests/php/run.php
 * Uses a throwaway database with synthetic data only.
 */

require_once __DIR__ . "/harness.php";
require_once __DIR__ . "/fixtures.php";

function mysql_test_pdo(): ?PDO
{
  $dsn = getenv("TEST_MYSQL_DSN");
  if (!$dsn) return null;
  $pdo = new PDO($dsn, (string)getenv("TEST_MYSQL_USER"), (string)getenv("TEST_MYSQL_PASS"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  foreach ($pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $t) $pdo->exec("DROP TABLE `{$t}`");
  // Pre-migration production shape (columns the legacy code writes).
  $pdo->exec("CREATE TABLE spd_square_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, app_slug VARCHAR(50) NOT NULL, square_item_id VARCHAR(64) NOT NULL,
    square_variation_id VARCHAR(64) NOT NULL, slug VARCHAR(255) NULL, name VARCHAR(255) NOT NULL, description TEXT NULL,
    sku VARCHAR(100) NULL, upc VARCHAR(100) NULL, price_amount INT NOT NULL, currency_code VARCHAR(3) NOT NULL,
    primary_image_url TEXT NULL, is_featured TINYINT(1) NOT NULL DEFAULT 0, sort INT NOT NULL DEFAULT 100,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, raw_json JSON NULL,
    created_at DATETIME NULL, updated_at DATETIME NULL, UNIQUE KEY uq_item (app_slug, square_item_id)) ENGINE=InnoDB DEFAULT CHARSET=latin1");
  $pdo->exec("CREATE TABLE spd_square_product_variations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, app_slug VARCHAR(50), square_item_id VARCHAR(64), square_variation_id VARCHAR(64),
    name VARCHAR(255), sku VARCHAR(100), upc VARCHAR(100), price_amount INT NULL, currency_code VARCHAR(3) NULL, sort_order INT,
    is_deleted TINYINT(1), is_active TINYINT(1), raw_json JSON NULL, created_at DATETIME, updated_at DATETIME,
    UNIQUE KEY uq_var (app_slug, square_variation_id)) ENGINE=InnoDB DEFAULT CHARSET=latin1");
  $pdo->exec("CREATE TABLE spd_square_product_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, app_slug VARCHAR(50), square_item_id VARCHAR(64), square_image_id VARCHAR(64),
    image_url TEXT, alt_text VARCHAR(255), sort INT, is_primary TINYINT(1), raw_json JSON NULL, created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE spd_square_product_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, app_slug VARCHAR(50), square_item_id VARCHAR(64), square_category_id VARCHAR(64),
    is_primary TINYINT(1), created_at DATETIME, updated_at DATETIME, UNIQUE KEY uq_link (app_slug, square_item_id, square_category_id)) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE spd_square_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, app_slug VARCHAR(50) NOT NULL, square_category_id VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL, slug VARCHAR(255) NOT NULL, parent_square_category_id VARCHAR(64) DEFAULT NULL,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, raw_json JSON DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY uq_app_square (app_slug, square_category_id), UNIQUE KEY uq_app_slug (app_slug, slug)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  // Legacy state: an archived item the old sync left active.
  $pdo->exec("INSERT INTO spd_square_products (app_slug, square_item_id, square_variation_id, slug, name, price_amount, currency_code, is_active, created_at, updated_at)
              VALUES ('" . APP . "', 'ITEM_OLD', 'VAR_OLD', 'old-kit', 'Old Kit', 1000, 'USD', 1, NOW(), NOW())");
  return $pdo;
}

test("mysql: migration backs up tables, adds schema, and is idempotent", function () {
  $pdo = mysql_test_pdo();
  if (!$pdo) { echo "       (skipped: TEST_MYSQL_DSN not set)\n"; return; }
  $repo = new CatalogRepository($pdo);
  assert_true(count($repo->missingSchema()) > 0, "schema missing before migration");

  $r1 = $repo->applyMigrations("20261203");
  assert_same(5, count($r1["backups"]));
  assert_same(1, $r1["backups"]["spd_square_products"]["backup_rows"]);
  assert_true($r1["backups"]["spd_square_products"]["created"]);
  assert_same(["spd_square_sync_state", "spd_square_sync_runs", "spd_square_webhook_events"], $r1["created_tables"]);
  assert_same(5, count($r1["added_columns"]));
  assert_same([], $repo->missingSchema());

  $r2 = $repo->applyMigrations("20261203");
  assert_same([], $r2["created_tables"]);
  assert_same([], $r2["added_columns"]);
  assert_true(!$r2["backups"]["spd_square_products"]["created"], "existing backup kept, not overwritten");
});

test("mysql: full sync after migration hides archived/removed items and records state", function () {
  $pdo = mysql_test_pdo();
  if (!$pdo) { echo "       (skipped: TEST_MYSQL_DSN not set)\n"; return; }
  (new CatalogRepository($pdo))->applyMigrations("20261203");

  $sq = new FakeSquare();
  $sq->putCategory("CAT_SEA", "Sea Moss Gel");
  $sq->putImage("IMG_1", "https://example.test/sea.jpg");
  $sq->putItem("ITEM_SEA8", "Sea moss 8oz \u{1F30A}", [["id" => "VAR_SEA8", "price" => 1500, "track" => true]], ["categories" => ["CAT_SEA"], "images" => ["IMG_1"]]);
  $sq->putItem("ITEM_ARCH", "Discontinued Tea", [["id" => "VAR_ARCH", "price" => 900]], ["archived" => true]);
  // Production names that failed on the latin1 column (issue #23 first sync).
  $sq->putItem("ITEM_SPARK", "\u{2728} Golden Veil Balm", [["id" => "VAR_SPARK", "name" => "\u{2600}\u{FE0F} Sunset Kiss", "price" => 3000]]);
  $sq->inventory["VAR_SEA8"] = 3;
  [$runner, $repo] = make_runner($pdo, $sq);

  $res = $runner->fullSync("schedule");
  assert_same("success", $res["status"], (string)($res["error"] ?? ""));
  $active = $pdo->query("SELECT square_item_id FROM spd_square_products WHERE is_active = 1 AND is_deleted = 0 ORDER BY square_item_id")->fetchAll(PDO::FETCH_COLUMN);
  assert_same(["ITEM_SEA8", "ITEM_SPARK"], $active, "archived item hidden, legacy item no longer in Square marked deleted");
  assert_same("Golden Veil Balm", $pdo->query("SELECT name FROM spd_square_products WHERE square_item_id = 'ITEM_SPARK'")->fetchColumn());
  assert_same("Sunset Kiss", $pdo->query("SELECT name FROM spd_square_product_variations WHERE square_variation_id = 'VAR_SPARK'")->fetchColumn());
  assert_same("Sea moss 8oz", $pdo->query("SELECT name FROM spd_square_products WHERE square_item_id = 'ITEM_SEA8'")->fetchColumn(), "emoji stripped for utf8 column");
  assert_same("3.0000", (string)$pdo->query("SELECT inventory_quantity FROM spd_square_product_variations WHERE square_variation_id = 'VAR_SEA8'")->fetchColumn());
  assert_same("success", $repo->getState(APP)["last_status"]);

  // Re-run: idempotent, lock released, no duplicate rows.
  assert_same("success", $runner->fullSync("schedule")["status"]);
  assert_same("1", (string)$pdo->query("SELECT COUNT(*) FROM spd_square_product_variations WHERE square_variation_id = 'VAR_SEA8'")->fetchColumn());

  // Duplicate webhook event on a real unique key.
  assert_true($repo->recordWebhookEvent(APP, "evt-x", "catalog.version.updated", true, "{}"));
  assert_true(!$repo->recordWebhookEvent(APP, "evt-x", "catalog.version.updated", true, "{}"));
});

test("mysql: migration completes a pre-existing, incomplete webhook events table", function () {
  $pdo = mysql_test_pdo();
  if (!$pdo) { echo "       (skipped: TEST_MYSQL_DSN not set)\n"; return; }
  // Legacy table shape: only some columns, no unique key, one existing row.
  $pdo->exec("CREATE TABLE spd_square_webhook_events (id INT AUTO_INCREMENT PRIMARY KEY, event_id VARCHAR(128), status VARCHAR(20), created_at DATETIME) ENGINE=InnoDB");
  $pdo->exec("INSERT INTO spd_square_webhook_events (event_id, status, created_at) VALUES ('old-1', 'logged', NOW())");
  $repo = new CatalogRepository($pdo);
  assert_true(count($repo->missingWebhookSchema()) > 0);

  $r = $repo->applyMigrations("20261203");
  assert_true(!in_array("spd_square_webhook_events", $r["created_tables"], true), "existing table kept");
  assert_true($r["webhook_events_table"]["pre_existing"]);
  assert_true($r["webhook_events_table"]["unique_key_added"]);
  assert_same(1, $r["webhook_events_table"]["rows"], "existing row preserved");
  assert_same([], $r["webhook_events_table"]["missing_columns_after"]);
  assert_true(in_array("spd_square_webhook_events.payload_json", $r["added_columns"], true));

  assert_true($repo->recordWebhookEvent(APP, "evt-new", "catalog.version.updated", true, "{}"));
  assert_true(!$repo->recordWebhookEvent(APP, "evt-new", "catalog.version.updated", true, "{}"), "duplicate blocked by new unique key");

  $r2 = $repo->applyMigrations("20261203");
  assert_same([], $r2["added_columns"]);
  assert_true($r2["webhook_events_table"]["unique_key_present"] ?? false);
});
