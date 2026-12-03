<?php
declare(strict_types=1);

require_once __DIR__ . "/SquareApiClient.php";
require_once __DIR__ . "/CatalogMapper.php";
require_once __DIR__ . "/CatalogRepository.php";

/**
 * Square -> storefront catalog synchronization.
 *
 * One engine serves every trigger: Square webhooks, the scheduled
 * reconciliation job (cron / GitHub Actions), the CLI and the manual
 * "sync now" endpoint. Every run is a FULL reconciliation against Square,
 * so a missed or failed webhook is always repaired by the next run.
 *
 * Safety:
 * - Only one run per app at a time (DB lease lock); webhooks that arrive
 *   during a run set resync_requested so the change is not lost.
 * - If Square returns zero items, or the run would hide a large share of the
 *   live catalog at once, removals are withheld and the run is a warning.
 * - On any Square/API failure the previous catalog stays untouched.
 */
final class CatalogSyncRunner
{
  public const LOCK_TTL_SECONDS = 600;
  public const MAX_PAGES = 200;

  private string $app;
  private SquareApiClient $square;
  private CatalogRepository $repo;
  private ?string $locationId;
  /** @var callable|null */
  private $logger;

  public function __construct(string $app, SquareApiClient $square, CatalogRepository $repo, ?string $locationId, ?callable $logger = null)
  {
    $this->app = $app;
    $this->square = $square;
    $this->repo = $repo;
    $this->locationId = $locationId !== null && trim($locationId) !== "" ? trim($locationId) : null;
    $this->logger = $logger;
  }

  private function log(string $msg): void
  {
    if ($this->logger) ($this->logger)("[square.catalog-sync] app={$this->app} {$msg}");
  }

  /**
   * @param array{allow_mass_removal?:bool, allow_location_hiding?:bool} $options
   * @return array<string, mixed>
   */
  public function fullSync(string $trigger, array $options = []): array
  {
    $missing = $this->repo->missingSchema();
    if ($missing) {
      return [
        "status" => "failed",
        "error" => "Database migration not applied (sql/2026-12-02_square_catalog_sync.sql). Missing: " . implode(", ", $missing),
      ];
    }

    $owner = bin2hex(random_bytes(8));
    if (!$this->repo->acquireLock($this->app, $owner, self::LOCK_TTL_SECONDS)) {
      $this->setResyncRequested(true);
      $this->log("trigger={$trigger} skipped: another sync is running; resync requested");
      return ["status" => "skipped_locked", "resync_requested" => true];
    }

    try {
      $result = null;
      for ($pass = 1; $pass <= 2; $pass++) {
        $this->setResyncRequested(false);
        $result = $this->runOnce($pass === 1 ? $trigger : $trigger . ":resync", $options);
        if (!$this->isResyncRequested()) break;
      }
      return $result;
    } finally {
      $this->repo->releaseLock($this->app, $owner);
    }
  }

  private function setResyncRequested(bool $flag): void
  {
    try {
      $this->repo->pdo()->prepare("UPDATE spd_square_sync_state SET resync_requested = ? WHERE app_slug = ?")
        ->execute([$flag ? 1 : 0, $this->app]);
    } catch (Throwable $e) {
      // Column missing on an old schema: not fatal, the schedule still reconciles.
    }
  }

  private function isResyncRequested(): bool
  {
    $state = $this->repo->getState($this->app);
    return (int)($state["resync_requested"] ?? 0) === 1;
  }

