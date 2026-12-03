<?php
declare(strict_types=1);

/**
 * Regression tests for the Square -> storefront catalog sync (issue #23).
 * All data is synthetic; no network or real Square account is used.
 */

require_once __DIR__ . "/harness.php";
require_once __DIR__ . "/fixtures.php";

function seed_basic(FakeSquare $sq): void
{
  $sq->putCategory("CAT_JUICE", "Cold-Pressed Juices");
  $sq->putImage("IMG_GREEN", "https://example.test/green.jpg");
  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "name" => "16 oz", "price" => 900]], [
    "description" => "Synthetic test juice", "categories" => ["CAT_JUICE"], "images" => ["IMG_GREEN"],
  ]);
}

test("product creation: a new Square item appears with price, variation, image and category", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);

  $res = $runner->fullSync("test");
  assert_same("success", $res["status"]);
  $p = product($pdo, "ITEM_GREEN");
  assert_true($p !== null, "product row missing");
  assert_same("Green Glow Juice", $p["name"]);
  assert_same(900, (int)$p["price_amount"]);
  assert_same(1, (int)$p["is_active"]);
  assert_same("https://example.test/green.jpg", $p["primary_image_url"]);
  assert_same(["CAT_JUICE"], col($pdo, "SELECT square_category_id FROM spd_square_product_categories WHERE square_item_id = 'ITEM_GREEN'"));
  assert_same(["cold-pressed-juices"], col($pdo, "SELECT slug FROM spd_square_categories"));
});

test("product update: name, description and price edits propagate; slug is preserved for existing URLs", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");

  $sq->putItem("ITEM_GREEN", "Green Glow Juice (Large)", [["id" => "VAR_GREEN_16", "name" => "16 oz", "price" => 1100]], [
    "description" => "Updated synthetic description", "categories" => ["CAT_JUICE"], "images" => ["IMG_GREEN"],
  ]);
  $runner->fullSync("test");
  $p = product($pdo, "ITEM_GREEN");
  assert_same("Green Glow Juice (Large)", $p["name"]);
  assert_same("Updated synthetic description", $p["description"]);
  assert_same(1100, (int)$p["price_amount"]);
  assert_same("green-glow-juice", $p["slug"], "slug must not change");
});

test("price and variation changes: variations added/removed and lowest price recomputed", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");

  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [
    ["id" => "VAR_GREEN_32", "name" => "32 oz", "price" => 1600],
    ["id" => "VAR_GREEN_8", "name" => "8 oz", "price" => 500],
  ], ["categories" => ["CAT_JUICE"], "images" => ["IMG_GREEN"]]);
  $runner->fullSync("test");

  $vars = variations($pdo, "ITEM_GREEN");
  assert_same(["VAR_GREEN_32", "VAR_GREEN_8"], array_column($vars, "square_variation_id"), "old variation removed, new ones present");
  $p = product($pdo, "ITEM_GREEN");
  assert_same("VAR_GREEN_8", $p["square_variation_id"]);
  assert_same(500, (int)$p["price_amount"]);
});

test("inventory: tracked stock of zero marks the variation sold out; restock clears it", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_MOSS", "Sea Moss Gel", [["id" => "VAR_MOSS", "price" => 2500, "track" => true]]);
  $sq->inventory["VAR_MOSS"] = 0;
  [$runner] = make_runner($pdo, $sq);

  $res = $runner->fullSync("test");
  assert_same(1, $res["stats"]["inventory_counts_applied"]);
  assert_same(1, (int)variations($pdo, "ITEM_MOSS")[0]["sold_out"]);

  $sq->inventory["VAR_MOSS"] = 12;
  $runner->fullSync("test");
  $v = variations($pdo, "ITEM_MOSS")[0];
  assert_same(0, (int)$v["sold_out"]);
  assert_same(12.0, (float)$v["inventory_quantity"]);
});

