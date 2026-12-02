<?php
declare(strict_types=1);

/**
 * POST /api/v1/index.php?path=square/webhook
 *
 * Legacy notification URL from the original webhook scaffold. It is kept so
 * an existing Square subscription keeps working, and it shares the
 * authenticated handler in public.commerce.square.webhook.post.php.
 *
 * Tenant: ?app_slug=... when present, otherwise SQUARE_WEBHOOK_DEFAULT_APP_SLUG,
 * otherwise deeper-than-skin (the only tenant this URL was created for).
 */

$slug = $_GET["app_slug"] ?? (getenv("SQUARE_WEBHOOK_DEFAULT_APP_SLUG") ?: "deeper-than-skin");
$GLOBALS["SQUARE_WEBHOOK_APP_SLUG"] = is_string($slug) ? trim($slug) : "deeper-than-skin";

require __DIR__ . "/public.commerce.square.webhook.post.php";
