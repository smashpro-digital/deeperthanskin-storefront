<?php
declare(strict_types=1);

/**
 * GET /api/v1/index.php?path=public/commerce/sync-status&app_slug=deeper-than-skin
 *
 * Public, read-only health of the Square catalog sync. Contains no secrets,
 * error text or customer data: just timestamps, a health label and counts.
 * Used by the scheduled monitor and by SmashPro staff.
 *
 * health:
 *   healthy       last success within STALE_AFTER_MINUTES
 *   degraded      last run finished with warnings (e.g. removal withheld)
 *   stale         no success within STALE_AFTER_MINUTES
 *   failing       3+ consecutive failed runs
 *   never_synced  no successful run recorded yet
 */

require_once __DIR__ . "/../../bootstrap/bootstrap.php";
require_once __DIR__ . "/../../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../../lib/square_sync/factory.php";

const STALE_AFTER_MINUTES = 60;

$appSlug = commerce_get_app_slug();
if (!$appSlug) fail_json("app_slug is required", 400);

try {
  $repo = new CatalogRepository(db());
  $state = $repo->getState($appSlug);
  $counts = $repo->catalogCounts($appSlug);
} catch (Throwable $e) {
  fail_json("Sync status unavailable", 503, ["hint" => "Has sql/2026-12-02_square_catalog_sync.sql been applied?"]);
}

$lastSuccess = $state["last_success_at"] ?? null;
$failures = (int)($state["consecutive_failures"] ?? 0);
$ageMinutes = $lastSuccess ? (int)floor((time() - strtotime($lastSuccess . " UTC")) / 60) : null;

if ($failures >= 3) $health = "failing";
elseif ($lastSuccess === null) $health = "never_synced";
elseif ($ageMinutes > STALE_AFTER_MINUTES) $health = "stale";
elseif (($state["last_status"] ?? "") === "warning") $health = "degraded";
else $health = "healthy";

header("Cache-Control: no-store");
echo json_encode([
  "ok" => true,
  "app_slug" => $appSlug,
  "health" => $health,
  "last_success_at" => $lastSuccess ? gmdate("c", strtotime($lastSuccess . " UTC")) : null,
  "last_attempt_at" => !empty($state["last_attempt_at"]) ? gmdate("c", strtotime($state["last_attempt_at"] . " UTC")) : null,
  "last_status" => $state["last_status"] ?? null,
  "minutes_since_success" => $ageMinutes,
  "consecutive_failures" => $failures,
  "stale_after_minutes" => STALE_AFTER_MINUTES,
  "active_products" => $counts["active_products"],
  "hidden_products" => $counts["hidden_products"],
], JSON_UNESCAPED_SLASHES);
exit;