test("inventory webhook: inventory.count.updated updates stock without a full sync", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_MOSS", "Sea Moss Gel", [["id" => "VAR_MOSS", "price" => 2500, "track" => true]]);
  $sq->inventory["VAR_MOSS"] = 4;
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  $callsBefore = count($sq->calls);

  $res = $runner->handleEvent(["type" => "inventory.count.updated", "data" => ["object" => ["inventory_counts" => [
    ["catalog_object_id" => "VAR_MOSS", "location_id" => LOC, "state" => "IN_STOCK", "quantity" => "0"],
    ["catalog_object_id" => "VAR_MOSS", "location_id" => "OTHER_LOCATION", "state" => "IN_STOCK", "quantity" => "99"],
  ]]]]);
  assert_same(1, $res["inventory_counts_applied"], "other locations are ignored");
  assert_same(1, (int)variations($pdo, "ITEM_MOSS")[0]["sold_out"]);
  assert_same($callsBefore, count($sq->calls), "no Square API calls needed");
});

test("sold-out toggle: a location override marks the variation sold out", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_HIB", "Hibiscus Glow", [["id" => "VAR_HIB", "price" => 700, "sold_out" => true]]);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  assert_same(1, (int)variations($pdo, "ITEM_HIB")[0]["sold_out"]);
});

test("product archival: item_data.is_archived hides the product (legacy sync kept it live)", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  assert_same(1, (int)product($pdo, "ITEM_GREEN")["is_active"]);

  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "price" => 900]], ["archived" => true]);
  $res = $runner->fullSync("test");
  assert_same(0, (int)product($pdo, "ITEM_GREEN")["is_active"]);
  assert_same(1, $res["stats"]["hidden_reasons"]["archived"] ?? 0);

  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "price" => 900]], ["archived" => false]);
  $runner->fullSync("test");
  assert_same(1, (int)product($pdo, "ITEM_GREEN")["is_active"], "unarchiving restores it");
});

test("product deletion: an item removed from Square is marked deleted on the next sync", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  for ($i = 1; $i <= 4; $i++) $sq->putItem("ITEM_$i", "Synthetic $i", [["id" => "VAR_$i", "price" => 100 * $i]]);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");

  unset($sq->objects["ITEM_GREEN"]);
  $res = $runner->fullSync("test");
  assert_same(1, $res["stats"]["items_deleted"]);
  $p = product($pdo, "ITEM_GREEN");
  assert_same(1, (int)$p["is_deleted"]);
  assert_same(0, (int)$p["is_active"]);
});

test("location: items not sold at the online location are hidden", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_POPUP", "Pop-up Only", [["id" => "VAR_POPUP", "price" => 300]], ["all_locations" => false, "location_ids" => ["POPUP_LOC"]]);
  $sq->putItem("ITEM_ONLINE", "Online Item", [["id" => "VAR_ONLINE", "price" => 300]], ["all_locations" => false, "location_ids" => [LOC]]);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  assert_same(0, (int)product($pdo, "ITEM_POPUP")["is_active"]);
  assert_same(1, (int)product($pdo, "ITEM_ONLINE")["is_active"]);
});

test("image sync: changing and removing images updates the storefront", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");

  $sq->putImage("IMG_NEW", "https://example.test/new.jpg");
  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "price" => 900]], ["images" => ["IMG_NEW", "IMG_GREEN"]]);
  $runner->fullSync("test");
  assert_same("https://example.test/new.jpg", product($pdo, "ITEM_GREEN")["primary_image_url"]);
  assert_same(["IMG_NEW", "IMG_GREEN"], col($pdo, "SELECT square_image_id FROM spd_square_product_images WHERE square_item_id = 'ITEM_GREEN' ORDER BY sort"));

  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "price" => 900]], ["images" => []]);
  $runner->fullSync("test");
  assert_same(null, product($pdo, "ITEM_GREEN")["primary_image_url"]);
  assert_same([], col($pdo, "SELECT square_image_id FROM spd_square_product_images WHERE square_item_id = 'ITEM_GREEN'"));
});

