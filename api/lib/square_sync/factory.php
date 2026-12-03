<?php
declare(strict_types=1);

/**
 * Wires the catalog sync engine to the existing multi-tenant config
 * (spd_commerce_apps row or SQUARE_APP_<APP>_* environment variables,
 * see api/bootstrap/commerce_tenant.php) and the shared db() connection.
 *
 * Configuration names (values are never committed). <APP> is the upper-cased
 * app slug with non-alphanumerics replaced by "_" (deeper-than-skin ->
 * DEEPER_THAN_SKIN). Existing tenant settings are reused:
 *   spd_commerce_apps.square_access_token or COMMERCE_<APP>_SQUARE_ACCESS_TOKEN
 *   spd_commerce_apps.square_location_id  or COMMERCE_<APP>_SQUARE_LOCATION_ID
 * New settings (environment variables on the API host):
 *   COMMERCE_<APP>_SYNC_TOKEN              secret for the manual / scheduled sync endpoint
 *   COMMERCE_<APP>_WEBHOOK_SIGNATURE_KEY   from the Square Developer Dashboard
 *   COMMERCE_<APP>_WEBHOOK_URL             exact notification URL registered in Square
 * The legacy SQUARE_APP_<APP>_<KEY> prefix is still accepted as a fallback.
 * On shared hosting, prefer the server-only api/bootstrap/config.php:
 *   "square_sync" => ["deeper-than-skin" => ["SYNC_TOKEN" => "...",
 *     "WEBHOOK_SIGNATURE_KEY" => "...", "WEBHOOK_URL" => "..."]]
 */

require_once __DIR__ . "/CatalogSyncRunner.php";
require_once __DIR__ . "/SquareWebhookVerifier.php";

function square_sync_env(string $appSlug, string $key): string
{
  $slug = trim(strtoupper((string)preg_replace('/[^A-Z0-9]+/i', '_', $appSlug)), "_");
  foreach (["COMMERCE_{$slug}_", "SQUARE_APP_{$slug}_"] as $prefix) {
    $v = getenv($prefix . $key);
    if (is_string($v) && trim($v) !== "") return trim($v);
  }
  // Server-only api/bootstrap/config.php (not in git, never uploaded by the
  // deploy script, visible to both web requests and the cron CLI):
  //   "square_sync" => ["deeper-than-skin" => ["SYNC_TOKEN" => "...", ...]]
  if (function_exists("load_local_config")) {
    $cfg = load_local_config();
    $v = $cfg["square_sync"][$appSlug][$key] ?? null;
    if (is_string($v) && trim($v) !== "") return trim($v);
  }
  return "";
}

function square_sync_token(array $cfg, string $appSlug): string
{
  $t = trim((string)($cfg["sync_token"] ?? ""));
  return $t !== "" ? $t : square_sync_env($appSlug, "SYNC_TOKEN");
}

function square_sync_runner(string $appSlug, array $cfg): CatalogSyncRunner
{
  $client = SquareApiClient::fromCommerceConfig($cfg);
  $repo = new CatalogRepository(db());
  $location = (string)($cfg["square_location_id"] ?? "");
  return new CatalogSyncRunner($appSlug, $client, $repo, $location !== "" ? $location : null, static function (string $m): void {
    error_log($m);
  });
}
