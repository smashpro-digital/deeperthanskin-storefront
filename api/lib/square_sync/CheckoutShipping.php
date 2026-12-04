<?php
declare(strict_types=1);

/**
 * Print-on-demand support for the website checkout (Square payment links).
 *
 * Printful's Square integration only imports orders that have a
 * `reference_id` and a delivery address. This helper:
 *  - gives every website order a unique reference_id (harmless for other orders);
 *  - asks for a shipping address only when the cart holds an item from a
 *    "ship" category (by default Apparel / T-Shirts / Shirts / Merch), so sea
 *    moss and pickup customers see the same checkout as before;
 *  - optionally adds a flat shipping fee for those carts.
 *
 * Settings (environment or config.php square_sync.<app>, all optional):
 *   SHIP_CATEGORIES       comma list of Square category names (case-insensitive)
 *   SHIPPING_FEE_CENTS    flat shipping charge for carts that ship, e.g. 599
 *   SHIPPING_FEE_NAME     label shown at checkout (default "Shipping")
 */
final class CheckoutShipping
{
  public const DEFAULT_CATEGORIES = ["apparel", "t-shirts", "t-shirt", "tees", "shirts", "merch", "merchandise"];

  /** Unique, short order number for Printful (Square limit: 40 chars). */
  public static function referenceId(?string $prefix = "DTS"): string
  {
    return ($prefix !== null && $prefix !== "" ? $prefix . "-" : "") . gmdate("ymd") . "-" . strtoupper(bin2hex(random_bytes(4)));
  }

  /** @return string[] lowercase category names that require shipping */
  public static function categories(string $setting): array
  {
    $list = array_values(array_filter(array_map(
      static fn($s) => strtolower(trim($s)),
      explode(",", $setting)
    ), static fn($s) => $s !== ""));
    return $list ?: self::DEFAULT_CATEGORIES;
  }

  /**
   * True when any variation belongs to an item in one of $categories,
   * using the catalog mirror kept by the Square sync.
   * @param string[] $variationIds
   * @param string[] $categories lowercase names
   */
  public static function cartNeedsShipping(PDO $pdo, string $app, array $variationIds, array $categories): bool
  {
    $variationIds = array_values(array_unique(array_filter($variationIds, static fn($v) => $v !== "")));
    if (!$variationIds || !$categories) return false;
    $vPh = implode(",", array_fill(0, count($variationIds), "?"));
    $cPh = implode(",", array_fill(0, count($categories), "?"));
    $sql = "
      SELECT COUNT(*)
        FROM spd_square_product_variations v
        JOIN spd_square_product_categories pc ON pc.app_slug = v.app_slug AND pc.square_item_id = v.square_item_id
        JOIN spd_square_categories c ON c.app_slug = pc.app_slug AND c.square_category_id = pc.square_category_id
       WHERE v.app_slug = ? AND v.square_variation_id IN ($vPh) AND LOWER(c.name) IN ($cPh)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$app], $variationIds, $categories));
    return (int)$stmt->fetchColumn() > 0;
  }

  /**
   * Adds reference_id always, and the shipping address prompt (plus optional
   * fee) when $needsShipping.
   * @param array<string, mixed> $payload Square CreatePaymentLink body
   * @return array<string, mixed>
   */
  public static function apply(array $payload, bool $needsShipping, int $feeCents = 0, string $feeName = "Shipping", string $currency = "USD"): array
  {
    if (empty($payload["order"]["reference_id"])) {
      $payload["order"]["reference_id"] = self::referenceId();
    }
    if ($needsShipping) {
      $payload["checkout_options"] = $payload["checkout_options"] ?? [];
      $payload["checkout_options"]["ask_for_shipping_address"] = true;
      if ($feeCents > 0) {
        $payload["checkout_options"]["shipping_fee"] = [
          "name" => $feeName !== "" ? $feeName : "Shipping",
          "charge" => ["amount" => $feeCents, "currency" => $currency],
        ];
      }
    }
    return $payload;
  }
}
