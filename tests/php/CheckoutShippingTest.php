<?php
declare(strict_types=1);

require_once __DIR__ . "/harness.php";
require_once __DIR__ . "/../../api/lib/square_sync/CheckoutShipping.php";

function shipping_pdo(): PDO
{
  $pdo = new PDO("sqlite::memory:");
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec("CREATE TABLE spd_square_product_variations (app_slug TEXT, square_item_id TEXT, square_variation_id TEXT)");
  $pdo->exec("CREATE TABLE spd_square_product_categories (app_slug TEXT, square_item_id TEXT, square_category_id TEXT)");
  $pdo->exec("CREATE TABLE spd_square_categories (app_slug TEXT, square_category_id TEXT, name TEXT)");
  $pdo->exec("INSERT INTO spd_square_product_variations VALUES ('shop','I_TEE','V_TEE_M'),('shop','I_GEL','V_GEL_16'),('other','I_X','V_X')");
  $pdo->exec("INSERT INTO spd_square_product_categories VALUES ('shop','I_TEE','C_APP'),('shop','I_GEL','C_GEL'),('other','I_X','C_APP2')");
  $pdo->exec("INSERT INTO spd_square_categories VALUES ('shop','C_APP','Apparel'),('shop','C_GEL','Sea Moss Gel'),('other','C_APP2','Apparel')");
  return $pdo;
}

test("checkout shipping: only carts with an apparel item ask for an address", function () {
  $pdo = shipping_pdo();
  $cats = CheckoutShipping::categories("");
  assert_true(CheckoutShipping::cartNeedsShipping($pdo, "shop", ["V_TEE_M"], $cats), "shirt ships");
  assert_true(CheckoutShipping::cartNeedsShipping($pdo, "shop", ["V_GEL_16", "V_TEE_M"], $cats), "mixed cart ships");
  assert_true(!CheckoutShipping::cartNeedsShipping($pdo, "shop", ["V_GEL_16"], $cats), "sea moss only: unchanged checkout");
  assert_true(!CheckoutShipping::cartNeedsShipping($pdo, "shop", ["V_X"], $cats), "other tenant's items ignored");
  assert_true(!CheckoutShipping::cartNeedsShipping($pdo, "shop", [], $cats));
});

test("checkout shipping: category list is configurable and case-insensitive", function () {
  $pdo = shipping_pdo();
  assert_same(["sea moss gel"], CheckoutShipping::categories(" Sea Moss Gel , "));
  assert_true(CheckoutShipping::cartNeedsShipping($pdo, "shop", ["V_GEL_16"], CheckoutShipping::categories("SEA MOSS GEL")));
});

test("checkout shipping: every order gets a unique reference_id; address and fee only when shipping", function () {
  $base = ["idempotency_key" => "k", "order" => ["location_id" => "L1", "line_items" => []], "checkout_options" => ["redirect_url" => "https://example.test/ok"]];
  $plain = CheckoutShipping::apply($base, false, 599);
  assert_true(preg_match('/^DTS-\d{6}-[0-9A-F]{8}$/', $plain["order"]["reference_id"]) === 1);
  assert_true(strlen($plain["order"]["reference_id"]) <= 40, "Square limit");
  assert_true(!isset($plain["checkout_options"]["ask_for_shipping_address"]));
  assert_true(!isset($plain["checkout_options"]["shipping_fee"]));
  assert_same("https://example.test/ok", $plain["checkout_options"]["redirect_url"]);

  $ship = CheckoutShipping::apply($base, true, 599, "Standard");
  assert_true($ship["checkout_options"]["ask_for_shipping_address"]);
  assert_same(["name" => "Standard", "charge" => ["amount" => 599, "currency" => "USD"]], $ship["checkout_options"]["shipping_fee"]);
  assert_same("https://example.test/ok", $ship["checkout_options"]["redirect_url"], "redirect kept");
  assert_true($plain["order"]["reference_id"] !== $ship["order"]["reference_id"]);

  $noFee = CheckoutShipping::apply(["order" => []], true);
  assert_true(!isset($noFee["checkout_options"]["shipping_fee"]), "no fee unless configured");
  $kept = CheckoutShipping::apply(["order" => ["reference_id" => "EXISTING"]], false);
  assert_same("EXISTING", $kept["order"]["reference_id"]);
});
