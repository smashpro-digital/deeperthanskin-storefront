<?php
declare(strict_types=1);

/**
 * Persistence for the Square catalog mirror and sync bookkeeping.
 *
 * SQL is deliberately portable (MySQL/MariaDB in production, SQLite in the
 * automated tests): no ON DUPLICATE KEY, no NOW(); timestamps are passed in.
 * Each item is written in its own transaction so one bad item cannot leave
 * another half-written.
 */
final class CatalogRepository
{
  private PDO $pdo;
  /** @var callable */
  private $clock;

  public function __construct(PDO $pdo, ?callable $clock = null)
  {
    $this->pdo = $pdo;
    $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $this->clock = $clock ?? static fn(): int => time();
  }

  public function now(int $offsetSeconds = 0): string
  {
    return gmdate("Y-m-d H:i:s", (int)($this->clock)() + $offsetSeconds);
  }

  public function pdo(): PDO
  {
    return $this->pdo;
  }

  /* ---------------------------------------------------------------
     Schema check
  --------------------------------------------------------------- */

  /** @return string[] missing "table.column" entries */
  public function missingSchema(): array
  {
    $required = [
      "spd_square_products" => ["square_item_id", "last_synced_at"],
      "spd_square_product_variations" => ["square_variation_id", "track_inventory", "sold_out", "inventory_quantity"],
      "spd_square_product_images" => ["square_image_id"],
      "spd_square_product_categories" => ["square_category_id"],
      "spd_square_categories" => ["square_category_id"],
      "spd_square_sync_state" => ["locked_until", "last_success_at"],
      "spd_square_sync_runs" => ["stats_json"],
      "spd_square_webhook_events" => ["event_id", "status"],
    ];
    $missing = [];
    foreach ($required as $table => $cols) {
      foreach ($cols as $col) {
        try {
          $this->pdo->query("SELECT {$col} FROM {$table} LIMIT 0");
        } catch (Throwable $e) {
          $missing[] = "{$table}.{$col}";
        }
      }
    }
    return $missing;
  }

  /**
   * MySQL/MariaDB only: back up the catalog tables, then apply the additive
   * schema from sql/2026-12-02_square_catalog_sync.sql. Idempotent: existing
   * backups, tables and columns are left as they are. Never drops or
   * rewrites data. Called only from the token-protected sync endpoint
   * (?migrate=1) or the CLI (--migrate).
   *
   * @return array{backups: array<string, array{created: bool, live_rows: int, backup_rows: int}>, created_tables: string[], added_columns: string[]}
   */
  public function applyMigrations(?string $backupSuffix = null): array
  {
    $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== "mysql") {
      throw new RuntimeException("applyMigrations supports MySQL/MariaDB only (driver: {$driver})");
    }
    $suffix = $backupSuffix ?? gmdate("Ymd", (int)($this->clock)());
    if (!preg_match('/^[0-9]{8}$/', $suffix)) throw new InvalidArgumentException("Invalid backup suffix");

    $tableExists = function (string $t): bool {
      $s = $this->pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
      $s->execute([$t]);
      return (bool)$s->fetchColumn();
    };
    $columnExists = function (string $t, string $c): bool {
      $s = $this->pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
      $s->execute([$t, $c]);
      return (bool)$s->fetchColumn();
    };
    $count = fn(string $t): int => (int)$this->pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();

    $report = ["backups" => [], "created_tables" => [], "added_columns" => []];

    // 1. Backups (same database, dated copies).
    foreach (["spd_square_products", "spd_square_product_variations", "spd_square_product_images",
              "spd_square_product_categories", "spd_square_categories"] as $t) {
      if (!$tableExists($t)) continue;
      $bak = "{$t}_bak_{$suffix}";
      $created = false;
      if (!$tableExists($bak)) {
        $this->pdo->exec("CREATE TABLE `{$bak}` AS SELECT * FROM `{$t}`");
        $created = true;
      }
      $report["backups"][$t] = ["backup_table" => $bak, "created" => $created, "live_rows" => $count($t), "backup_rows" => $count($bak)];
      if ($created && $report["backups"][$t]["live_rows"] !== $report["backups"][$t]["backup_rows"]) {
        throw new RuntimeException("Backup row count mismatch for {$t}; migration stopped before any schema change.");
      }
    }