test("categories: new categories appear; categories deleted in Square are deactivated", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  $sq->putCategory("CAT_KITS", "Detox Kits");
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  assert_same(2, count(col($pdo, "SELECT id FROM spd_square_categories WHERE is_active = 1")));

  unset($sq->objects["CAT_KITS"]);
  $runner->fullSync("test");
  assert_same(["CAT_KITS"], col($pdo, "SELECT square_category_id FROM spd_square_categories WHERE is_deleted = 1"));
});

test("pagination: every page of the catalog is read", function () {
  $pdo = make_db(); $sq = new FakeSquare(); $sq->pageSize = 3;
  for ($i = 1; $i <= 10; $i++) $sq->putItem("ITEM_$i", "Synthetic $i", [["id" => "VAR_$i", "price" => 100]]);
  [$runner] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same(10, $res["stats"]["items_fetched"]);
  assert_same(10, $res["stats"]["items_upserted"]);
  assert_same(4, count(array_filter($sq->calls, fn($c) => str_contains($c, "catalog/list"))));
});

test("unpriced items: never inserted; an existing product that loses its price is hidden", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_VAR", "Variable Price", [["id" => "VAR_V", "price" => null]]);
  $sq->putItem("ITEM_P", "Priced", [["id" => "VAR_P", "price" => 400]]);
  [$runner] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same(null, product($pdo, "ITEM_VAR"));
  assert_same(1, $res["stats"]["items_skipped"]);

  $sq->putItem("ITEM_P", "Priced", [["id" => "VAR_P", "price" => null]]);
  $runner->fullSync("test");
  assert_same(0, (int)product($pdo, "ITEM_P")["is_active"]);
});

test("duplicate webhook delivery is detected by event_id", function () {
  $pdo = make_db();
  $repo = new CatalogRepository($pdo);
  assert_true($repo->recordWebhookEvent(APP, "evt-1", "catalog.version.updated", true, "{}"), "first delivery is new");
  assert_true(!$repo->recordWebhookEvent(APP, "evt-1", "catalog.version.updated", true, "{}"), "redelivery is a duplicate");
  assert_true($repo->recordWebhookEvent("other-app", "evt-1", "catalog.version.updated", true, "{}"), "event ids are per tenant");
  assert_same(1, count(col($pdo, "SELECT id FROM spd_square_webhook_events WHERE app_slug = ?", [APP])));
});

test("catalog webhook triggers a full sync that picks up the change", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  $sq->putItem("ITEM_NEW", "Brand New Kit", [["id" => "VAR_NEW", "price" => 4500]]);
  $res = $runner->handleEvent(["type" => "catalog.version.updated", "event_id" => "evt-2"]);
  assert_same("success", $res["status"]);
  assert_same("webhook", $res["stats"]["trigger"]);
  assert_same(1, (int)product($pdo, "ITEM_NEW")["is_active"]);
});

test("missed webhook recovery: the scheduled reconciliation catches changes no webhook announced", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("schedule");
  // Owner edits Square while the webhook endpoint was unreachable: no event recorded.
  $sq->putItem("ITEM_GREEN", "Green Glow Juice", [["id" => "VAR_GREEN_16", "price" => 950]], ["images" => ["IMG_GREEN"]]);
  $sq->putItem("ITEM_MISSED", "Missed Product", [["id" => "VAR_MISSED", "price" => 1200]]);
  $runner->fullSync("schedule");
  assert_same(950, (int)product($pdo, "ITEM_GREEN")["price_amount"]);
  assert_same(1, (int)product($pdo, "ITEM_MISSED")["is_active"]);
});

test("API outage: transient 5xx/429/timeouts are retried with backoff and the sync succeeds", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  $sq->failures = [503, 429, 0];
  [$runner, , $client] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same("success", $res["status"]);
  assert_same(3, $client->retryCount);
  assert_true(product($pdo, "ITEM_GREEN") !== null);
});

