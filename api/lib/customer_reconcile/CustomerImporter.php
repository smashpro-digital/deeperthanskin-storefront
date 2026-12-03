<?php
declare(strict_types=1);

require_once __DIR__ . "/CustomerSources.php";

/**
 * Adds website signups that are missing from the Square Customer Directory
 * (issue #23). Used for the one-time approved backfill and, automatically,
 * by the scheduled sync for new signups.
 *
 * Guarantees:
 * - Only CREATES Square customers. Never updates or deletes anyone, never
 *   sets marketing preferences, never writes to the signup tables.
 * - Only signups with recorded consent, and only emails not already in Square.
 * - Idempotent: every created customer is logged (email stored as a SHA-256
 *   hash, plus the Square customer id for rollback) and is never created
 *   again; Square idempotency keys are deterministic per email.
 * - Guarded: the backfill must state the expected count; automatic runs
 *   create at most AUTO_MAX_PER_RUN per run and stop entirely if the backlog
 *   looks like a spike (more than AUTO_SPIKE_LIMIT waiting).
 * - Results are counts only.
 */
final class CustomerImporter
{
  public const AUTO_MAX_PER_RUN = 10;
  public const AUTO_SPIKE_LIMIT = 50;

  private PDO $pdo;
  private SquareApiClient $square;
  private string $app;
  private ?string $groupId;

  public function __construct(PDO $pdo, SquareApiClient $square, string $app, ?string $groupId = null)
  {
    $this->pdo = $pdo;
    $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $this->square = $square;
    $this->app = $app;
    $this->groupId = $groupId !== null && trim($groupId) !== "" ? trim($groupId) : null;
  }

  public static function emailHash(string $app, string $email): string
  {
    return hash("sha256", $app . "|" . strtolower(trim($email)));
  }

  public function ensureLogTable(): void
  {
    $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === "mysql") {
      $this->pdo->exec("CREATE TABLE IF NOT EXISTS spd_square_customer_sync_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        app_slug VARCHAR(50) NOT NULL,
        email_hash CHAR(64) NOT NULL,
        square_customer_id VARCHAR(64) NULL,
        status VARCHAR(20) NOT NULL,
        error TEXT NULL,
        trigger_source VARCHAR(20) NOT NULL,
        approved_by VARCHAR(120) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY idx_customer_sync (app_slug, email_hash, status)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } else {
      $this->pdo->exec("CREATE TABLE IF NOT EXISTS spd_square_customer_sync_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT, app_slug TEXT NOT NULL, email_hash TEXT NOT NULL,
        square_customer_id TEXT NULL, status TEXT NOT NULL, error TEXT NULL, trigger_source TEXT NOT NULL,
        approved_by TEXT NULL, created_at TEXT NOT NULL)");
    }
  }

  /** @return array<string, true> hashes already created by this importer */
  private function alreadyCreated(): array
  {
    $s = $this->pdo->prepare("SELECT email_hash FROM spd_square_customer_sync_log WHERE app_slug = ? AND status = 'created'");
    $s->execute([$this->app]);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $h) $out[(string)$h] = true;
    return $out;
  }

  private function log(string $email, ?string $customerId, string $status, ?string $error, string $trigger, ?string $approvedBy): void
  {
    $this->pdo->prepare("
      INSERT INTO spd_square_customer_sync_log
        (app_slug, email_hash, square_customer_id, status, error, trigger_source, approved_by, created_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([$this->app, self::emailHash($this->app, $email), $customerId, $status, $error, $trigger, $approvedBy, gmdate("Y-m-d H:i:s")]);
  }

  /**
   * @param array<string, array<int, array<string, mixed>>> $sources local signup rows
   * @param array{mode: string, approved_by?: ?string, expected_count?: ?int, dry_run?: bool} $opts
   *        mode "backfill" (needs approved_by + expected_count) or "auto" (scheduled)
   * @return array<string, mixed> counts only
   */
  public function run(array $sources, array $opts): array
  {
    $mode = $opts["mode"] ?? "";
    if (!in_array($mode, ["backfill", "auto"], true)) throw new InvalidArgumentException("mode must be backfill or auto");
    $approvedBy = trim((string)($opts["approved_by"] ?? ""));
    if ($mode === "backfill" && $approvedBy === "") {
      return ["ok" => false, "status" => "refused", "reason" => "approved_by is required for a backfill"];
    }
    $dryRun = !empty($opts["dry_run"]);

    $this->ensureLogTable();
    $customers = CustomerSources::squareCustomers($this->square);
    $result = CustomerReconciler::reconcile($sources, $customers);
    $done = $this->alreadyCreated();
    $candidates = array_values(array_filter(
      CustomerReconciler::importCandidates($result["records"]),
      fn($r) => !isset($done[self::emailHash($this->app, $r["email"])])
    ));
    $waiting = count($candidates);

    $report = [
      "ok" => true, "mode" => $mode, "dry_run" => $dryRun, "candidates" => $waiting,
      "created" => 0, "failed" => 0, "deferred" => 0, "group_added" => 0,
      "already_in_square" => $result["summary"]["in_both"],
    ];

    if ($mode === "backfill") {
      $expected = $opts["expected_count"] ?? null;
      if (!is_int($expected) || $expected !== $waiting) {
        return array_merge($report, ["ok" => false, "status" => "refused",
          "reason" => "expected_count must equal the current number of candidates ({$waiting}); nothing was created"]);
      }
    } else {
      if ($waiting > self::AUTO_SPIKE_LIMIT) {
        return array_merge($report, ["ok" => false, "status" => "withheld",
          "reason" => "{$waiting} signups are waiting (limit " . self::AUTO_SPIKE_LIMIT . "); run an approved backfill instead"]);
      }
      if ($waiting > self::AUTO_MAX_PER_RUN) {
        $report["deferred"] = $waiting - self::AUTO_MAX_PER_RUN;
        $candidates = array_slice($candidates, 0, self::AUTO_MAX_PER_RUN);
      }
      $approvedBy = "standing approval (scheduled sync)";
    }

    if ($dryRun) return array_merge($report, ["status" => "dry_run"]);

    foreach ($candidates as $rec) {
      try {
        $resp = $this->square->request("POST", "customers", CustomerReconciler::createCustomerPayload($this->app, $rec));
        $id = (string)($resp["customer"]["id"] ?? "");
        if ($id === "") throw new RuntimeException("Square returned no customer id");
        $this->log($rec["email"], $id, "created", null, $mode, $approvedBy);
        $report["created"]++;
        if ($this->groupId !== null) {
          try {
            $this->square->request("PUT", "customers/" . rawurlencode($id) . "/groups/" . rawurlencode($this->groupId));
            $report["group_added"]++;
          } catch (Throwable $e) {
            // Group membership is optional; the customer exists either way.
          }
        }
      } catch (Throwable $e) {
        $msg = $e instanceof SquareApiException ? "Square HTTP {$e->httpStatus}" : "error";
        $this->log($rec["email"], null, "failed", $msg, $mode, $approvedBy);
        $report["failed"]++;
      }
    }

    $report["status"] = $report["failed"] > 0 ? "partial" : "success";
    return $report;
  }
}