    // 2. New tables.
    $tables = [
      "spd_square_sync_state" => "CREATE TABLE spd_square_sync_state (
        app_slug VARCHAR(50) NOT NULL, last_success_at DATETIME NULL, last_attempt_at DATETIME NULL,
        last_status VARCHAR(20) NULL, last_error TEXT NULL, consecutive_failures INT NOT NULL DEFAULT 0,
        last_run_id BIGINT UNSIGNED NULL, lock_owner VARCHAR(32) NULL, locked_until DATETIME NULL,
        resync_requested TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (app_slug)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "spd_square_sync_runs" => "CREATE TABLE spd_square_sync_runs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, app_slug VARCHAR(50) NOT NULL, trigger_source VARCHAR(40) NOT NULL,
        started_at DATETIME NOT NULL, finished_at DATETIME NULL, status VARCHAR(20) NOT NULL, stats_json TEXT NULL,
        error TEXT NULL, PRIMARY KEY (id), KEY idx_sync_runs_app_started (app_slug, started_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "spd_square_webhook_events" => "CREATE TABLE spd_square_webhook_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, app_slug VARCHAR(50) NOT NULL, event_id VARCHAR(128) NOT NULL,
        event_type VARCHAR(80) NOT NULL, signature_verified TINYINT(1) NOT NULL DEFAULT 0, received_at DATETIME NOT NULL,
        processed_at DATETIME NULL, status VARCHAR(20) NOT NULL, attempts INT NOT NULL DEFAULT 0, error TEXT NULL,
        payload_json MEDIUMTEXT NULL, PRIMARY KEY (id), UNIQUE KEY uq_webhook_event (app_slug, event_id),
        KEY idx_webhook_status (app_slug, status, received_at)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tables as $t => $ddl) {
      if ($tableExists($t)) continue;
      $this->pdo->exec($ddl);
      $report["created_tables"][] = $t;
    }

    // 2b. A webhook events table that already existed (from earlier work)
    // may lack columns or the duplicate-protection key: complete it.
    $report["webhook_events_table"] = ["pre_existing" => !in_array("spd_square_webhook_events", $report["created_tables"], true)];
    if ($report["webhook_events_table"]["pre_existing"]) {
      $defs = [
        "app_slug" => "VARCHAR(50) NULL", "event_id" => "VARCHAR(128) NULL", "event_type" => "VARCHAR(80) NULL",
        "signature_verified" => "TINYINT(1) NOT NULL DEFAULT 0", "received_at" => "DATETIME NULL",
        "processed_at" => "DATETIME NULL", "status" => "VARCHAR(20) NULL", "attempts" => "INT NOT NULL DEFAULT 0",
        "error" => "TEXT NULL", "payload_json" => "MEDIUMTEXT NULL",
      ];
      foreach ($defs as $c => $def) {
        if ($columnExists("spd_square_webhook_events", $c)) continue;
        $this->pdo->exec("ALTER TABLE `spd_square_webhook_events` ADD COLUMN `{$c}` {$def}");
        $report["added_columns"][] = "spd_square_webhook_events.{$c}";
      }
      // Unique (app_slug, event_id) for idempotency, only if no duplicates exist.
      $hasKey = false;
      $idx = $this->pdo->query("SHOW INDEX FROM `spd_square_webhook_events`")->fetchAll(PDO::FETCH_ASSOC);
      $uniq = [];
      foreach ($idx as $r) if ((int)$r["Non_unique"] === 0) $uniq[$r["Key_name"]][(int)$r["Seq_in_index"]] = $r["Column_name"];
      foreach ($uniq as $cols) { ksort($cols); if (array_values($cols) === ["app_slug", "event_id"]) $hasKey = true; }
      if (!$hasKey) {
        $dupes = (int)$this->pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM spd_square_webhook_events GROUP BY app_slug, event_id HAVING COUNT(*) > 1) d")->fetchColumn();
        if ($dupes === 0) {
          $this->pdo->exec("ALTER TABLE `spd_square_webhook_events` ADD UNIQUE KEY uq_webhook_event (app_slug, event_id)");
          $report["webhook_events_table"]["unique_key_added"] = true;
        } else {
          $report["webhook_events_table"]["unique_key_added"] = false;
          $report["webhook_events_table"]["duplicate_groups"] = $dupes;
        }
      } else {
        $report["webhook_events_table"]["unique_key_added"] = false;
        $report["webhook_events_table"]["unique_key_present"] = true;
      }
      $report["webhook_events_table"]["rows"] = $count("spd_square_webhook_events");
    }
    $report["webhook_events_table"]["missing_columns_after"] = $this->missingWebhookSchema();

