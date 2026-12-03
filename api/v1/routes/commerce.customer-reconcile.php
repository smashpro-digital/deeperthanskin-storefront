<?php
declare(strict_types=1);

/**
 * GET|POST /api/v1/index.php?path=admin/commerce/customer-reconcile&app_slug=deeper-than-skin
 * Header:   X-Sync-Token: <same token as the catalog sync>
 *
 * READ-ONLY dry run of the customer email reconciliation (issue #23):
 * compares website signup records (spd_waitlist, legacy spd_users) with the
 * Square Customer Directory and returns AGGREGATE COUNTS ONLY. No email
 * addresses, names or other customer data are ever returned, and nothing
 * is written to the database or to Square. Importing missing customers is a
 * separate, explicitly approved CLI step (api/cli/customer-email-reconcile.php --apply).
 *
 * Optional: include_email_logs=1 also counts waitlist confirmation-email logs.
 * Requires the Square token to have CUSTOMERS_READ.
 */

require_once __DIR__ . "/../../bootstrap/bootstrap.php";
require_once __DIR__ . "/../../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../../lib/square_sync/factory.php";
require_once __DIR__ . "/../../lib/customer_reconcile/CustomerSources.php";

$method = strtoupper((string)($_SERVER["REQUEST_METHOD"] ?? "GET"));
if (!in_array($method, ["GET", "POST"], true)) fail_json("Method Not Allowed", 405);

$appSlug = commerce_get_app_slug();
if (!$appSlug) fail_json("app_slug is required", 400);
$cfg = commerce_load_app_config($appSlug);

$expected = square_sync_token($cfg, $appSlug);
if ($expected === "") fail_json("Sync token not configured on the server", 503);
$provided = (string)($_SERVER["HTTP_X_SYNC_TOKEN"] ?? "");
if ($provided === "" || !hash_equals($expected, $provided)) fail_json("Unauthorized", 401);

@set_time_limit(300);
header("Cache-Control: no-store");

$loader = new CustomerSources();
$sources = $loader->loadLocal(db(), $appSlug, (string)($_GET["include_email_logs"] ?? "") === "1");

try {
  $customers = CustomerSources::squareCustomers(SquareApiClient::fromCommerceConfig($cfg));
} catch (Throwable $e) {
  $code = $e instanceof SquareApiException ? $e->httpStatus : 0;
  http_response_code(502);
  echo json_encode([
    "ok" => false,
    "mode" => "dry_run",
    "error" => "Could not read the Square Customer Directory",
    "square_http_status" => $code,
    "hint" => in_array($code, [401, 403], true) ? "Give the Square access token the CUSTOMERS_READ permission." : null,
    "local_rows_by_source" => array_map("count", $sources),
  ]);
  exit;
}

$result = CustomerReconciler::reconcile($sources, $customers);
echo json_encode([
  "ok" => true,
  "mode" => "dry_run",
  "app_slug" => $appSlug,
  "summary" => $result["summary"],
  "import_candidates_with_recorded_consent" => count(CustomerReconciler::importCandidates($result["records"])),
  "import_candidates_including_unconfirmed_consent" => count(CustomerReconciler::importCandidates($result["records"], true)),
  "source_notes" => $loader->notes,
  "privacy" => "Aggregate counts only. Detailed review and any import use the server CLI with an explicit approval.",
], JSON_UNESCAPED_SLASHES);
exit;
