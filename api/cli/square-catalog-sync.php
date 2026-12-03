<?php
declare(strict_types=1);

/**
 * Scheduled / manual Square catalog reconciliation (CLI).
 *
 *   php api/cli/square-catalog-sync.php --app=deeper-than-skin [--allow-mass-removal]
 *
 * Intended for the hosting control panel's cron (free on the existing host):
 *   0,15,30,45 * * * * php /home/<account>/public_html/smashpro.app/api/cli/square-catalog-sync.php --app=deeper-than-skin
 *
 * Exit codes: 0 success/warning/skipped, 1 failed, 2 usage error.
 */

if (PHP_SAPI !== "cli") {
  http_response_code(404);
  exit;
}

require_once __DIR__ . "/../bootstrap/bootstrap.php";
require_once __DIR__ . "/../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../lib/square_sync/factory.php";

$opts = getopt("", ["app:", "allow-mass-removal", "migrate"]);
$app = isset($opts["app"]) ? trim((string)$opts["app"]) : "";
if ($app === "") {
  fwrite(STDERR, "Usage: php square-catalog-sync.php --app=<app_slug> [--allow-mass-removal]\n");
  exit(2);
}

$cfg = commerce_load_app_config($app);
if (array_key_exists("migrate", $opts)) {
  echo json_encode(["migration" => (new CatalogRepository(db()))->applyMigrations()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
}
$result = square_sync_runner($app, $cfg)->fullSync("cron", [
  "allow_mass_removal" => array_key_exists("allow-mass-removal", $opts),
]);

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit(($result["status"] ?? "failed") === "failed" ? 1 : 0);