test("API outage: persistent failure leaves the catalog untouched and is recorded", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner, $repo] = make_runner($pdo, $sq);
  $runner->fullSync("test");

  $sq->failures = [500, 500, 500, 500]; // maxAttempts = 4 in make_runner()
  $res = $runner->fullSync("test");
  assert_same("failed", $res["status"]);
  assert_true(str_contains((string)$res["error"], "HTTP 500"), "error mentions status");
  assert_same(1, (int)product($pdo, "ITEM_GREEN")["is_active"], "live catalog kept");
  $state = $repo->getState(APP);
  assert_same(1, (int)$state["consecutive_failures"]);
  assert_same("failed", $state["last_status"]);
  assert_true($state["last_success_at"] !== null, "last success timestamp preserved");

  $runner->fullSync("test");
  assert_same(0, (int)$repo->getState(APP)["consecutive_failures"], "recovery resets the failure counter");
});

test("auth errors (401) are not retried", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  $sq->failures = [401];
  [$runner, , $client] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same("failed", $res["status"]);
  assert_same(0, $client->retryCount);
});

test("safety: an empty catalog response never wipes the storefront", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  $sq->objects = [];
  $res = $runner->fullSync("test");
  assert_same("failed", $res["status"]);
  assert_same(1, (int)product($pdo, "ITEM_GREEN")["is_active"]);
});

test("safety: mass disappearance is withheld unless explicitly confirmed", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  for ($i = 1; $i <= 20; $i++) $sq->putItem("ITEM_$i", "Synthetic $i", [["id" => "VAR_$i", "price" => 100]]);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  for ($i = 1; $i <= 15; $i++) unset($sq->objects["ITEM_$i"]);

  $res = $runner->fullSync("test");
  assert_same("warning", $res["status"]);
  assert_same(0, $res["stats"]["items_deleted"]);
  assert_same(20, count(col($pdo, "SELECT id FROM spd_square_products WHERE is_active = 1")));

  $res = $runner->fullSync("manual", ["allow_mass_removal" => true]);
  assert_same(15, $res["stats"]["items_deleted"]);
});

test("locking: a concurrent run is skipped and a resync is requested", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner, $repo] = make_runner($pdo, $sq);
  assert_true($repo->acquireLock(APP, "other-process", 600));
  $res = $runner->fullSync("webhook");
  assert_same("skipped_locked", $res["status"]);
  assert_same(1, (int)$repo->getState(APP)["resync_requested"]);
  $repo->releaseLock(APP, "other-process");
  assert_same("success", $runner->fullSync("schedule")["status"]);
  assert_same(0, (int)$repo->getState(APP)["resync_requested"]);
});

test("sync history and last-success timestamp are recorded", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner, $repo] = make_runner($pdo, $sq);
  $runner->fullSync("schedule");
  $state = $repo->getState(APP);
  assert_same("success", $state["last_status"]);
  assert_true(!empty($state["last_success_at"]));
  assert_same(["schedule"], col($pdo, "SELECT trigger_source FROM spd_square_sync_runs"));
  assert_same(["active_products" => 1, "hidden_products" => 0], $repo->catalogCounts(APP));
});

test("idempotency: re-running the same sync produces no duplicate rows", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  for ($i = 0; $i < 3; $i++) $runner->fullSync("test");
  assert_same(["1"], array_map("strval", col($pdo, "SELECT COUNT(*) FROM spd_square_products")));
  assert_same(["1"], array_map("strval", col($pdo, "SELECT COUNT(*) FROM spd_square_product_variations")));
  assert_same(["1"], array_map("strval", col($pdo, "SELECT COUNT(*) FROM spd_square_product_images")));
  assert_same(["1"], array_map("strval", col($pdo, "SELECT COUNT(*) FROM spd_square_product_categories")));
});

test("migration check: a missing table is reported instead of a half-run sync", function () {
  $pdo = make_db(); $pdo->exec("DROP TABLE spd_square_sync_runs");
  $sq = new FakeSquare(); seed_basic($sq);
  [$runner] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same("failed", $res["status"]);
  assert_true(str_contains($res["error"], "migration"));
  assert_same([], $sq->calls, "Square is not called");
});