  /** @return array<string, mixed> */
  private function runOnce(string $trigger, array $options): array
  {
    $started = microtime(true);
    $runId = $this->repo->startRun($this->app, $trigger);
    $stats = [
      "trigger" => $trigger,
      "items_fetched" => 0,
      "items_upserted" => 0,
      "items_hidden" => 0,
      "items_skipped" => 0,
      "items_deleted" => 0,
      "items_failed" => 0,
      "categories_upserted" => 0,
      "categories_deleted" => 0,
      "inventory_counts_applied" => 0,
      "square_requests" => 0,
      "square_retries" => 0,
      "hidden_reasons" => [],
      "warnings" => [],
    ];

    try {
      $objects = $this->listCatalog();
      $items = $objects["ITEM"];
      $stats["items_fetched"] = count($items);

      $previouslyActive = $this->repo->activeItemIds($this->app);
      if (count($items) === 0 && count($previouslyActive) > 0) {
        throw new RuntimeException(
          "Square returned no catalog items while the storefront has " . count($previouslyActive)
          . " active products. Refusing to hide the catalog; check the Square token and location."
        );
      }

      // Categories
      $seenCats = [];
      foreach ($objects["CATEGORY"] as $obj) {
        $c = CatalogMapper::mapCategory($obj);
        if ($c === null) continue;
        $seenCats[] = $c["square_category_id"];
        $this->repo->upsertCategory($this->app, $c);
        $stats["categories_upserted"]++;
      }
      if (count($seenCats) > 0) {
        $stats["categories_deleted"] = $this->repo->markMissingCategoriesDeleted($this->app, $seenCats);
      }

      // Images
      $urls = $captions = $raw = [];
      foreach ($objects["IMAGE"] as $obj) {
        $img = CatalogMapper::mapImage($obj);
        if ($img === null) continue;
        $urls[$img["id"]] = $img["url"];
        $captions[$img["id"]] = $img["caption"];
        $raw[$img["id"]] = $img["raw_json"];
      }

      // Location consistency guard: if the configured location would hide
      // most otherwise-sellable items, the setting is almost certainly wrong
      // (e.g. not the location the owner sells online from). Do not empty the
      // storefront; ignore the location for this run and raise a warning.
      $itemLocation = $this->locationId;
      if ($itemLocation !== null && empty($options["allow_location_hiding"])) {
        $sellable = 0;
        $hiddenByLocation = 0;
        foreach ($items as $obj) {
          $any = CatalogMapper::mapItem($obj, null);
          if ($any === null || !$any["is_visible"]) continue;
          $sellable++;
          $here = CatalogMapper::mapItem($obj, $itemLocation);
          if ($here !== null && !$here["is_visible"]) {
            $hiddenByLocation++;
            // Catalog names and location ids only (no customer data), so an
            // operator can see which items a location setting hides.
            if (count($stats["location_hidden_items"] ?? []) < 25) {
              $stats["location_hidden_items"][] = [
                "id" => $any["square_item_id"],
                "name" => $any["name"],
                "present_at_all_locations" => (bool)($obj["present_at_all_locations"] ?? true),
                "present_at_location_ids" => array_values((array)($obj["present_at_location_ids"] ?? [])),
                "absent_at_location_ids" => array_values((array)($obj["absent_at_location_ids"] ?? [])),
              ];
            }
          }
        }
        $stats["items_hidden_by_location"] = $hiddenByLocation;
        $stats["configured_location_id"] = $itemLocation;
        if ($hiddenByLocation > max(3, (int)ceil($sellable * 0.5))) {
          $itemLocation = null;
          $stats["location_filter_ignored"] = true;
          $stats["warnings"][] = "Configured Square location would hide {$hiddenByLocation} of {$sellable} sellable items. "
            . "Location filter ignored for this run; check the location ID (or confirm with allow_location_hiding).";
        }
      }

      // Items
      $seenItems = [];
      $stats["items_without_category"] = 0;
      foreach ($items as $obj) {
        $item = CatalogMapper::mapItem($obj, $itemLocation);
        if ($item === null) continue;
        if ($item["is_visible"] && count($item["category_ids"]) === 0) $stats["items_without_category"]++;
        $seenItems[$item["square_item_id"]] = true;
        try {
          $outcome = $this->repo->writeItem($this->app, $item, $urls, $captions, $raw);
          if ($outcome === "upserted") $stats["items_upserted"]++;
          elseif ($outcome === "deactivated") $stats["items_hidden"]++;
          else $stats["items_skipped"]++;
          foreach ($item["hidden_reasons"] as $reason) {
            $stats["hidden_reasons"][$reason] = ($stats["hidden_reasons"][$reason] ?? 0) + 1;
          }
        } catch (Throwable $e) {
          $stats["items_failed"]++;
          $stats["warnings"][] = "Item {$item["square_item_id"]} failed to save: " . $e->getMessage();
        }
      }

      // Hard deletions: rows that were live but no longer exist in Square.
      $gone = array_keys(array_diff_key($previouslyActive, $seenItems));
      $threshold = max(5, (int)ceil(count($previouslyActive) * 0.5));
      if (count($gone) > $threshold && empty($options["allow_mass_removal"])) {
        $stats["warnings"][] = count($gone) . " products disappeared from Square at once (limit {$threshold}). "
          . "Removal withheld for safety; run a manual sync with allow_mass_removal to confirm.";
      } else {
        $stats["items_deleted"] = $this->repo->markItemsDeleted($this->app, $gone);
      }

      // Inventory
      $stats["inventory_counts_applied"] = $this->syncInventory();

      $status = ($stats["warnings"] || $stats["items_failed"] > 0) ? "warning" : "success";
      $error = $stats["warnings"] ? implode(" | ", array_slice($stats["warnings"], 0, 5)) : null;
    } catch (Throwable $e) {
      $status = "failed";
      $error = $e->getMessage();
      $this->log("run={$runId} failed: {$error}");
    }

    $stats["square_requests"] = $this->square->requestCount;
    $stats["square_retries"] = $this->square->retryCount;
    $stats["duration_ms"] = (int)round((microtime(true) - $started) * 1000);
    $this->repo->finishRun($this->app, $runId, $status, $stats, $error);
    $this->log("run={$runId} status={$status} upserted={$stats["items_upserted"]} hidden={$stats["items_hidden"]} deleted={$stats["items_deleted"]}");

    return ["status" => $status, "run_id" => $runId, "error" => $error, "stats" => $stats];
  }

