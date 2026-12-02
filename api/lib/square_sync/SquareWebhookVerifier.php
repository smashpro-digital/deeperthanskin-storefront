<?php
declare(strict_types=1);

/**
 * Square webhook signature verification.
 *
 * Square signs notification_url + raw_body with HMAC-SHA256 using the
 * subscription's signature key and sends it base64-encoded in the
 * x-square-hmacsha256-signature header.
 *
 * The notification URL must be EXACTLY the URL configured in the Square
 * Developer Dashboard, so it is read from configuration rather than
 * rebuilt from the request (proxies and query-string order break that).
 */
final class SquareWebhookVerifier
{
  public static function sign(string $signatureKey, string $notificationUrl, string $rawBody): string
  {
    return base64_encode(hash_hmac("sha256", $notificationUrl . $rawBody, $signatureKey, true));
  }

  public static function isValid(string $signatureKey, string $notificationUrl, string $rawBody, string $providedSignature): bool
  {
    if ($signatureKey === "" || $notificationUrl === "" || $providedSignature === "") return false;
    return hash_equals(self::sign($signatureKey, $notificationUrl, $rawBody), trim($providedSignature));
  }
}
