/**
 * Build-time catalog access for getStaticPaths().
 *
 * Product and category pages are pre-rendered from the commerce API when the
 * site is built. Two rules keep a Square change from breaking the site:
 *
 * 1. Strict builds (CATALOG_BUILD_STRICT=1, set in the deploy workflow): if
 *    the API cannot be read the build FAILS, so GitHub Pages keeps serving
 *    the previous good deploy instead of a site with no product pages.
 * 2. Products created in Square after the last build still work: unknown
 *    /product/<id>/ URLs are redirected by 404.astro to /product/view/?id=<id>,
 *    which loads the product live from the API.
 */

export const API_ROOT =
  (import.meta.env.PUBLIC_COMMERCE_API_ROOT as string | undefined) ||
  "https://smashpro.app/api/v1/index.php";

export const APP_SLUG =
  (import.meta.env.PUBLIC_COMMERCE_APP_SLUG as string | undefined) || "deeper-than-skin";

/** Product id used for the runtime product page (/product/view/?id=...). */
export const RUNTIME_PRODUCT_ID = "view";

const isStrict = () =>
  String(import.meta.env.CATALOG_BUILD_STRICT ?? process.env.CATALOG_BUILD_STRICT ?? "") === "1";

export async function fetchCatalogJson(
  path: string,
  params: Record<string, string | number> = {},
): Promise<any | null> {
  const url = new URL(API_ROOT);
  url.searchParams.set("path", path);
  url.searchParams.set("app_slug", APP_SLUG);
  for (const [k, v] of Object.entries(params)) url.searchParams.set(k, String(v));

  try {
    const res = await fetch(url.toString(), { headers: { Accept: "application/json" } });
    const text = await res.text();
    if (!res.ok || text.trim().startsWith("<")) {
      throw new Error(`HTTP ${res.status}: ${text.slice(0, 200)}`);
    }
    return JSON.parse(text);
  } catch (error) {
    const message = `[build-catalog] ${path} could not be loaded: ${String(error)}`;
    if (isStrict()) throw new Error(message + " (CATALOG_BUILD_STRICT=1, failing the build to keep the last good deploy)");
    console.error(message);
    return null;
  }
}

export function listFrom(data: any, ...keys: string[]): any[] {
  if (Array.isArray(data)) return data;
  for (const k of keys) if (Array.isArray(data?.[k])) return data[k];
  return [];
}
