<?php
declare(strict_types=1);

/** Customer import tests (issue #23). SYNTHETIC data only (example.test). */

require_once __DIR__ . "/harness.php";
require_once __DIR__ . "/../../api/lib/customer_reconcile/CustomerImporter.php";

/** Fake Square customers API: list (paged), create, add-to-group; scripted failures. */
final class FakeSquareCustomers
{
  public array $customers = [];
  public array $creates = [];
  public array $groupAdds = [];
  public array $failEmails = [];
  public function client(): SquareApiClient
  {
    $t = function (string $method, string $url, array $h, ?string $body) {
      $path = parse_url($url, PHP_URL_PATH);
      if ($method === "GET" && str_ends_with($path, "/customers")) {
        return ["status" => 200, "body" => json_encode(["customers" => $this->customers]), "headers" => [], "error" => null];
      }
      if ($method === "POST" && str_ends_with($path, "/customers")) {
        $p = json_decode((string)$body, true);
        if (in_array($p["email_address"], $this->failEmails, true)) {
          return ["status" => 400, "body" => json_encode(["errors" => [["code" => "INVALID"]]]), "headers" => [], "error" => null];
        }
        $id = "SQC" . (count($this->customers) + 1);
        $this->creates[] = $p;
        $this->customers[] = ["id" => $id, "email_address" => $p["email_address"]];
        return ["status" => 200, "body" => json_encode(["customer" => ["id" => $id]]), "headers" => [], "error" => null];
      }
      if ($method === "PUT" && str_contains($path, "/groups/")) {
        $this->groupAdds[] = $path;
        return ["status" => 200, "body" => "{}", "headers" => [], "error" => null];
      }
      return ["status" => 404, "body" => "{}", "headers" => [], "error" => null];
    };
    return new SquareApiClient("production", "synthetic", null, $t, static function () {}, 1, 0);
  }
}

function signups(int $n, int $offset = 0): array
{
  $rows = [];
  for ($i = 1; $i <= $n; $i++) {
    $k = $i + $offset;
    $rows[] = ["email" => "person{$k}@example.test", "consent" => 1, "first_name" => "P{$k}", "created_at" => "2026-11-01"];
  }
  return ["spd_waitlist" => $rows, "legacy_spd_users" => []];
}

function importer_db(): PDO
{
  $pdo = new PDO("sqlite::memory:");
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  return $pdo;
}

test("import backfill: refused without approved_by or with the wrong expected count; nothing created", function () {
  $sq = new FakeSquareCustomers();
  $imp = new CustomerImporter(importer_db(), $sq->client(), "shop");
  $r1 = $imp->run(signups(3), ["mode" => "backfill", "expected_count" => 3]);
  assert_same("refused", $r1["status"]);
  $r2 = $imp->run(signups(3), ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 5]);
  assert_same("refused", $r2["status"]);
  assert_same(3, $r2["candidates"]);
  assert_same([], $sq->creates);
});

test("import backfill: creates only missing, consented signups; skips customers already in Square", function () {
  $sq = new FakeSquareCustomers();
  $sq->customers = [["id" => "EXIST", "email_address" => "PERSON1@example.test"]];
  $src = signups(4);
  $src["spd_waitlist"][] = ["email" => "noconsent@example.test", "consent" => 0];
  $imp = new CustomerImporter(importer_db(), $sq->client(), "shop");
  $r = $imp->run($src, ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 3]);
  assert_same("success", $r["status"]);
  assert_same(3, $r["created"]);
  assert_same(["person2@example.test", "person3@example.test", "person4@example.test"], array_column($sq->creates, "email_address"));
  foreach ($sq->creates as $p) {
    assert_true(!array_key_exists("preferences", $p), "never sets marketing preferences");
    assert_true(str_contains($p["note"], "Do not add to campaigns"));
  }
});

test("import: re-running never creates duplicates (log + reconcile)", function () {
  $sq = new FakeSquareCustomers();
  $pdo = importer_db();
  $imp = new CustomerImporter($pdo, $sq->client(), "shop");
  $imp->run(signups(3), ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 3]);
  $again = $imp->run(signups(3), ["mode" => "auto"]);
  assert_same(0, $again["candidates"]);
  assert_same(3, count($sq->creates));
  assert_same(["3"], array_map("strval", $pdo->query("SELECT COUNT(*) FROM spd_square_customer_sync_log WHERE status='created' AND square_customer_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)), "Square ids logged for rollback");
});

test("import auto: picks up new signups, at most 10 per run; withholds a spike over 50", function () {
  $sq = new FakeSquareCustomers();
  $imp = new CustomerImporter(importer_db(), $sq->client(), "shop");
  $r = $imp->run(signups(12), ["mode" => "auto"]);
  assert_same(10, $r["created"]);
  assert_same(2, $r["deferred"]);
  $r2 = $imp->run(signups(12), ["mode" => "auto"]);
  assert_same(2, $r2["created"], "backlog drains on the next run");

  $sq2 = new FakeSquareCustomers();
  $spike = (new CustomerImporter(importer_db(), $sq2->client(), "shop"))->run(signups(51), ["mode" => "auto"]);
  assert_same("withheld", $spike["status"]);
  assert_same([], $sq2->creates);
});

test("import: one failure does not stop the rest and is retried next run", function () {
  $sq = new FakeSquareCustomers();
  $sq->failEmails = ["person2@example.test"];
  $imp = new CustomerImporter(importer_db(), $sq->client(), "shop");
  $r = $imp->run(signups(3), ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 3]);
  assert_same("partial", $r["status"]);
  assert_same(2, $r["created"]);
  assert_same(1, $r["failed"]);
  $sq->failEmails = [];
  $r2 = $imp->run(signups(3), ["mode" => "auto"]);
  assert_same(1, $r2["created"], "failed signup retried");
});

test("import: optional customer group; dry run creates nothing; output has no addresses", function () {
  $sq = new FakeSquareCustomers();
  $imp = new CustomerImporter(importer_db(), $sq->client(), "shop", "GROUP_WEB");
  $dry = $imp->run(signups(2), ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 2, "dry_run" => true]);
  assert_same("dry_run", $dry["status"]);
  assert_same([], $sq->creates);
  $r = $imp->run(signups(2), ["mode" => "backfill", "approved_by" => "Owner", "expected_count" => 2]);
  assert_same(2, $r["group_added"]);
  assert_true(!str_contains(json_encode([$dry, $r]), "@"), "counts only");
});
