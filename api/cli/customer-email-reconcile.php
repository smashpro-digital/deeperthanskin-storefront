<?php
declare(strict_types=1);

/**
 * Customer email reconciliation: website records vs Square Customer Directory.
 *
 * DRY RUN (default, read-only everywhere):
 *   php api/cli/customer-email-reconcile.php --app=deeper-than-skin --report=/home/<acct>/private/dts-reconcile.csv
 *
 * Extra sources (CSV with an "email" header; optional consent, first_name,
 * last_name, created_at), e.g. an old site export or a Square export:
 *   --csv=/home/<acct>/private/old-site-export.csv   (repeatable)
 *   --include-email-logs   also use waitlist confirmation-email logs (no app column; review before import)
 *
 * APPROVED IMPORT (adds missing customers to Square; never edits or deletes):
 *   ... --apply --approved-by="Owner name" --backup-dir=/home/<acct>/private/backups [--group-id=<square group id>]
 *       [--include-without-consent]
 *
 * Guarantees:
 * - No local database writes in any mode.
 * - No Square writes unless --apply AND --approved-by AND --backup-dir are given.
 * - A JSON backup of every local source row and the Square directory snapshot
 *   is written BEFORE any import.
 * - Imports use deterministic idempotency keys, so re-running cannot duplicate.
 * - Marketing preferences are never set; by default only records with
 *   recorded consent are imported, and every imported profile carries a note.
 * - Stdout shows counts and masked addresses only. Keep report and backup
 *   files outside the web root and out of git.
 */

if (PHP_SAPI !== "cli") {
  http_response_code(404);
  exit;
}

require_once __DIR__ . "/../bootstrap/bootstrap.php";
require_once __DIR__ . "/../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../lib/square_sync/SquareApiClient.php";
require_once __DIR__ . "/../lib/customer_reconcile/CustomerReconciler.php";

$opts = getopt("", ["app:", "report:", "csv:", "include-email-logs", "apply", "approved-by:", "backup-dir:", "group-id:", "include-without-consent"]);
$app = trim((string)($opts["app"] ?? ""));
if ($app === "") {
  fwrite(STDERR, "Usage: see the header of this file. --app is required.\n");
  exit(2);
}

function private_path_ok(string $path): bool
{
  return !preg_match('#(public_html|/www/|htdocs)#i', $path);
}

/** @return array<int, array<string, mixed>> */
function load_rows(PDO $pdo, string $sql, array $params): array
{
  try {
    $s = $pdo->prepare($sql);
    $s->execute($params);
    return $s->fetchAll(PDO::FETCH_ASSOC);
  } catch (Throwable $e) {
    fwrite(STDERR, "note: source unavailable (" . substr($e->getMessage(), 0, 120) . ")\n");
    return [];
  }
}

