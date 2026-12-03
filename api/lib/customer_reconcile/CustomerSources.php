<?php
declare(strict_types=1);

require_once __DIR__ . "/CustomerReconciler.php";
require_once __DIR__ . "/../square_sync/SquareApiClient.php";

/**
 * Read-only loaders shared by the CLI (api/cli/customer-email-reconcile.php)
 * and the token-protected dry-run endpoint. Nothing here writes anywhere.
 */
final class CustomerSources
{
  /** @var string[] notes about sources that could not be read (no customer data) */
  public array $notes = [];

  /** @return array<int, array<string, mixed>> */
  private function rows(PDO $pdo, string $label, string $sql, array $params): array
  {
    try {
      $s = $pdo->prepare($sql);
      $s->execute($params);
      return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
      $this->notes[] = "{$label}: unavailable (" . substr($e->getMessage(), 0, 120) . ")";
      return [];
    }
  }

  /** @return array<string, array<int, array<string, mixed>>> */
  public function loadLocal(PDO $pdo, string $app, bool $includeEmailLogs = false): array
  {
    $sources = [];
    $sources["spd_waitlist"] = $this->rows($pdo, "spd_waitlist", "
      SELECT email, consent, first_name, last_name, phone, source, created_at
        FROM spd_waitlist WHERE app_slug = ?", [$app]);
    $sources["legacy_spd_users"] = $this->rows($pdo, "legacy_spd_users", "
      SELECT u.email, u.first_name, u.last_name, u.phone, a.created_at, NULL AS consent
        FROM spd_users u JOIN spd_user_applications a ON a.user_id = u.id
       WHERE a.app_slug = ?", [$app]);
    if ($includeEmailLogs) {
      $sources["waitlist_confirmation_email_logs"] = $this->rows($pdo, "spd_email_logs", "
        SELECT to_email AS email, created_at, NULL AS consent
          FROM spd_email_logs WHERE endpoint LIKE 'public.waitlist%' AND success = 1", []);
    }
    return $sources;
  }

  /** @return array<int, array<string, mixed>> every customer in the Square Customer Directory (read-only) */
  public static function squareCustomers(SquareApiClient $square, int $maxPages = 1000): array
  {
    $customers = [];
    $cursor = null;
    $pages = 0;
    do {
      $resp = $square->request("GET", "customers?limit=100" . ($cursor ? "&cursor=" . rawurlencode($cursor) : ""));
      foreach ((array)($resp["customers"] ?? []) as $c) $customers[] = $c;
      $cursor = isset($resp["cursor"]) && is_string($resp["cursor"]) && $resp["cursor"] !== "" ? $resp["cursor"] : null;
    } while ($cursor !== null && ++$pages < $maxPages);
    return $customers;
  }
}