  /** @return array{ITEM: array<int, array>, IMAGE: array<int, array>, CATEGORY: array<int, array>} */
  private function listCatalog(): array
  {
    $out = ["ITEM" => [], "IMAGE" => [], "CATEGORY" => []];
    $cursor = null;
    $pages = 0;
    do {
      if (++$pages > self::MAX_PAGES) {
        throw new RuntimeException("Square catalog pagination exceeded " . self::MAX_PAGES . " pages");
      }
      $path = "catalog/list?types=ITEM,IMAGE,CATEGORY";
      if ($cursor) $path .= "&cursor=" . rawurlencode($cursor);
      $resp = $this->square->request("GET", $path);
      foreach ((array)($resp["objects"] ?? []) as $o) {
        $type = is_array($o) ? (string)($o["type"] ?? "") : "";
        if (isset($out[$type])) $out[$type][] = $o;
      }
      $cursor = isset($resp["cursor"]) && is_string($resp["cursor"]) && $resp["cursor"] !== "" ? $resp["cursor"] : null;
    } while ($cursor !== null);
    return $out;
  }

  private function syncInventory(): int
  {
    if ($this->locationId === null) return 0;
    $ids = $this->repo->trackedVariationIds($this->app);
    if (!$ids) return 0;

    $applied = 0;
    foreach (array_chunk($ids, 100) as $chunk) {
      $quantities = array_fill_keys($chunk, 0.0); // no IN_STOCK record means zero on hand
      $cursor = null;
      $pages = 0;
      do {
        $payload = ["catalog_object_ids" => $chunk, "location_ids" => [$this->locationId], "states" => ["IN_STOCK"]];
        if ($cursor) $payload["cursor"] = $cursor;
        $resp = $this->square->request("POST", "inventory/counts/batch-retrieve", $payload);
        foreach ((array)($resp["counts"] ?? []) as $c) {
          $vid = (string)($c["catalog_object_id"] ?? "");
          if ($vid === "" || !array_key_exists($vid, $quantities)) continue;
          $quantities[$vid] = (float)($c["quantity"] ?? 0);
        }
        $cursor = isset($resp["cursor"]) && is_string($resp["cursor"]) && $resp["cursor"] !== "" ? $resp["cursor"] : null;
      } while ($cursor !== null && ++$pages < 50);

      foreach ($quantities as $vid => $q) {
        $applied += $this->repo->applyInventoryCount($this->app, (string)$vid, $q, $this->locationId);
      }
    }
    return $applied;
  }

  /**
   * Handles a verified, de-duplicated Square webhook event.
   *
   * @return array<string, mixed>
   */
  public function handleEvent(array $event): array
  {
    $type = (string)($event["type"] ?? "");
    switch ($type) {
      case "catalog.version.updated":
        return $this->fullSync("webhook");

      case "inventory.count.updated":
        $counts = $event["data"]["object"]["inventory_counts"] ?? [];
        $applied = 0;
        foreach ((array)$counts as $c) {
          if (!is_array($c) || ($c["state"] ?? "") !== "IN_STOCK") continue;
          if ($this->locationId !== null && ($c["location_id"] ?? null) !== $this->locationId) continue;
          $applied += $this->repo->applyInventoryCount($this->app, (string)($c["catalog_object_id"] ?? ""), (float)($c["quantity"] ?? 0), $this->locationId);
        }
        return ["status" => "success", "inventory_counts_applied" => $applied];

      default:
        return ["status" => "ignored", "event_type" => $type];
    }
  }
}
