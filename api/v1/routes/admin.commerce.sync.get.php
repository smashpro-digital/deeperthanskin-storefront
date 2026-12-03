<?php
declare(strict_types=1);

/**
 * GET|POST /api/v1/index.php?path=admin/commerce/sync&app_slug=deeper-than-skin
 * Header:   X-Sync-Token: <COMMERCE_<APP>_SYNC_TOKEN>
 *
 * Runs a full Square -> storefront catalog reconciliation (products,
 * variations, prices, images, categories, inventory, archived and deleted
 * items) and returns the run summary.
 *
 * Callers: the scheduled reconciliation (hosting cron or GitHub Actions)
 * and SmashPro staff as the manual fallback. Fails closed when no sync
 * token is configured. `token` in the query string is still accepted for
 * older cron entries, but the header keeps it out of access logs.
 *
 * Optional:
 *   trigger=schedule|manual       recorded in sync history (default manual)
 *   allow_mass_removal=1          confirm a large intentional catalog cleanup
 *   services=1                    also refresh the services mirror (legacy step)
 *   migrate=1                     first back up the catalog tables (dated _bak_ copies)
 *                                 and apply the additive schema change; safe to repeat
 *
 * Responses: 200 success / warning / skipped_locked, 502 failed, 401, 503.
 */

require_once __DIR__ . "/../../bootstrap/bootstrap.php";
require_once __DIR__ . "/../../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../../lib/square_sync/factory.php";

$method = strtoupper((string)($_SERVER["REQUEST_METHOD"] ?? "GET"));
if (!in_array($method, ["GET", "POST"], true)) {
  fail_json("Method Not Allowed", 405, ["path" => "/admin/commerce/sync"]);
}

$appSlug = commerce_get_app_slug();
if (!$appSlug) fail_json("app_slug is required", 400);

$cfg = commerce_load_app_config($appSlug);

$expected = square_sync_token($cfg, $appSlug);
if ($expected === "") {
  fail_json("Sync token not configured on the server", 503, ["setting" => "COMMERCE_<APP>_SYNC_TOKEN"]);
}
$provided = (string)($_SERVER["HTTP_X_SYNC_TOKEN"] ?? ($_GET["token"] ?? ""));
if ($provided === "" || !hash_equals($expected, $provided)) {
  fail_json("Unauthorized", 401);
}

@set_time_limit(300);

$trigger = (string)($_GET["trigger"] ?? "manual");
if (!in_array($trigger, ["schedule", "manual", "cron"], true)) $trigger = "manual";

// ?migrate=1 (token-protected): back up the catalog tables and apply the
// additive schema change before syncing. Safe to repeat.
$migration = null;
if ((string)($_GET["migrate"] ?? "") === "1") {
  try {
    $migration = (new CatalogRepository(db()))->applyMigrations();
  } catch (Throwable $e) {
    http_response_code(500);
    header("Cache-Control: no-store");
    echo json_encode(["ok" => false, "stage" => "migration", "error" => $e->getMessage()], JSON_UNESCAPED_SLASHES);
    exit;
  }
}

$result = square_sync_runner($appSlug, $cfg)->fullSync($trigger, [
  "allow_mass_removal" => ((string)($_GET["allow_mass_removal"] ?? "") === "1"),
  "allow_location_hiding" => ((string)($_GET["allow_location_hiding"] ?? "") === "1"),
]);

// Optional legacy step: services are still mirrored by their own endpoint.
if ((string)($_GET["services"] ?? "") === "1") {
  $base = trim((string)($cfg["api_base_url"] ?? "")) ?: "https://smashpro.app/api/v1/index.php";
  $url = $base . "?" . http_build_query(["path" => "public/commerce/services", "app_slug" => $appSlug, "sync_db" => 1]);
  $ctx = stream_context_create(["http" => ["timeout" => 60, "ignore_errors" => true]]);
  $body = @file_get_contents($url, false, $ctx);
  $json = is_string($body) ? json_decode($body, true) : null;
  $result["services"] = ["ok" => is_array($json) ? (bool)($json["ok"] ?? false) : false];
}

$status = (string)($result["status"] ?? "failed");
$http = $status === "failed" ? 502 : 200;

http_response_code($http);
header("Cache-Control: no-store");
if ($migration !== null) $result["migration"] = $migration;

// customers=1: also add new consented website signups to Square (counts only).
if ((string)($_GET["customers"] ?? "") === "1") {
  require_once __DIR__ . "/../../lib/customer_reconcile/CustomerImporter.php";
  try {
    $importer = new CustomerImporter(db(), SquareApiClient::fromCommerceConfig($cfg), $appSlug, square_sync_env($appSlug, "CUSTOMER_GROUP_ID"));
    $result["customers"] = $importer->run((new CustomerSources())->loadLocal(db(), $appSlug), ["mode" => "auto"]);
  } catch (Throwable $e) {
    $result["customers"] = ["ok" => false, "error" => "customer sync failed"];
  }
}
echo json_encode(array_merge(["ok" => $status !== "failed", "app_slug" => $appSlug], $result), JSON_UNESCAPED_SLASHES);
exit;
