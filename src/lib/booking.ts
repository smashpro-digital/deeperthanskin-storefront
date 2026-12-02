/**
 * Single source for the Square booking link.
 *
 * Verified 2026-12-02 (issue #23): the owner's Square Online site serves
 * appointments at /s/appointments; the old /appointments path returns
 * Square's "404 - Page Not Found". Override with PUBLIC_SQUARE_BOOKING_URL
 * if the owner moves her booking page again.
 */
export const SQUARE_BOOKING_URL =
  (import.meta.env.PUBLIC_SQUARE_BOOKING_URL as string | undefined) ||
  "https://deeper-than-skin-llc.square.site/s/appointments";

const DEAD_BOOKING_URLS = [
  /^https:\/\/deeper-than-skin-llc\.square\.site\/appointments\/?$/i,
];

/** Maps known-dead booking addresses (e.g. from older API data) to the live one. */
export function normalizeBookingUrl(url?: string | null): string {
  const value = String(url || "").trim();
  if (!value) return "";
  if (DEAD_BOOKING_URLS.some((re) => re.test(value))) return SQUARE_BOOKING_URL;
  return value;
}