test("webhook signature: valid accepted, tampered body / wrong URL / missing key rejected", function () {
  $key = "synthetic-signature-key";
  $url = "https://api.example.test/api/v1/index.php?path=public/commerce/square/webhook&app_slug=test-shop";
  $body = '{"event_id":"evt-9","type":"catalog.version.updated"}';
  $sig = SquareWebhookVerifier::sign($key, $url, $body);
  assert_true(SquareWebhookVerifier::isValid($key, $url, $body, $sig));
  assert_true(!SquareWebhookVerifier::isValid($key, $url, $body . " ", $sig), "tampered body");
  assert_true(!SquareWebhookVerifier::isValid($key, $url . "&x=1", $body, $sig), "different URL");
  assert_true(!SquareWebhookVerifier::isValid("", $url, $body, $sig), "missing key fails closed");
  assert_true(!SquareWebhookVerifier::isValid($key, $url, $body, ""), "missing header");
});

test("category page regression (issue #23 screenshot): new items added to an existing category all appear", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putCategory("CAT_SEAMOSS", "Sea Moss Gel");
  $sq->putItem("ITEM_SM_OLD", "Sea Moss Gel", [["id" => "VAR_SM_OLD", "price" => 3000]], ["categories" => ["CAT_SEAMOSS"]]);
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test"); // mirror holds one product, like production

  // Owner later adds the collection in Square; the old site never re-synced.
  foreach (["CROWN" => "Crimson Crown", "SAPPHIRE" => "Sapphire Sovereign", "ROYAL" => "Royal Immunity"] as $k => $name) {
    $sq->putItem("ITEM_SM_$k", "$name Sea Moss Gel", [["id" => "VAR_SM_$k", "price" => 3000]], ["categories" => ["CAT_SEAMOSS"]]);
  }
  // One item categorized only through its reporting category.
  $sq->putItem("ITEM_SM_OCEAN", "Ocean Dominion Sea Moss Gel", [["id" => "VAR_SM_OCEAN", "price" => 3000]]);
  $sq->objects["ITEM_SM_OCEAN"]["item_data"]["reporting_category"] = ["id" => "CAT_SEAMOSS"];

  $runner->fullSync("schedule");
  $linked = col($pdo, "
    SELECT p.square_item_id FROM spd_square_products p
    JOIN spd_square_product_categories pc ON pc.square_item_id = p.square_item_id AND pc.app_slug = p.app_slug
    WHERE pc.square_category_id = 'CAT_SEAMOSS' AND p.is_active = 1 AND p.is_deleted = 0 ORDER BY p.square_item_id");
  assert_same(["ITEM_SM_CROWN", "ITEM_SM_OCEAN", "ITEM_SM_OLD", "ITEM_SM_ROYAL", "ITEM_SM_SAPPHIRE"], $linked);
});

test("location guard: a wrong location ID does not empty the storefront", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  for ($i = 1; $i <= 6; $i++) {
    $sq->putItem("ITEM_$i", "Synthetic $i", [["id" => "VAR_$i", "price" => 100]], ["all_locations" => false, "location_ids" => ["REAL_ONLINE_LOC"]]);
  }
  [$runner] = make_runner($pdo, $sq, "WRONG_LOC");
  $res = $runner->fullSync("test");
  assert_same("warning", $res["status"]);
  assert_true(!empty($res["stats"]["location_filter_ignored"]));
  assert_same(6, $res["stats"]["items_hidden_by_location"]);
  assert_same("WRONG_LOC", $res["stats"]["configured_location_id"]);
  assert_same(["REAL_ONLINE_LOC"], $res["stats"]["location_hidden_items"][0]["present_at_location_ids"]);
  assert_same(6, count(col($pdo, "SELECT id FROM spd_square_products WHERE is_active = 1")), "products stay visible");

  $res = $runner->fullSync("manual", ["allow_location_hiding" => true]);
  assert_same(0, count(col($pdo, "SELECT id FROM spd_square_products WHERE is_active = 1")), "explicit confirmation applies it");
});

