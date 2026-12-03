<?php
declare(strict_types=1);

/**
 * POST /api/v1/index.php?path=public/commerce/square/webhook&app_slug=deeper-than-skin
 * POST /api/v1/index.php?path=square/webhook   (legacy URL, see square.webhook.post.php)
 *
 * Authenticated Square webhook receiver for catalog and inventory changes.
 *
 * 1. Verifies x-square-hmacsha256-signature against the configured signature
 *    key and the EXACT notification URL registered in Square. Fails closed:
 *    if either is not configured the event is rejected (503) so Square
 *    retries later, and the scheduled reconciliation still catches up.
 * 2. Records event_id; duplicate deliveries are acknowledged and ignored.
 * 3. Acknowledges Square immediately, then processes the event after the
 *    response is flushed (full syncs can exceed Square's 10s timeout).
 *
 * Subscribe in Square to: catalog.version.updated, inventory.count.updated
 */

require_once __DIR__ . "/../../bootstrap/bootstrap.php";
require_once __DIR__ . "/../../bootstrap/commerce_tenant.php";
require_once __DIR__ . "/../../lib/square_sync/factory.php";

function square_webhook_respond(int $status, array $payload, bool $finish = false): void
{
  http_response_code($status);
  if (!headers_sent()) {
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store");
  }
  $body = (string)json_encode($payload);
  if (!$finish) {
    echo $body;
    exit;
  }
  // Send the acknowledgement now and keep working afterwards.
  ignore_user_abort(true);
  if (!headers_sent()) {
    header("Connection: close");
    header("Content-Length: " . strlen($body));
  }
  echo $body;
  if (function_exists("fastcgi_finish_request")) {
    fastcgi_finish_request();
  } else {
    while (ob_get_level() > 0) ob_end_flush();
    flush();
  }
}

$appSlug = $GLOBALS["SQUARE_WEBHOOK_APP_SLUG"] ?? commerce_get_app_slug();
if (!is_string($appSlug) || $appSlug === "") square_webhook_respond(400, ["ok" => false, "error" => "app_slug is required"]);

$signatureKey = square_sync_env($appSlug, "WEBHOOK_SIGNATURE_KEY");
$notificationUrl = square_sync_env($appSlug, "WEBHOOK_URL");
if ($signatureKey === "" || $notificationUrl === "") {
  error_log("[square.webhook] app={$appSlug} rejected: WEBHOOK_SIGNATURE_KEY or WEBHOOK_URL not configured");
  square_webhook_respond(503, ["ok" => false, "error" => "Webhook not configured"]);
}

$raw = file_get_contents("php://input");
$raw = is_string($raw) ? $raw : "";
$signature = (string)($_SERVER["HTTP_X_SQUARE_HMACSHA256_SIGNATURE"] ?? "");

if (!SquareWebhookVerifier::isValid($signatureKey, $notificationUrl, $raw, $signature)) {
  error_log("[square.webhook] app={$appSlug} rejected: invalid signature");
  square_webhook_respond(401, ["ok" => false, "error" => "Invalid signature"]);
}

$event = json_decode($raw, true);
$eventId = is_array($event) ? trim((string)($event["event_id"] ?? "")) : "";
$eventType = is_array($event) ? trim((string)($event["type"] ?? "")) : "";
if ($eventId === "" || $eventType === "") {
  square_webhook_respond(400, ["ok" => false, "error" => "Malformed event"]);
}

try {
  $cfg = commerce_load_app_config($appSlug);
  $runner = square_sync_runner($appSlug, $cfg);
  $repo = new CatalogRepository(db());
  $missingWebhookCols = $repo->missingWebhookSchema();
  if ($missingWebhookCols) {
    // 503 makes Square retry later; run the sync once with migrate=1 to fix.
    error_log("[square.webhook] app={$appSlug} events table incomplete, missing: " . implode(",", $missingWebhookCols));
    square_webhook_respond(503, ["ok" => false, "error" => "Webhook storage not ready"]);
  }
  $isNew = $repo->recordWebhookEvent($appSlug, $eventId, $eventType, true, $raw);
} catch (Throwable $e) {
  error_log("[square.webhook] app={$appSlug} event={$eventId} storage error: " . $e->getMessage());
  // 500 makes Square retry the delivery later.
  square_webhook_respond(500, ["ok" => false, "error" => "Temporarily unavailable"]);
}

if (!$isNew) {
  square_webhook_respond(200, ["ok" => true, "duplicate" => true]);
}

square_webhook_respond(200, ["ok" => true, "accepted" => true], true);

try {
  $result = $runner->handleEvent($event);
  $status = (string)($result["status"] ?? "processed");
  $mapped = in_array($status, ["success", "warning", "skipped_locked"], true) ? "processed" : ($status === "ignored" ? "ignored" : "failed");
  $repo->markWebhookEvent($appSlug, $eventId, $mapped, $mapped === "failed" ? (string)($result["error"] ?? "") : null);
} catch (Throwable $e) {
  // The next scheduled reconciliation repairs anything this event missed.
  $repo->markWebhookEvent($appSlug, $eventId, "failed", $e->getMessage());
  error_log("[square.webhook] app={$appSlug} event={$eventId} processing failed: " . $e->getMessage());
}
exit;