$pdo = db();
$sources = [];
$sources["spd_waitlist"] = load_rows($pdo, "
  SELECT email, consent, first_name, last_name, phone, source, created_at
    FROM spd_waitlist WHERE app_slug = ?", [$app]);
$sources["legacy_spd_users"] = load_rows($pdo, "
  SELECT u.email, u.first_name, u.last_name, u.phone, a.created_at, NULL AS consent
    FROM spd_users u JOIN spd_user_applications a ON a.user_id = u.id
   WHERE a.app_slug = ?", [$app]);
if (array_key_exists("include-email-logs", $opts)) {
  $sources["waitlist_confirmation_email_logs"] = load_rows($pdo, "
    SELECT to_email AS email, created_at, NULL AS consent
      FROM spd_email_logs WHERE endpoint LIKE 'public.waitlist%' AND success = 1", []);
}
foreach ((array)($opts["csv"] ?? []) as $i => $csvPath) {
  $rows = [];
  if (($fh = @fopen((string)$csvPath, "r")) !== false) {
    $header = array_map(fn($h) => strtolower(trim((string)$h)), (array)fgetcsv($fh));
    while (($line = fgetcsv($fh)) !== false) {
      $row = @array_combine($header, array_pad($line, count($header), null));
      if (is_array($row)) $rows[] = $row;
    }
    fclose($fh);
  } else {
    fwrite(STDERR, "note: could not read CSV source #{$i}\n");
  }
  $sources["csv_" . ($i + 1)] = $rows;
}

// Square Customer Directory (read-only).
$cfg = commerce_load_app_config($app);
$square = SquareApiClient::fromCommerceConfig($cfg);
$customers = [];
$cursor = null;
$pages = 0;
do {
  $resp = $square->request("GET", "customers?limit=100" . ($cursor ? "&cursor=" . rawurlencode($cursor) : ""));
  foreach ((array)($resp["customers"] ?? []) as $c) $customers[] = $c;
  $cursor = $resp["cursor"] ?? null;
} while (is_string($cursor) && $cursor !== "" && ++$pages < 1000);

$result = CustomerReconciler::reconcile($sources, $customers);
$candidates = CustomerReconciler::importCandidates($result["records"], array_key_exists("include-without-consent", $opts));

$out = [
  "mode" => array_key_exists("apply", $opts) ? "apply" : "dry_run",
  "app_slug" => $app,
  "summary" => $result["summary"],
  "import_candidates" => count($candidates),
  "masked_sample_local_only" => array_map(
    fn($r) => CustomerReconciler::mask($r["email"]),
    array_slice(array_values(array_filter($result["records"], fn($r) => $r["status"] === "local_only")), 0, 5)
  ),
];

// Full detail to a private CSV only.
if (!empty($opts["report"])) {
  $reportPath = (string)$opts["report"];
  if (!private_path_ok($reportPath)) {
    fwrite(STDERR, "Refusing to write the report inside a web root. Choose a private path.\n");
    exit(2);
  }
  $fh = fopen($reportPath, "w");
  @chmod($reportPath, 0600);
  fputcsv($fh, ["email", "status", "sources", "rows", "consent", "first_seen", "square_customer_ids", "square_email_unsubscribed"]);
  foreach ($result["records"] as $r) {
    fputcsv($fh, [$r["email"], $r["status"], implode("|", $r["sources"]), $r["rows"],
      $r["consent"] === null ? "unknown" : (string)$r["consent"], $r["first_seen"],
      implode("|", $r["square_customer_ids"]), $r["square_email_unsubscribed"] === null ? "" : ($r["square_email_unsubscribed"] ? "1" : "0")]);
  }
  fclose($fh);
  $out["report_written"] = true;
}

if (!array_key_exists("apply", $opts)) {
  echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
  exit(0);
}

/* ---------------- Approved import ---------------- */
$approvedBy = trim((string)($opts["approved-by"] ?? ""));
$backupDir = rtrim(trim((string)($opts["backup-dir"] ?? "")), "/");
if ($approvedBy === "" || $backupDir === "" || !is_dir($backupDir) || !is_writable($backupDir) || !private_path_ok($backupDir)) {
  fwrite(STDERR, "--apply requires --approved-by and an existing, writable, private --backup-dir. Nothing was changed.\n");
  exit(2);
}

$stamp = gmdate("Ymd\\THis\\Z");
$backupFile = "{$backupDir}/customer-reconcile-{$app}-{$stamp}.json";
$written = file_put_contents($backupFile, json_encode([
  "created_at" => gmdate("c"), "approved_by" => $approvedBy, "app_slug" => $app,
  "local_sources" => $sources, "square_customers" => $customers,
], JSON_UNESCAPED_SLASHES));
if ($written === false) {
  fwrite(STDERR, "Backup could not be written. Nothing was changed.\n");
  exit(1);
}
@chmod($backupFile, 0600);

$groupId = trim((string)($opts["group-id"] ?? ""));
$created = $failed = 0;
foreach ($candidates as $rec) {
  try {
    $resp = $square->request("POST", "customers", CustomerReconciler::createCustomerPayload($app, $rec));
    $id = (string)($resp["customer"]["id"] ?? "");
    if ($groupId !== "" && $id !== "") {
      $square->request("PUT", "customers/" . rawurlencode($id) . "/groups/" . rawurlencode($groupId));
    }
    $created++;
  } catch (Throwable $e) {
    $failed++;
    fwrite(STDERR, "import failed for " . CustomerReconciler::mask($rec["email"]) . ": " . $e->getMessage() . "\n");
  }
}

$out["import"] = ["approved_by" => $approvedBy, "backup_written" => true, "created_or_existing" => $created, "failed" => $failed];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($failed > 0 ? 1 : 0);