    // 3. New columns.
    $columns = [
      ["spd_square_products", "last_synced_at", "DATETIME NULL"],
      ["spd_square_product_variations", "track_inventory", "TINYINT(1) NOT NULL DEFAULT 0"],
      ["spd_square_product_variations", "sold_out", "TINYINT(1) NOT NULL DEFAULT 0"],
      ["spd_square_product_variations", "inventory_quantity", "DECIMAL(14,4) NULL"],
      ["spd_square_product_variations", "inventory_updated_at", "DATETIME NULL"],
    ];
    foreach ($columns as [$t, $c, $def]) {
      if (!$tableExists($t) || $columnExists($t, $c)) continue;
      $this->pdo->exec("ALTER TABLE `{$t}` ADD COLUMN `{$c}` {$def}");
      $report["added_columns"][] = "{$t}.{$c}";
    }

    return $report;
  }

  /** Columns the webhook handler writes. Checked separately so an incomplete
   *  legacy events table never blocks catalog syncs. */
  public const WEBHOOK_EVENT_COLUMNS = [
    "id", "app_slug", "event_id", "event_type", "signature_verified", "received_at",
    "processed_at", "status", "attempts", "error", "payload_json",
  ];

  /** @return string[] missing webhook-event columns (all of them if the table is absent) */
  public function missingWebhookSchema(): array
  {
    $missing = [];
    foreach (self::WEBHOOK_EVENT_COLUMNS as $col) {
      try {
        $this->pdo->query("SELECT {$col} FROM spd_square_webhook_events LIMIT 0");
      } catch (Throwable $e) {
        $missing[] = $col;
      }
    }
    return $missing;
  }

  /* ---------------------------------------------------------------
     Locking + sync state
  --------------------------------------------------------------- */

  private function ensureStateRow(string $app): void
  {
    $stmt = $this->pdo->prepare("SELECT 1 FROM spd_square_sync_state WHERE app_slug = ?");
    $stmt->execute([$app]);
    if ($stmt->fetchColumn()) return;
    try {
      $this->pdo->prepare("INSERT INTO spd_square_sync_state (app_slug, consecutive_failures) VALUES (?, 0)")
        ->execute([$app]);
    } catch (PDOException $e) {
      // Another process inserted it first; that is fine.
    }
  }

  public function acquireLock(string $app, string $owner, int $ttlSeconds): bool
  {
    $this->ensureStateRow($app);
    $stmt = $this->pdo->prepare("
      UPDATE spd_square_sync_state
         SET lock_owner = ?, locked_until = ?
       WHERE app_slug = ?
         AND (locked_until IS NULL OR locked_until < ?)
    ");
    $stmt->execute([$owner, $this->now($ttlSeconds), $app, $this->now()]);
    return $stmt->rowCount() === 1;
  }

  public function releaseLock(string $app, string $owner): void
  {
    $this->pdo->prepare("
      UPDATE spd_square_sync_state SET lock_owner = NULL, locked_until = NULL
       WHERE app_slug = ? AND lock_owner = ?
    ")->execute([$app, $owner]);
  }

  /** @return array<string, mixed> */
  public function getState(string $app): array
  {
    $this->ensureStateRow($app);
    $stmt = $this->pdo->prepare("SELECT * FROM spd_square_sync_state WHERE app_slug = ?");
    $stmt->execute([$app]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
  }

  public function startRun(string $app, string $trigger): int
  {
    $this->pdo->prepare("
      INSERT INTO spd_square_sync_runs (app_slug, trigger_source, started_at, status)
      VALUES (?, ?, ?, 'running')
    ")->execute([$app, $trigger, $this->now()]);
    $id = (int)$this->pdo->lastInsertId();
    $this->pdo->prepare("UPDATE spd_square_sync_state SET last_attempt_at = ?, last_run_id = ? WHERE app_slug = ?")
      ->execute([$this->now(), $id, $app]);
    return $id;
  }

  public function finishRun(string $app, int $runId, string $status, array $stats, ?string $error): void
  {
    $now = $this->now();
    $this->pdo->prepare("
      UPDATE spd_square_sync_runs SET finished_at = ?, status = ?, stats_json = ?, error = ? WHERE id = ?
    ")->execute([$now, $status, json_encode($stats, JSON_UNESCAPED_SLASHES), $error, $runId]);

    if ($status === "success" || $status === "warning") {
      $this->pdo->prepare("
        UPDATE spd_square_sync_state
           SET last_success_at = ?, last_status = ?, last_error = ?, consecutive_failures = 0
         WHERE app_slug = ?
      ")->execute([$now, $status, $error, $app]);
    } else {
      $this->pdo->prepare("
        UPDATE spd_square_sync_state
           SET last_status = ?, last_error = ?, consecutive_failures = consecutive_failures + 1
         WHERE app_slug = ?
      ")->execute([$status, $error, $app]);
    }
  }

  /* ---------------------------------------------------------------
     Webhook events (idempotency)
  --------------------------------------------------------------- */

  /**
   * Records a webhook event. Returns false when the event_id was already
   * recorded (duplicate delivery), true when it is new.
   */
  public function recordWebhookEvent(string $app, string $eventId, string $type, bool $verified, string $payload): bool
  {
    $stmt = $this->pdo->prepare("SELECT status FROM spd_square_webhook_events WHERE app_slug = ? AND event_id = ?");
    $stmt->execute([$app, $eventId]);
    if ($stmt->fetchColumn() !== false) return false;

    try {
      $this->pdo->prepare("
        INSERT INTO spd_square_webhook_events
          (app_slug, event_id, event_type, signature_verified, received_at, status, attempts, payload_json)
        VALUES (?, ?, ?, ?, ?, 'received', 0, ?)
      ")->execute([$app, $eventId, $type, $verified ? 1 : 0, $this->now(), $payload]);
    } catch (PDOException $e) {
      return false; // unique (app_slug, event_id) hit by a concurrent delivery
    }
    return true;
  }

  public function markWebhookEvent(string $app, string $eventId, string $status, ?string $error = null): void
  {
    $this->pdo->prepare("
      UPDATE spd_square_webhook_events
         SET status = ?, error = ?, processed_at = ?, attempts = attempts + 1
       WHERE app_slug = ? AND event_id = ?
    ")->execute([$status, $error, $this->now(), $app, $eventId]);
  }

  /* ---------------------------------------------------------------
     Catalog writes
  --------------------------------------------------------------- */

  /** @return array<string, int> square_item_id => is_active for current rows */
  public function activeItemIds(string $app): array
  {
    $stmt = $this->pdo->prepare("
      SELECT square_item_id FROM spd_square_products WHERE app_slug = ? AND is_active = 1 AND is_deleted = 0
    ");
    $stmt->execute([$app]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string)$id] = 1;
    return $out;
  }

  public function upsertCategory(string $app, array $c): void
  {
    $now = $this->now();
    $stmt = $this->pdo->prepare("SELECT id, slug FROM spd_square_categories WHERE app_slug = ? AND square_category_id = ?");
    $stmt->execute([$app, $c["square_category_id"]]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
      // Keep the existing slug: changing it would break live category URLs.
      $this->pdo->prepare("
        UPDATE spd_square_categories
           SET name = ?, parent_square_category_id = ?, is_deleted = ?, is_active = ?, raw_json = ?, updated_at = ?
         WHERE id = ?
      ")->execute([
        $c["name"], $c["parent_square_category_id"], $c["is_deleted"] ? 1 : 0, $c["is_active"] ? 1 : 0,
        $c["raw_json"], $now, $row["id"],
      ]);
      return;
    }

    $slug = $this->uniqueCategorySlug($app, (string)$c["slug"], (string)$c["square_category_id"]);
    $this->pdo->prepare("
      INSERT INTO spd_square_categories
        (app_slug, square_category_id, name, slug, parent_square_category_id, is_deleted, is_active, raw_json, created_at, updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
      $app, $c["square_category_id"], $c["name"], $slug, $c["parent_square_category_id"],
      $c["is_deleted"] ? 1 : 0, $c["is_active"] ? 1 : 0, $c["raw_json"], $now, $now,
    ]);
  }

  private function uniqueCategorySlug(string $app, string $slug, string $squareId): string
  {
    $stmt = $this->pdo->prepare("SELECT 1 FROM spd_square_categories WHERE app_slug = ? AND slug = ?");
    $stmt->execute([$app, $slug]);
    if (!$stmt->fetchColumn()) return $slug;
    return $slug . "-" . strtolower(substr(preg_replace('/[^A-Za-z0-9]/', '', $squareId) ?? "", -6));
  }

  /**
   * @param array<string, string> $imageUrls  square_image_id => url
   * @param array<string, ?string> $imageCaptions
   * @param array<string, string> $imageRaw
   * @return string one of: upserted, deactivated, skipped
   */
  public function writeItem(string $app, array $item, array $imageUrls, array $imageCaptions = [], array $imageRaw = []): string
  {
    $now = $this->now();
    $itemId = $item["square_item_id"];
    $best = $item["best_variation"];

    $this->pdo->beginTransaction();
    try {
      $stmt = $this->pdo->prepare("SELECT id FROM spd_square_products WHERE app_slug = ? AND square_item_id = ?");
      $stmt->execute([$app, $itemId]);
      $existingId = $stmt->fetchColumn();

      $primaryImageUrl = null;
      foreach ($item["image_ids"] as $iid) {
        if (isset($imageUrls[$iid])) { $primaryImageUrl = $imageUrls[$iid]; break; }
      }

      if ($best === null) {
        // Nothing purchasable. Hide an existing row; never insert a priceless one.
        if ($existingId !== false) {
          $this->pdo->prepare("
            UPDATE spd_square_products
               SET name = COALESCE(?, name), description = ?, is_deleted = ?, is_active = 0,
                   raw_json = ?, last_synced_at = ?, updated_at = ?
             WHERE id = ?
          ")->execute([$item["name"], $item["description"], $item["is_deleted"] ? 1 : 0, $item["raw_json"], $now, $now, $existingId]);
          $this->pdo->commit();
          return "deactivated";
        }
        $this->pdo->commit();
        return "skipped";
      }

      $values = [
        $best["square_variation_id"], $item["slug"], $item["name"] ?? $itemId, $item["description"],
        $best["sku"], $best["upc"], $best["price_amount"], $best["currency_code"], $primaryImageUrl,
        $item["is_deleted"] ? 1 : 0, $item["is_visible"] ? 1 : 0, $item["raw_json"], $now, $now,
      ];

      if ($existingId !== false) {
        // slug is intentionally not updated so existing product URLs keep working.
        $this->pdo->prepare("
          UPDATE spd_square_products
             SET square_variation_id = ?, slug = COALESCE(slug, ?), name = ?, description = ?, sku = ?, upc = ?,
                 price_amount = ?, currency_code = ?, primary_image_url = ?, is_deleted = ?, is_active = ?,
                 raw_json = ?, last_synced_at = ?, updated_at = ?
           WHERE id = ?
        ")->execute(array_merge($values, [$existingId]));
      } else {
        $this->pdo->prepare("
          INSERT INTO spd_square_products
            (square_variation_id, slug, name, description, sku, upc, price_amount, currency_code, primary_image_url,
             is_deleted, is_active, raw_json, last_synced_at, updated_at, app_slug, square_item_id, is_featured, sort, created_at)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 100, ?)
        ")->execute(array_merge($values, [$app, $itemId, $now]));
      }

      // Children: replace wholesale so removed variations/images/categories disappear.
      $this->replaceVariations($app, $itemId, $item["variations"], $now);
      $this->replaceCategoryLinks($app, $itemId, $item["category_ids"], $now);
      $this->replaceImages($app, $itemId, $item["image_ids"], $imageUrls, $imageCaptions, $imageRaw, $now);

      $this->pdo->commit();
      return $item["is_visible"] ? "upserted" : "deactivated";
    } catch (Throwable $e) {
      if ($this->pdo->inTransaction()) $this->pdo->rollBack();
      throw $e;
    }
  }

  /** @param array<int, array<string, mixed>> $variations */
  private function replaceVariations(string $app, string $itemId, array $variations, string $now): void
  {
    // Preserve last-known inventory so a catalog sync does not blank counts.
    $prev = $this->pdo->prepare("
      SELECT square_variation_id, inventory_quantity FROM spd_square_product_variations
       WHERE app_slug = ? AND square_item_id = ?
    ");
    $prev->execute([$app, $itemId]);
    $qty = [];
    foreach ($prev->fetchAll(PDO::FETCH_ASSOC) as $r) $qty[(string)$r["square_variation_id"]] = $r["inventory_quantity"];

    $this->pdo->prepare("DELETE FROM spd_square_product_variations WHERE app_slug = ? AND square_item_id = ?")
      ->execute([$app, $itemId]);

    $ins = $this->pdo->prepare("
      INSERT INTO spd_square_product_variations
        (app_slug, square_item_id, square_variation_id, name, sku, upc, price_amount, currency_code, sort_order,
         is_deleted, is_active, track_inventory, sold_out, inventory_quantity, raw_json, created_at, updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($variations as $v) {
      $q = $v["inventory_quantity"] ?? ($qty[$v["square_variation_id"]] ?? null);
      $soldOut = $v["sold_out"] || ($v["track_inventory"] && $q !== null && (float)$q <= 0);
      $ins->execute([
        $app, $itemId, $v["square_variation_id"], $v["name"], $v["sku"], $v["upc"], $v["price_amount"],
        $v["currency_code"], $v["sort_order"], $v["is_deleted"] ? 1 : 0, $v["is_active"] ? 1 : 0,
        $v["track_inventory"] ? 1 : 0, $soldOut ? 1 : 0, $q, $v["raw_json"], $now, $now,
      ]);
    }
  }

  /** @param string[] $categoryIds */
  private function replaceCategoryLinks(string $app, string $itemId, array $categoryIds, string $now): void
  {
    $this->pdo->prepare("DELETE FROM spd_square_product_categories WHERE app_slug = ? AND square_item_id = ?")
      ->execute([$app, $itemId]);
    $ins = $this->pdo->prepare("
      INSERT INTO spd_square_product_categories (app_slug, square_item_id, square_category_id, is_primary, created_at, updated_at)
      VALUES (?, ?, ?, ?, ?, ?)
    ");
    foreach (array_values($categoryIds) as $i => $cid) {
      $ins->execute([$app, $itemId, $cid, $i === 0 ? 1 : 0, $now, $now]);
    }
  }

  /**
   * @param string[] $imageIds
   * @param array<string, string> $urls
   * @param array<string, ?string> $captions
   * @param array<string, string> $raw
   */
  private function replaceImages(string $app, string $itemId, array $imageIds, array $urls, array $captions, array $raw, string $now): void
  {
    $this->pdo->prepare("DELETE FROM spd_square_product_images WHERE app_slug = ? AND square_item_id = ?")
      ->execute([$app, $itemId]);
    $ins = $this->pdo->prepare("
      INSERT INTO spd_square_product_images
        (app_slug, square_item_id, square_image_id, image_url, alt_text, sort, is_primary, raw_json, created_at, updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $sort = 0;
    foreach ($imageIds as $iid) {
      if (!isset($urls[$iid])) continue;
      $sort++;
      $ins->execute([$app, $itemId, $iid, $urls[$iid], $captions[$iid] ?? null, $sort, $sort === 1 ? 1 : 0, $raw[$iid] ?? null, $now, $now]);
    }
  }

  /**
   * Marks items that no longer exist in Square (hard-deleted) as deleted.
   *
   * @param string[] $itemIds
   */
  public function markItemsDeleted(string $app, array $itemIds): int
  {
    if (count($itemIds) === 0) return 0;
    $now = $this->now();
    $stmt = $this->pdo->prepare("
      UPDATE spd_square_products SET is_deleted = 1, is_active = 0, last_synced_at = ?, updated_at = ?
       WHERE app_slug = ? AND square_item_id = ?
    ");
    $n = 0;
    foreach ($itemIds as $id) {
      $stmt->execute([$now, $now, $app, $id]);
      $n += $stmt->rowCount();
    }
    return $n;
  }

  /** @param string[] $seenCategoryIds */
  public function markMissingCategoriesDeleted(string $app, array $seenCategoryIds): int
  {
    $stmt = $this->pdo->prepare("SELECT square_category_id FROM spd_square_categories WHERE app_slug = ? AND is_deleted = 0");
    $stmt->execute([$app]);
    $seen = array_flip($seenCategoryIds);
    $upd = $this->pdo->prepare("
      UPDATE spd_square_categories SET is_deleted = 1, is_active = 0, updated_at = ? WHERE app_slug = ? AND square_category_id = ?
    ");
    $n = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
      if (isset($seen[(string)$cid])) continue;
      $upd->execute([$this->now(), $app, $cid]);
      $n++;
    }
    return $n;
  }

  /**
   * Applies an inventory count for a variation (from batch-retrieve or webhook).
   * Returns the number of rows updated (0 when the variation is unknown).
   */
  public function applyInventoryCount(string $app, string $variationId, ?float $quantity, ?string $locationId = null): int
  {
    $stmt = $this->pdo->prepare("
      SELECT id, track_inventory, raw_json FROM spd_square_product_variations
       WHERE app_slug = ? AND square_variation_id = ?
    ");
    $stmt->execute([$app, $variationId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $n = 0;
    foreach ($rows as $r) {
      $overrideSoldOut = false;
      $raw = json_decode((string)($r["raw_json"] ?? ""), true);
      foreach ((array)($raw["item_variation_data"]["location_overrides"] ?? []) as $o) {
        // Only the storefront's location counts; sold out elsewhere is irrelevant.
        if ($locationId !== null && $locationId !== "" && ($o["location_id"] ?? null) !== $locationId) continue;
        if (!empty($o["sold_out"])) $overrideSoldOut = true;
      }
      $soldOut = $overrideSoldOut || ((int)$r["track_inventory"] === 1 && $quantity !== null && $quantity <= 0);
      $this->pdo->prepare("
        UPDATE spd_square_product_variations
           SET inventory_quantity = ?, sold_out = ?, inventory_updated_at = ?
         WHERE id = ?
      ")->execute([$quantity, $soldOut ? 1 : 0, $this->now(), $r["id"]]);
      $n++;
    }
    return $n;
  }

  /** @return string[] variation ids that track inventory */
  public function trackedVariationIds(string $app): array
  {
    $stmt = $this->pdo->prepare("
      SELECT DISTINCT square_variation_id FROM spd_square_product_variations
       WHERE app_slug = ? AND track_inventory = 1 AND is_deleted = 0
    ");
    $stmt->execute([$app]);
    return array_map("strval", $stmt->fetchAll(PDO::FETCH_COLUMN));
  }

  /** @return array<string, mixed> counts used by the public status endpoint */
  public function catalogCounts(string $app): array
  {
    $stmt = $this->pdo->prepare("
      SELECT
        SUM(CASE WHEN is_active = 1 AND is_deleted = 0 THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN is_active = 0 OR is_deleted = 1 THEN 1 ELSE 0 END) AS hidden
      FROM spd_square_products WHERE app_slug = ?
    ");
    $stmt->execute([$app]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return ["active_products" => (int)($r["active"] ?? 0), "hidden_products" => (int)($r["hidden"] ?? 0)];
  }
}
