<?php
declare(strict_types=1);

/**
 * Pure functions that turn Square Catalog API objects into the normalized
 * records stored in the storefront mirror tables. No I/O happens here, so the
 * rules can be unit-tested with synthetic Square payloads.
 *
 * Rules worth knowing:
 * - Square puts the archive flag at item_data.is_archived (NOT the object
 *   root). The legacy sync checked the root, so archived items stayed live.
 * - An item is visible on the storefront only when it is not deleted, not
 *   archived, has a name, has a priced variation and is sold at the
 *   configured location (when a location is configured).
 * - Variation sold-out state comes from location_overrides[].sold_out for
 *   the configured location and from inventory counts (applied later).
 */
final class CatalogMapper
{
  public static function slugify(string $s, string $fallback = "product"): string
  {
    $s = strtolower(trim($s));
    $s = (string)preg_replace('/[\'"`’]/u', '', $s);
    $s = (string)preg_replace('/[^a-z0-9]+/i', '-', $s);
    $s = trim($s, '-');
    return $s !== "" ? $s : $fallback;
  }

  /** Strip 4-byte characters (emoji) that legacy utf8 MySQL columns reject. */
  public static function dbText(?string $value): ?string
  {
    if ($value === null) return null;
    $value = trim($value);
    if ($value === "") return null;
    $clean = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);
    $clean = is_string($clean) ? trim($clean) : $value;
    return $clean !== "" ? $clean : null;
  }

  /**
   * Names as the legacy storefront stored them: symbols/emoji removed and
   * transliterated to ASCII. Production name columns are latin1, which
   * rejects characters such as U+2728 (sparkles) and U+2600 (sun).
   */
  public static function dbName(?string $value): ?string
  {
    $clean = self::dbText($value);
    if ($clean === null) return null;
    $noSymbols = preg_replace('/[\p{So}\x{FE0F}\x{200D}]/u', '', $clean);
    if (is_string($noSymbols)) $clean = $noSymbols;
    $ascii = @iconv("UTF-8", "ASCII//TRANSLIT//IGNORE", $clean);
    if (is_string($ascii) && trim($ascii) !== "") $clean = $ascii;
    $clean = (string)preg_replace('/[^\x20-\x7E]/', '', $clean);
    $clean = trim((string)preg_replace('/\s+/', ' ', $clean));
    return $clean !== "" ? $clean : null;
  }

  public static function isPresentAtLocation(array $obj, ?string $locationId): bool
  {
    if ($locationId === null || $locationId === "") return true;

    $presentAll = $obj["present_at_all_locations"] ?? true;
    $presentIds = is_array($obj["present_at_location_ids"] ?? null) ? $obj["present_at_location_ids"] : [];
    $absentIds = is_array($obj["absent_at_location_ids"] ?? null) ? $obj["absent_at_location_ids"] : [];

    if ($presentAll) return !in_array($locationId, $absentIds, true);
    return in_array($locationId, $presentIds, true);
  }

  /**
   * @return array<string, mixed>|null null when the object is not a usable ITEM
   */
  public static function mapItem(array $obj, ?string $locationId = null): ?array
  {
    if (($obj["type"] ?? "") !== "ITEM") return null;
    $itemId = trim((string)($obj["id"] ?? ""));
    if ($itemId === "") return null;

    $data = is_array($obj["item_data"] ?? null) ? $obj["item_data"] : [];
    $name = self::dbName(isset($data["name"]) ? (string)$data["name"] : null);
    $description = self::dbText(isset($data["description"]) ? (string)$data["description"] : null);

    $isDeleted = !empty($obj["is_deleted"]);
    $isArchived = !empty($data["is_archived"]) || !empty($obj["is_archived"]);
    $presentHere = self::isPresentAtLocation($obj, $locationId);

    // Categories: modern categories[] (ordered), then legacy category_id.
    $categoryIds = [];
    foreach ((is_array($data["categories"] ?? null) ? $data["categories"] : []) as $c) {
      $cid = is_array($c) ? trim((string)($c["id"] ?? "")) : "";
      if ($cid !== "" && !in_array($cid, $categoryIds, true)) $categoryIds[] = $cid;
    }
    $legacyCid = trim((string)($data["category_id"] ?? ""));
    if ($legacyCid !== "" && !in_array($legacyCid, $categoryIds, true)) $categoryIds[] = $legacyCid;
    // Items categorized only through the reporting category still belong on
    // that category page.
    $reportingCid = trim((string)($data["reporting_category"]["id"] ?? ""));
    if ($reportingCid !== "" && !in_array($reportingCid, $categoryIds, true)) $categoryIds[] = $reportingCid;

    $imageIds = [];
    foreach ((is_array($data["image_ids"] ?? null) ? $data["image_ids"] : []) as $iid) {
      $iid = is_string($iid) ? trim($iid) : "";
      if ($iid !== "" && !in_array($iid, $imageIds, true)) $imageIds[] = $iid;
    }

    $variations = [];
    $sort = 0;
    foreach ((is_array($data["variations"] ?? null) ? $data["variations"] : []) as $v) {
      if (!is_array($v)) continue;
      $mapped = self::mapVariation($v, $locationId, $sort);
      if ($mapped === null) continue;
      $variations[] = $mapped;
      $sort++;
    }

    $best = self::bestVariation($variations);
    $hasPrice = $best !== null;

    $isVisible = !$isDeleted && !$isArchived && $presentHere && $name !== null && $hasPrice;

    $hidden = [];
    if ($isDeleted) $hidden[] = "deleted";
    if ($isArchived) $hidden[] = "archived";
    if (!$presentHere) $hidden[] = "not_at_location";
    if ($name === null) $hidden[] = "missing_name";
    if (!$hasPrice) $hidden[] = "no_fixed_price";

    return [
      "square_item_id" => $itemId,
      "square_version" => isset($obj["version"]) ? (string)$obj["version"] : null,
      "square_updated_at" => isset($obj["updated_at"]) ? (string)$obj["updated_at"] : null,
      "name" => $name,
      "slug" => self::slugify((string)($name ?? $itemId)),
      "description" => $description,
      "is_deleted" => $isDeleted,
      "is_archived" => $isArchived,
      "is_visible" => $isVisible,
      "hidden_reasons" => $hidden,
      "category_ids" => $categoryIds,
      "image_ids" => $imageIds,
      "variations" => $variations,
      "best_variation" => $best,
      "raw_json" => (string)json_encode($obj, JSON_UNESCAPED_SLASHES),
    ];
  }

  /**
   * @return array<string, mixed>|null
   */
  public static function mapVariation(array $v, ?string $locationId, int $sort): ?array
  {
    $id = trim((string)($v["id"] ?? ""));
    $vd = is_array($v["item_variation_data"] ?? null) ? $v["item_variation_data"] : null;
    if ($id === "" || $vd === null) return null;

    $price = is_array($vd["price_money"] ?? null) ? $vd["price_money"] : null;
    $trackInventory = !empty($vd["track_inventory"]);
    $soldOut = false;

    foreach ((is_array($vd["location_overrides"] ?? null) ? $vd["location_overrides"] : []) as $o) {
      if (!is_array($o)) continue;
      if ($locationId !== null && $locationId !== "" && ($o["location_id"] ?? null) !== $locationId) continue;
      if (array_key_exists("track_inventory", $o)) $trackInventory = (bool)$o["track_inventory"];
      if (!empty($o["sold_out"])) $soldOut = true;
      if (is_array($o["price_money"] ?? null) && $locationId) $price = $o["price_money"];
    }

    $amount = is_array($price) ? ($price["amount"] ?? null) : null;
    $currency = is_array($price) ? trim((string)($price["currency"] ?? "")) : "";
    $hasPrice = (is_int($amount) || (is_string($amount) && ctype_digit($amount))) && $currency !== "";

    $isDeleted = !empty($v["is_deleted"]);
    $present = self::isPresentAtLocation($v, $locationId);

    return [
      "square_variation_id" => $id,
      "name" => self::dbName(isset($vd["name"]) ? (string)$vd["name"] : null),
      "sku" => self::dbText(isset($vd["sku"]) ? (string)$vd["sku"] : null),
      "upc" => self::dbText(isset($vd["upc"]) ? (string)$vd["upc"] : null),
      "price_amount" => $hasPrice ? (int)$amount : null,
      "currency_code" => $hasPrice ? $currency : null,
      "sort_order" => isset($vd["ordinal"]) && is_numeric($vd["ordinal"]) ? (int)$vd["ordinal"] : $sort,
      "is_deleted" => $isDeleted,
      "is_active" => !$isDeleted && $present,
      "track_inventory" => $trackInventory,
      "sold_out" => $soldOut,
      "inventory_quantity" => null,
      "raw_json" => (string)json_encode($v, JSON_UNESCAPED_SLASHES),
    ];
  }

  /**
   * Lowest-priced active variation (matches the legacy storefront rule).
   *
   * @param array<int, array<string, mixed>> $variations
   * @return array<string, mixed>|null
   */
  public static function bestVariation(array $variations): ?array
  {
    $best = null;
    foreach ($variations as $v) {
      if (!$v["is_active"] || $v["price_amount"] === null) continue;
      if ($best === null || $v["price_amount"] < $best["price_amount"]) $best = $v;
    }
    return $best;
  }

  /**
   * @return array{id:string, url:string, caption:?string, raw_json:string}|null
   */
  public static function mapImage(array $obj): ?array
  {
    if (($obj["type"] ?? "") !== "IMAGE" || !empty($obj["is_deleted"])) return null;
    $id = trim((string)($obj["id"] ?? ""));
    $url = trim((string)($obj["image_data"]["url"] ?? ""));
    if ($id === "" || $url === "") return null;
    $caption = self::dbName(isset($obj["image_data"]["caption"]) ? (string)$obj["image_data"]["caption"] : null);
    return ["id" => $id, "url" => $url, "caption" => $caption, "raw_json" => (string)json_encode($obj, JSON_UNESCAPED_SLASHES)];
  }

  /**
   * @return array<string, mixed>|null
   */
  public static function mapCategory(array $obj): ?array
  {
    if (($obj["type"] ?? "") !== "CATEGORY") return null;
    $id = trim((string)($obj["id"] ?? ""));
    $data = is_array($obj["category_data"] ?? null) ? $obj["category_data"] : [];
    $name = self::dbText(isset($data["name"]) ? (string)$data["name"] : null);
    if ($id === "" || $name === null) return null;
    $parent = $data["parent_category"]["id"] ?? null;
    $isDeleted = !empty($obj["is_deleted"]);
    return [
      "square_category_id" => $id,
      "name" => $name,
      "slug" => self::slugify($name, "category"),
      "parent_square_category_id" => is_string($parent) && $parent !== "" ? $parent : null,
      "is_deleted" => $isDeleted,
      "is_active" => !$isDeleted,
      "raw_json" => (string)json_encode($obj, JSON_UNESCAPED_SLASHES),
    ];
  }
}
