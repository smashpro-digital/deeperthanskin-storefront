<?php
declare(strict_types=1);

require_once __DIR__ . "/../../api/lib/square_sync/CatalogSyncRunner.php";
require_once __DIR__ . "/../../api/lib/square_sync/SquareWebhookVerifier.php";

const APP = "test-shop";
const LOC = "LOC_ONLINE";

/** SQLite copy of the production mirror schema (columns the sync touches) + the new tables. */
function make_db(): PDO
{
  $pdo = new PDO("sqlite::memory:");
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec("
    CREATE TABLE spd_square_products (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT NOT NULL, square_item_id TEXT NOT NULL,
      square_variation_id TEXT NOT NULL, slug TEXT, name TEXT NOT NULL, description TEXT, sku TEXT, upc TEXT,
      price_amount INTEGER NOT NULL, currency_code TEXT NOT NULL, primary_image_url TEXT,
      is_featured INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 100,
      is_deleted INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, raw_json TEXT,
      last_synced_at TEXT, created_at TEXT, updated_at TEXT, UNIQUE (app_slug, square_item_id));
    CREATE TABLE spd_square_product_variations (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT, square_item_id TEXT, square_variation_id TEXT,
      name TEXT, sku TEXT, upc TEXT, price_amount INTEGER, currency_code TEXT, sort_order INTEGER,
      is_deleted INTEGER, is_active INTEGER, track_inventory INTEGER NOT NULL DEFAULT 0,
      sold_out INTEGER NOT NULL DEFAULT 0, inventory_quantity REAL, inventory_updated_at TEXT,
      raw_json TEXT, created_at TEXT, updated_at TEXT, UNIQUE (app_slug, square_variation_id));
    CREATE TABLE spd_square_product_images (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT, square_item_id TEXT, square_image_id TEXT,
      image_url TEXT, alt_text TEXT, sort INTEGER, is_primary INTEGER, raw_json TEXT, created_at TEXT, updated_at TEXT);
    CREATE TABLE spd_square_product_categories (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT, square_item_id TEXT, square_category_id TEXT,
      is_primary INTEGER, created_at TEXT, updated_at TEXT, UNIQUE (app_slug, square_item_id, square_category_id));
    CREATE TABLE spd_square_categories (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT NOT NULL, square_category_id TEXT NOT NULL, name TEXT NOT NULL,
      slug TEXT NOT NULL, parent_square_category_id TEXT, is_deleted INTEGER NOT NULL DEFAULT 0,
      is_active INTEGER NOT NULL DEFAULT 1, raw_json TEXT, created_at TEXT, updated_at TEXT,
      UNIQUE (app_slug, square_category_id), UNIQUE (app_slug, slug));
    CREATE TABLE spd_square_sync_state (
      app_slug TEXT PRIMARY KEY, last_success_at TEXT, last_attempt_at TEXT, last_status TEXT, last_error TEXT,
      consecutive_failures INTEGER NOT NULL DEFAULT 0, last_run_id INTEGER, lock_owner TEXT, locked_until TEXT,
      resync_requested INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE spd_square_sync_runs (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT, trigger_source TEXT, started_at TEXT, finished_at TEXT,
      status TEXT, stats_json TEXT, error TEXT);
    CREATE TABLE spd_square_webhook_events (
      id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT, event_id TEXT, event_type TEXT, signature_verified INTEGER,
      received_at TEXT, processed_at TEXT, status TEXT, attempts INTEGER NOT NULL DEFAULT 0, error TEXT, payload_json TEXT,
      UNIQUE (app_slug, event_id));
  ");
  return $pdo;
}

/** In-memory stand-in for the Square API. Synthetic data only. */
final class FakeSquare
{
  /** @var array<string, array> */
  public array $objects = [];
  /** @var array<string, float> variation id => IN_STOCK quantity */
  public array $inventory = [];
  /** @var int[] scripted HTTP statuses returned before normal responses (0 = transport error) */
  public array $failures = [];
  public int $pageSize = 2;
  public array $calls = [];

  public function transport(): callable
  {
    return function (string $method, string $url, array $headers, ?string $body): array {
      $this->calls[] = "$method $url";
      if ($this->failures) {
        $status = array_shift($this->failures);
        if ($status === 0) return ["status" => 0, "body" => "", "headers" => [], "error" => "Connection timed out"];
        return ["status" => $status, "body" => json_encode(["errors" => [["code" => "SIMULATED"]]]), "headers" => [], "error" => null];
      }
      $parts = parse_url($url);
      $path = $parts["path"] ?? "";
      parse_str($parts["query"] ?? "", $q);

      if (str_ends_with($path, "/catalog/list")) {
        $types = explode(",", (string)($q["types"] ?? ""));
        $all = array_values(array_filter($this->objects, fn($o) => in_array($o["type"], $types, true)));
        $offset = (int)($q["cursor"] ?? 0);
        $page = array_slice($all, $offset, $this->pageSize);
        $resp = ["objects" => $page];
        if ($offset + $this->pageSize < count($all)) $resp["cursor"] = (string)($offset + $this->pageSize);
        return ["status" => 200, "body" => json_encode($resp), "headers" => [], "error" => null];
      }

      if (str_ends_with($path, "/inventory/counts/batch-retrieve")) {
        $req = json_decode((string)$body, true);
        $counts = [];
        foreach ($req["catalog_object_ids"] as $id) {
          if (isset($this->inventory[$id])) {
            $counts[] = ["catalog_object_id" => $id, "location_id" => LOC, "state" => "IN_STOCK", "quantity" => (string)$this->inventory[$id]];
          }
        }
        return ["status" => 200, "body" => json_encode(["counts" => $counts]), "headers" => [], "error" => null];
      }

      return ["status" => 404, "body" => "{}", "headers" => [], "error" => null];
    };
  }

  public function putItem(string $id, string $name, array $variations, array $opts = []): void
  {
    $vars = [];
    foreach ($variations as $i => $v) {
      $vd = ["item_id" => $id, "name" => $v["name"] ?? "Regular", "ordinal" => $i, "pricing_type" => "FIXED_PRICING",
             "track_inventory" => $v["track"] ?? false];
      if (array_key_exists("price", $v) && $v["price"] !== null) $vd["price_money"] = ["amount" => $v["price"], "currency" => "USD"];
      if (!empty($v["sold_out"])) $vd["location_overrides"] = [["location_id" => LOC, "sold_out" => true]];
      $vars[] = ["type" => "ITEM_VARIATION", "id" => $v["id"], "present_at_all_locations" => true, "item_variation_data" => $vd];
    }
    $this->objects[$id] = [
      "type" => "ITEM", "id" => $id, "version" => time(), "is_deleted" => false,
      "present_at_all_locations" => $opts["all_locations"] ?? true,
      "present_at_location_ids" => $opts["location_ids"] ?? [],
      "item_data" => array_filter([
        "name" => $name,
        "description" => $opts["description"] ?? null,
        "is_archived" => $opts["archived"] ?? false,
        "categories" => array_map(fn($c) => ["id" => $c], $opts["categories"] ?? []),
        "image_ids" => $opts["images"] ?? [],
        "variations" => $vars,
      ], fn($v) => $v !== null),
    ];
  }

  public function putImage(string $id, string $url): void
  {
    $this->objects[$id] = ["type" => "IMAGE", "id" => $id, "image_data" => ["url" => $url, "caption" => "Synthetic image"]];
  }

  public function putCategory(string $id, string $name): void
  {
    $this->objects[$id] = ["type" => "CATEGORY", "id" => $id, "category_data" => ["name" => $name]];
  }
}

/** @return array{0: CatalogSyncRunner, 1: CatalogRepository, 2: SquareApiClient} */
function make_runner(PDO $pdo, FakeSquare $sq, ?string $location = LOC): array
{
  $client = new SquareApiClient("production", "synthetic-token", null, $sq->transport(), static function (int $ms): void {}, 4, 10);
  $repo = new CatalogRepository($pdo);
  return [new CatalogSyncRunner(APP, $client, $repo, $location), $repo, $client];
}

function product(PDO $pdo, string $itemId): ?array
{
  $s = $pdo->prepare("SELECT * FROM spd_square_products WHERE app_slug = ? AND square_item_id = ?");
  $s->execute([APP, $itemId]);
  return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

function variations(PDO $pdo, string $itemId): array
{
  $s = $pdo->prepare("SELECT * FROM spd_square_product_variations WHERE app_slug = ? AND square_item_id = ? ORDER BY sort_order");
  $s->execute([APP, $itemId]);
  return $s->fetchAll(PDO::FETCH_ASSOC);
}

function col(PDO $pdo, string $sql, array $params = []): array
{
  $s = $pdo->prepare($sql);
  $s->execute($params);
  return $s->fetchAll(PDO::FETCH_COLUMN);
}
