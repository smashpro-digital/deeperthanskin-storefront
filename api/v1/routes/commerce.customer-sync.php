<?php
declare(strict_types=1);

/**
 * POST /api/v1/index.php?path=admin/commerce/customer-sync&app_slug=deeper-than-skin
 * Header: X-Sync-Token: <sync token>
 *
 * Adds website signups missing from the Square Customer Directory (issue #23).
 * Only creates customers (never edits or deletes, never sets marketing
 * preferences). Response contains counts only.
 *
 * Params:
 *   mode=backfill&approved_by=<name>&expected_count=<n>   one-time approved import;
 *        refused unless expected_count equals the current number of candidates
 *   mode=auto                                            same as the scheduled run
 *        (at most 10 per run, withheld if more than 50 are waiting)
 *   dry_run=1                                            report what would happen
 * (Route file is not named admin.* because .gitignore excludes those.)
 */

require_once __DIR__ . "/../../bootstrap/bootstrap.php";
require_once __DIR__ . "/../../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../../lib/square_sync/factory.php";
require_once __DIR__ . "/../../lib/customer_reconcile/CustomerImporter.php";

if (strtoupper((string)($_SERVER["REQUEST_METHOD"] ?? "")) !== "POST") fail_json("Method Not Allowed", 405);

$appSlug = commerce_get_app_slug();
if (!$appSlug) fail_json("app_slug is required", 400);
$cfg = commerce_load_app_config($appSlug);

$expected = square_sync_token($cfg, $appSlug);
if ($expected === "") fail_json("Sync token not configured on the server", 503);
$provided = (string)($_SERVER["HTTP_X_SYNC_TOKEN"] ?? "");
if ($provided === "" || !hash_equals($expected, $provided)) fail_json("Unauthorized", 401);

@set_time_limit(300);
header("Cache-Control: no-store");

$mode = (string)($_GET["mode"] ?? "");
$expectedCount = isset($_GET["expected_count"]) && ctype_digit((string)$_GET["expected_count"]) ? (int)$_GET["expected_count"] : null;

try {
  $loader = new CustomerSources();
  $sources = $loader->loadLocal(db(), $appSlug);
  $importer = new CustomerImporter(db(), SquareApiClient::fromCommerceConfig($cfg), $appSlug, square_sync_env($appSlug, "CUSTOMER_GROUP_ID"));
  $result = $importer->run($sources, [
    "mode" => $mode,
    "approved_by" => (string)($_GET["approved_by"] ?? ""),
    "expected_count" => $expectedCount,
    "dry_run" => (string)($_GET["dry_run"] ?? "") === "1",
  ]);
} catch (InvalidArgumentException $e) {
  fail_json($e->getMessage(), 400);
} catch (Throwable $e) {
  $code = $e instanceof SquareApiException ? $e->httpStatus : 0;
  http_response_code(502);
  echo json_encode(["ok" => false, "error" => "Customer sync failed", "square_http_status" => $code,
    "hint" => in_array($code, [401, 403], true) ? "The Square token needs CUSTOMERS_READ and CUSTOMERS_WRITE." : null]);
  exit;
}

if (($result["ok"] ?? false) === false) http_response_code(409);
echo json_encode($result, JSON_UNESCAPED_SLASHES);
exit;