test("diagnostics: visible items with no category are counted", function () {
  $pdo = make_db(); $sq = new FakeSquare(); seed_basic($sq);
  $sq->putItem("ITEM_NOCAT", "Uncategorized", [["id" => "VAR_NOCAT", "price" => 100]]);
  [$runner] = make_runner($pdo, $sq);
  $res = $runner->fullSync("test");
  assert_same(1, $res["stats"]["items_without_category"]);
});

test("sold-out override at another location does not mark the storefront variation sold out", function () {
  $pdo = make_db(); $sq = new FakeSquare();
  $sq->putItem("ITEM_MULTI", "Multi-location Juice", [["id" => "VAR_MULTI", "price" => 800, "track" => true]]);
  $sq->objects["ITEM_MULTI"]["item_data"]["variations"][0]["item_variation_data"]["location_overrides"] = [
    ["location_id" => "MARKET_POPUP", "sold_out" => true],
  ];
  $sq->inventory["VAR_MULTI"] = 7;
  [$runner] = make_runner($pdo, $sq);
  $runner->fullSync("test");
  assert_same(0, (int)variations($pdo, "ITEM_MULTI")[0]["sold_out"], "full sync");

  $runner->handleEvent(["type" => "inventory.count.updated", "data" => ["object" => ["inventory_counts" => [
    ["catalog_object_id" => "VAR_MULTI", "location_id" => LOC, "state" => "IN_STOCK", "quantity" => "6"],
  ]]]]);
  assert_same(0, (int)variations($pdo, "ITEM_MULTI")[0]["sold_out"], "inventory webhook");
});

test("visibility rules used by the live category fallback hide archived and off-location items", function () {
  $sq = new FakeSquare();
  $sq->putItem("ITEM_ARCH", "Archived", [["id" => "VAR_A", "price" => 100]], ["archived" => true]);
  $sq->putItem("ITEM_ELSE", "Elsewhere", [["id" => "VAR_E", "price" => 100]], ["all_locations" => false, "location_ids" => ["OTHER"]]);
  $sq->putItem("ITEM_OK", "Visible", [["id" => "VAR_OK", "price" => 100]]);
  $visible = [];
  foreach (["ITEM_ARCH", "ITEM_ELSE", "ITEM_OK"] as $id) {
    $m = CatalogMapper::mapItem($sq->objects[$id], LOC);
    if ($m && $m["is_visible"]) $visible[] = $id;
  }
  assert_same(["ITEM_OK"], $visible);
});

test("sync settings can come from the server-only config.php", function () {
  require_once __DIR__ . "/../../api/lib/square_sync/factory.php";
  if (!function_exists("load_local_config")) {
    function load_local_config(): array {
      return ["square_sync" => ["test-shop" => ["SYNC_TOKEN" => " from-config "]]];
    }
  }
  assert_same("from-config", square_sync_env("test-shop", "SYNC_TOKEN"));
  assert_same("", square_sync_env("test-shop", "WEBHOOK_URL"));
  putenv("COMMERCE_TEST_SHOP_SYNC_TOKEN=from-env");
  assert_same("from-env", square_sync_env("test-shop", "SYNC_TOKEN"), "environment wins");
  putenv("COMMERCE_TEST_SHOP_SYNC_TOKEN");
});

test("names are stored as ASCII like the legacy sync (latin1 name columns)", function () {
  assert_same("Golden Veil Balm", CatalogMapper::dbName("\u{2728} Golden Veil Balm"));
  assert_same("Sunrise Tonic", CatalogMapper::dbName("\u{2600}\u{FE0F} Sunrise Tonic"));
  assert_same("Creme Brulee Butter", CatalogMapper::dbName("Cr\u{E8}me Br\u{FB}l\u{E9}e Butter"));
  assert_same("4 for $30", CatalogMapper::dbName("4 for $30"));
  assert_same(null, CatalogMapper::dbName("\u{2728}"));
  assert_same("Sovereign Sea Collection", CatalogMapper::dbName("Sovereign Sea\u{2122} Collection"));
  assert_same("Hearts' Bloom - OEuvre", CatalogMapper::dbName("Hearts\u{2019} Bloom \u{2013} \u{0152}uvre"));
});
