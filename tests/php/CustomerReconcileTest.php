<?php
declare(strict_types=1);

/**
 * Customer email reconciliation tests. SYNTHETIC addresses only
 * (example.test is a reserved domain); never put real customer data here.
 */

require_once __DIR__ . "/harness.php";
require_once __DIR__ . "/../../api/lib/customer_reconcile/CustomerReconciler.php";

function synthetic_sources(): array
{
  return [
    "spd_waitlist" => [
      ["email" => "Alpha@Example.test ", "consent" => 1, "first_name" => "Alpha", "created_at" => "2026-03-01 10:00:00"],
      ["email" => "bravo@example.test", "consent" => 1, "created_at" => "2026-03-02 10:00:00"],
      ["email" => "charlie@example.test", "consent" => 0, "created_at" => "2026-03-03 10:00:00"],
      ["email" => "not-an-email", "consent" => 1],
      ["email" => "delta@example.test", "consent" => 1],
    ],
    "legacy_spd_users" => [
      ["email" => "alpha@example.test", "consent" => null, "created_at" => "2026-01-15 09:00:00"],
      ["email" => "echo@example.test", "consent" => null],
    ],
    "csv_1" => [
      ["email" => "delta@example.test", "consent" => "0"], // opt-out elsewhere wins
    ],
  ];
}

function synthetic_square(): array
{
  return [
    ["id" => "SQ_1", "email_address" => "bravo@example.test", "preferences" => ["email_unsubscribed" => true]],
    ["id" => "SQ_2", "email_address" => "foxtrot@example.test"],
    ["id" => "SQ_3", "email_address" => "FOXTROT@example.test"],
    ["id" => "SQ_4"],
  ];
}

test("reconcile: counts, case-insensitive matching, duplicates and invalid rows", function () {
  $r = CustomerReconciler::reconcile(synthetic_sources(), synthetic_square());
  $s = $r["summary"];
  assert_same(["spd_waitlist" => 5, "legacy_spd_users" => 2, "csv_1" => 1], $s["rows_by_source"]);
  assert_same(1, $s["invalid_emails"]);
  assert_same(2, $s["duplicate_rows_within_sources"], "alpha and delta appear twice");
  assert_same(5, $s["unique_local_emails"]);
  assert_same(1, $s["in_both"], "bravo");
  assert_same(4, $s["local_only_recoverable"]);
  assert_same(1, $s["square_only"], "foxtrot");
  assert_same(1, $s["square_duplicate_email_profiles"], "two Square profiles share foxtrot");
  assert_same(3, $s["square_customers_with_email"]);
});

test("reconcile: consent is preserved and an opt-out anywhere wins", function () {
  $r = CustomerReconciler::reconcile(synthetic_sources(), synthetic_square());
  $by = [];
  foreach ($r["records"] as $rec) $by[$rec["email"]] = $rec;
  assert_same(1, $by["alpha@example.test"]["consent"]);
  assert_same(0, $by["charlie@example.test"]["consent"]);
  assert_same(0, $by["delta@example.test"]["consent"], "csv opt-out overrides waitlist opt-in");
  assert_same(null, $by["echo@example.test"]["consent"], "unknown stays unknown");
  assert_same(["spd_waitlist", "legacy_spd_users"], $by["alpha@example.test"]["sources"]);
  assert_same("2026-01-15 09:00:00", $by["alpha@example.test"]["first_seen"]);
  assert_true($by["bravo@example.test"]["square_email_unsubscribed"], "Square unsubscribe status reported");
  assert_same(1, $r["summary"]["consent_conflicts"], "bravo opted in on site but unsubscribed in Square");
});

test("import candidates: default is consented local-only records; never already-in-Square ones", function () {
  $r = CustomerReconciler::reconcile(synthetic_sources(), synthetic_square());
  $default = array_column(CustomerReconciler::importCandidates($r["records"]), "email");
  assert_same(["alpha@example.test"], $default);
  $wide = array_column(CustomerReconciler::importCandidates($r["records"], true), "email");
  assert_same(["alpha@example.test", "charlie@example.test", "delta@example.test", "echo@example.test"], $wide);
});

test("import payload: deterministic idempotency key, consent note, no marketing preference fields", function () {
  $rec = ["email" => "alpha@example.test", "sources" => ["spd_waitlist"], "consent" => 1, "first_name" => "Alpha", "last_name" => null];
  $p1 = CustomerReconciler::createCustomerPayload("test-shop", $rec);
  $p2 = CustomerReconciler::createCustomerPayload("test-shop", $rec);
  assert_same($p1["idempotency_key"], $p2["idempotency_key"]);
  assert_true(strlen($p1["idempotency_key"]) <= 45, "Square limit");
  assert_true($p1["idempotency_key"] !== CustomerReconciler::createCustomerPayload("other", $rec)["idempotency_key"]);
  assert_true(!array_key_exists("preferences", $p1), "never sets marketing preferences");
  assert_true(str_contains($p1["note"], "consent recorded"));
  assert_same("Alpha", $p1["given_name"]);
  assert_true(!array_key_exists("family_name", $p1));
});

test("masking never reveals the full address", function () {
  assert_same("a***@e***.test", CustomerReconciler::mask("alpha@example.test"));
  assert_true(!str_contains(CustomerReconciler::mask("alpha@example.test"), "lpha"));
});

require_once __DIR__ . "/../../api/lib/customer_reconcile/CustomerSources.php";

test("customer sources: loads waitlist + legacy rows per app; a missing table is a note, not a failure", function () {
  $pdo = new PDO("sqlite::memory:");
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec("CREATE TABLE spd_waitlist (app_slug TEXT, email TEXT, consent INT, first_name TEXT, last_name TEXT, phone TEXT, source TEXT, created_at TEXT)");
  $pdo->exec("INSERT INTO spd_waitlist VALUES ('shop','a@example.test',1,'A',NULL,NULL,'signup','2026-01-01'),('other','x@example.test',1,NULL,NULL,NULL,'signup','2026-01-01')");
  $loader = new CustomerSources();
  $src = $loader->loadLocal($pdo, "shop");
  assert_same(1, count($src["spd_waitlist"]), "only this app's rows");
  assert_same([], $src["legacy_spd_users"]);
  assert_same(1, count($loader->notes), "missing legacy tables reported as a note");
  assert_true(!str_contains(implode(" ", $loader->notes), "@"), "notes contain no addresses");
});

test("customer sources: reads every page of the Square Customer Directory", function () {
  $pages = [
    ["customers" => [["id" => "C1", "email_address" => "a@example.test"]], "cursor" => "p2"],
    ["customers" => [["id" => "C2", "email_address" => "b@example.test"]]],
  ];
  $calls = 0;
  $transport = function () use (&$pages, &$calls) {
    return ["status" => 200, "body" => json_encode($pages[$calls++]), "headers" => [], "error" => null];
  };
  $client = new SquareApiClient("production", "synthetic", null, $transport, static function () {}, 2, 0);
  assert_same(["C1", "C2"], array_column(CustomerSources::squareCustomers($client), "id"));
});

test("dry-run output is aggregate only: no email address appears in summary or counts", function () {
  $r = CustomerReconciler::reconcile(synthetic_sources(), synthetic_square());
  $payload = json_encode([
    "summary" => $r["summary"],
    "a" => count(CustomerReconciler::importCandidates($r["records"])),
    "b" => count(CustomerReconciler::importCandidates($r["records"], true)),
  ]);
  assert_true(!str_contains($payload, "@"), "no addresses in the endpoint payload");
  assert_true(!str_contains($payload, "Alpha"), "no names in the endpoint payload");
});
