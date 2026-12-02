<?php
declare(strict_types=1);

/**
 * Non-destructive reconciliation of customer email records (issue #23).
 *
 * Compares every place the website has stored an email address with the
 * Square Customer Directory and classifies each address. It never deletes,
 * merges or rewrites anything; the optional import step (CLI --apply) only
 * ADDS missing customers to Square after an explicit approval.
 *
 * Privacy: reports print aggregate counts and masked addresses only. Full
 * detail goes to a private file chosen by the operator, never to stdout,
 * logs, GitHub or this repository.
 */
final class CustomerReconciler
{
  public static function normalizeEmail(?string $email): ?string
  {
    if ($email === null) return null;
    $e = strtolower(trim($email));
    if ($e === "" || !filter_var($e, FILTER_VALIDATE_EMAIL)) return null;
    return $e;
  }

  /** j***@e***.com style masking for reports. */
  public static function mask(string $email): string
  {
    $parts = explode("@", $email, 2);
    if (count($parts) !== 2) return "***";
    [$local, $domain] = $parts;
    $dot = strrpos($domain, ".");
    $tld = $dot !== false ? substr($domain, $dot) : "";
    return substr($local, 0, 1) . "***@" . substr($domain, 0, 1) . "***" . $tld;
  }

  /**
   * @param array<string, array<int, array<string, mixed>>> $sources source name => rows with at least
   *        "email" and optionally "consent" (0/1/null), "first_name", "last_name", "phone", "created_at", "source"
   * @param array<int, array<string, mixed>> $squareCustomers Square Customer objects
   * @return array{summary: array<string, mixed>, records: array<int, array<string, mixed>>}
   */
  public static function reconcile(array $sources, array $squareCustomers): array
  {
    $summary = [
      "rows_by_source" => [],
      "invalid_emails" => 0,
      "duplicate_rows_within_sources" => 0,
      "unique_local_emails" => 0,
      "square_customers" => count($squareCustomers),
      "square_customers_with_email" => 0,
      "square_duplicate_email_profiles" => 0,
      "in_both" => 0,
      "local_only_recoverable" => 0,
      "local_only_with_recorded_consent" => 0,
      "local_only_without_consent" => 0,
      "square_only" => 0,
      "consent_conflicts" => 0,
      "square_unsubscribed_among_matched" => 0,
    ];

    // Index Square by normalized email (several profiles can share one).
    $square = [];
    foreach ($squareCustomers as $c) {
      $e = self::normalizeEmail(isset($c["email_address"]) ? (string)$c["email_address"] : null);
      if ($e === null) continue;
      $summary["square_customers_with_email"]++;
      $square[$e][] = $c;
    }
    foreach ($square as $list) if (count($list) > 1) $summary["square_duplicate_email_profiles"]++;

    // Merge local rows per email, keeping every source and the strongest consent evidence.
    $local = [];
    foreach ($sources as $sourceName => $rows) {
      $summary["rows_by_source"][$sourceName] = count($rows);
      foreach ($rows as $row) {
        $e = self::normalizeEmail(isset($row["email"]) ? (string)$row["email"] : null);
        if ($e === null) { $summary["invalid_emails"]++; continue; }

        if (!isset($local[$e])) {
          $local[$e] = [
            "email" => $e, "sources" => [], "rows" => 0, "consent" => null,
            "first_name" => null, "last_name" => null, "phone" => null, "first_seen" => null,
          ];
        } else {
          $summary["duplicate_rows_within_sources"]++;
        }
        $rec = &$local[$e];
        $rec["rows"]++;
        $rec["sources"][$sourceName] = true;
        if (array_key_exists("consent", $row) && $row["consent"] !== null) {
          // An explicit opt-out anywhere wins over an opt-in elsewhere.
          $c = (int)$row["consent"] === 1 ? 1 : 0;
          $rec["consent"] = $rec["consent"] === null ? $c : min($rec["consent"], $c);
        }
        foreach (["first_name", "last_name", "phone"] as $k) {
          if ($rec[$k] === null && !empty($row[$k])) $rec[$k] = (string)$row[$k];
        }
        $seen = isset($row["created_at"]) ? (string)$row["created_at"] : null;
        if ($seen !== null && ($rec["first_seen"] === null || $seen < $rec["first_seen"])) $rec["first_seen"] = $seen;
        unset($rec);
      }
    }
    $summary["unique_local_emails"] = count($local);

    $records = [];
    foreach ($local as $e => $rec) {
      $rec["sources"] = array_keys($rec["sources"]);
      $matches = $square[$e] ?? [];
      if ($matches) {
        $summary["in_both"]++;
        $unsub = false;
        foreach ($matches as $m) if (!empty($m["preferences"]["email_unsubscribed"])) $unsub = true;
        if ($unsub) $summary["square_unsubscribed_among_matched"]++;
        if ($unsub && $rec["consent"] === 1) $summary["consent_conflicts"]++;
        $rec["status"] = "in_both";
        $rec["square_customer_ids"] = array_values(array_map(fn($m) => (string)($m["id"] ?? ""), $matches));
        $rec["square_email_unsubscribed"] = $unsub;
      } else {
        $summary["local_only_recoverable"]++;
        if ($rec["consent"] === 1) $summary["local_only_with_recorded_consent"]++;
        else $summary["local_only_without_consent"]++;
        $rec["status"] = "local_only";
        $rec["square_customer_ids"] = [];
        $rec["square_email_unsubscribed"] = null;
      }
      $records[] = $rec;
    }
    foreach ($square as $e => $list) {
      if (!isset($local[$e])) $summary["square_only"]++;
    }

    usort($records, fn($a, $b) => strcmp($a["email"], $b["email"]));
    return ["summary" => $summary, "records" => $records];
  }

  /**
   * Records eligible for an approved import into Square: local-only, and
   * (unless explicitly widened) with recorded marketing consent.
   *
   * @param array<int, array<string, mixed>> $records
   * @return array<int, array<string, mixed>>
   */
  public static function importCandidates(array $records, bool $includeWithoutConsent = false): array
  {
    return array_values(array_filter($records, function ($r) use ($includeWithoutConsent) {
      if ($r["status"] !== "local_only") return false;
      return $includeWithoutConsent || $r["consent"] === 1;
    }));
  }

  /** Deterministic idempotency key: re-running an import never creates duplicates. */
  public static function idempotencyKey(string $appSlug, string $email): string
  {
    return substr(hash("sha256", "dts-customer-import|" . $appSlug . "|" . $email), 0, 45);
  }

  /** Square CreateCustomer payload. Marketing preferences are never set here. */
  public static function createCustomerPayload(string $appSlug, array $rec): array
  {
    $consent = $rec["consent"] === 1 ? "recorded on website form" : "not recorded";
    $payload = [
      "idempotency_key" => self::idempotencyKey($appSlug, $rec["email"]),
      "email_address" => $rec["email"],
      "note" => "Imported from website signup records (sources: " . implode(", ", $rec["sources"])
        . "; marketing consent " . $consent . "). Do not add to campaigns without confirming consent.",
      "reference_id" => "website-signup",
    ];
    if (!empty($rec["first_name"])) $payload["given_name"] = $rec["first_name"];
    if (!empty($rec["last_name"])) $payload["family_name"] = $rec["last_name"];
    return $payload;
  }
}
