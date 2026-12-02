<?php
declare(strict_types=1);

/**
 * Square REST client used by the catalog sync engine.
 *
 * Unlike api/bootstrap/square.php (which calls fail_json and exits on the
 * first error), this client throws SquareApiException so long-running sync
 * jobs can retry, record the failure and keep the previous catalog intact.
 *
 * Retries: HTTP 429, HTTP 5xx and transport errors, with exponential backoff
 * plus jitter. Retry-After is honoured when Square sends it.
 *
 * The transport and sleeper are injectable so tests can simulate outages
 * without network access.
 */

final class SquareApiException extends RuntimeException
{
  public int $httpStatus;
  public bool $retryable;
  /** @var array<int, array<string, mixed>> */
  public array $squareErrors;

  /**
   * @param array<int, array<string, mixed>> $squareErrors
   */
  public function __construct(string $message, int $httpStatus, bool $retryable, array $squareErrors = [])
  {
    parent::__construct($message, $httpStatus);
    $this->httpStatus = $httpStatus;
    $this->retryable = $retryable;
    $this->squareErrors = $squareErrors;
  }
}

final class SquareApiClient
{
  public const DEFAULT_VERSION = "2025-01-23";

  private string $baseUrl;
  private string $token;
  private string $version;
  private int $maxAttempts;
  private int $baseDelayMs;
  /** @var callable */
  private $transport;
  /** @var callable */
  private $sleeper;
  public int $requestCount = 0;
  public int $retryCount = 0;

  /**
   * @param callable|null $transport fn(string $method, string $url, array $headers, ?string $body): array{status:int, body:string, headers:array<string,string>, error:?string}
   * @param callable|null $sleeper   fn(int $milliseconds): void
   */
  public function __construct(
    string $environment,
    string $token,
    ?string $version = null,
    ?callable $transport = null,
    ?callable $sleeper = null,
    int $maxAttempts = 5,
    int $baseDelayMs = 500
  ) {
    $env = strtolower(trim($environment));
    $this->baseUrl = $env === "sandbox"
      ? "https://connect.squareupsandbox.com/v2"
      : "https://connect.squareup.com/v2";
    $this->token = trim($token);
    $this->version = $version !== null && trim($version) !== "" ? trim($version) : self::DEFAULT_VERSION;
    $this->transport = $transport ?? [self::class, "curlTransport"];
    $this->sleeper = $sleeper ?? static function (int $ms): void { usleep($ms * 1000); };
    $this->maxAttempts = max(1, $maxAttempts);
    $this->baseDelayMs = max(0, $baseDelayMs);
  }

  public static function fromCommerceConfig(array $cfg): self
  {
    return new self(
      (string)($cfg["square_environment"] ?? "production"),
      (string)($cfg["square_access_token"] ?? ""),
      (string)(getenv("SQUARE_VERSION") ?: self::DEFAULT_VERSION)
    );
  }

  /**
   * @return array<string, mixed>
   */
  public function request(string $method, string $path, ?array $payload = null): array
  {
    if ($this->token === "") {
      throw new SquareApiException("Square access token is not configured", 0, false);
    }

    $method = strtoupper($method);
    $url = $this->baseUrl . "/" . ltrim($path, "/");
    $headers = [
      "Authorization" => "Bearer " . $this->token,
      "Square-Version" => $this->version,
      "Content-Type" => "application/json",
      "Accept" => "application/json",
    ];
    $body = $payload === null ? null : (string)json_encode($payload, JSON_UNESCAPED_SLASHES);

    $attempt = 0;
    while (true) {
      $attempt++;
      $this->requestCount++;

      $res = ($this->transport)($method, $url, $headers, $body);
      $status = (int)($res["status"] ?? 0);
      $error = $res["error"] ?? null;
      $decoded = json_decode((string)($res["body"] ?? ""), true);
      $decoded = is_array($decoded) ? $decoded : [];

      if ($error === null && $status >= 200 && $status < 300) {
        return $decoded;
      }

      $retryable = $error !== null || $status === 429 || $status >= 500;
      $errors = is_array($decoded["errors"] ?? null) ? $decoded["errors"] : [];
      $message = $error !== null
        ? "Square transport error: " . $error
        : "Square API HTTP {$status}" . (isset($errors[0]["code"]) ? " (" . $errors[0]["code"] . ")" : "");

      if (!$retryable || $attempt >= $this->maxAttempts) {
        throw new SquareApiException($message . " after {$attempt} attempt(s)", $status, $retryable, $errors);
      }

      $this->retryCount++;
      ($this->sleeper)($this->backoffMs($attempt, $res["headers"] ?? []));
    }
  }

  /**
   * @param array<string, string> $headers
   */
  private function backoffMs(int $attempt, array $headers): int
  {
    foreach ($headers as $k => $v) {
      if (strtolower((string)$k) === "retry-after" && is_numeric($v)) {
        return min(30000, (int)$v * 1000);
      }
    }
    $exp = $this->baseDelayMs * (2 ** ($attempt - 1));
    $jitter = $this->baseDelayMs > 0 ? random_int(0, $this->baseDelayMs) : 0;
    return min(30000, $exp + $jitter);
  }

  /**
   * @param array<string, string> $headers
   * @return array{status:int, body:string, headers:array<string,string>, error:?string}
   */
  public static function curlTransport(string $method, string $url, array $headers, ?string $body): array
  {
    if (!function_exists("curl_init")) {
      return ["status" => 0, "body" => "", "headers" => [], "error" => "cURL extension not available"];
    }

    $responseHeaders = [];
    $ch = curl_init($url);
    $lines = [];
    foreach ($headers as $k => $v) $lines[] = "{$k}: {$v}";
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_HTTPHEADER => $lines,
      CURLOPT_CUSTOMREQUEST => $method,
      CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
        $parts = explode(":", $line, 2);
        if (count($parts) === 2) $responseHeaders[trim($parts[0])] = trim($parts[1]);
        return strlen($line);
      },
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
      "status" => $status,
      "body" => is_string($resp) ? $resp : "",
      "headers" => $responseHeaders,
      "error" => $err !== "" ? $err : null,
    ];
  }
}
