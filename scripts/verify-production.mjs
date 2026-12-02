/**
 * Read-only production verification for issue #23.
 *
 *   node scripts/verify-production.mjs
 *
 * Only GET requests, plus one POST to checkout with an EMPTY cart (expects a
 * controlled validation error; no payment link or order is created). No
 * signups, no emails, no writes. Prints public catalog data and status
 * codes only: no customer data, no credentials.
 *
 * Exit code 1 when a CRITICAL check fails (storefront down, product or
 * checkout path broken, booking link broken). "Pending" items (new API not
 * deployed yet) are reported but are not failures of the frontend release.
 */

const SITE = process.env.SITE_URL || "https://shop.deeperthanskin.store";
const API = process.env.API_ROOT || "https://smashpro.app/api/v1/index.php";
const APP = process.env.APP_SLUG || "deeper-than-skin";
const BOOKING = "https://deeper-than-skin-llc.square.site/s/appointments";

const results = [];
const record = (level, name, ok, detail = "") => {
  results.push({ level, name, ok, detail });
  console.log(`${ok ? "PASS" : level === "critical" ? "FAIL" : "INFO"} [${level}] ${name}${detail ? " :: " + detail : ""}`);
};

async function get(url, opts = {}) {
  const res = await fetch(url, { redirect: "follow", headers: { Accept: "*/*", "User-Agent": "dts-prod-verify" }, ...opts });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch {}
  return { status: res.status, text, json, url: res.url };
}

const api = (path, params = {}) => {
  const u = new URL(API);
  u.searchParams.set("path", path);
  u.searchParams.set("app_slug", APP);
  for (const [k, v] of Object.entries(params)) u.searchParams.set(k, String(v));
  return u.toString();
};

// Square answers this path with "404 - Page Not Found" (verified 2026-12-02).
const DEAD_BOOKING = /square\.site\/appointments\/?$/i;
const bookingTargets = new Set();

async function main() {
  // ---------- Storefront (GitHub Pages) ----------
  for (const path of ["/", "/shop/", "/category/sea-moss-gel/", "/detox-experience/", "/services/", "/product/view/"]) {
    try {
      const r = await get(SITE + path);
      record("critical", `site ${path}`, r.status === 200, `HTTP ${r.status}`);
      if (path === "/product/view/") {
        record("critical", "runtime product page deployed", r.status === 200 && r.text.includes('data-id="view"'), "");
      }
      if (["/", "/detox-experience/", "/services/"].includes(path)) {
        const links = [...r.text.matchAll(/href="([^"]*square[^"]*)"/g)].map((m) => m[1].replace(/&amp;/g, "&"));
        const booking = [...new Set(links.filter((h) => /appointments|book/i.test(h)))];
        for (const h of booking) bookingTargets.add(h);
        const dead = booking.filter((h) => DEAD_BOOKING.test(h));
        record("critical", `booking links on ${path} avoid the dead /appointments URL`,
          booking.length > 0 && dead.length === 0, booking.slice(0, 3).join(", ") || "no booking link found");
      }
    } catch (e) {
      record("critical", `site ${path}`, false, String(e));
    }
  }
  try {
    const r = await get(SITE + "/product/does-not-exist-yet/");
    record("critical", "404 page redirects unknown products to runtime page", r.text.includes("/product/view/?id="), `HTTP ${r.status}`);
  } catch (e) {
    record("critical", "404 redirect", false, String(e));
  }

  // ---------- Booking page ----------
  try {
    // Check the destinations the deployed buttons actually use, plus the expected live URL.
    for (const target of new Set([...bookingTargets, BOOKING])) {
      const r = await get(target, { headers: { "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36", Accept: "text/html" } });
      record("critical", `booking destination reachable: ${target}`, r.status === 200, `HTTP ${r.status}`);
    }
  } catch (e) {
    record("critical", "booking page", false, String(e));
  }

  // Booking diagnostics: status, final URL and page title for likely
  // Square Online / Square Appointments addresses (all public pages).
  const UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130 Safari/537.36";
  for (const u of [
    BOOKING,
    BOOKING + "/",
    "https://deeper-than-skin-llc.square.site/",
    "https://deeper-than-skin-llc.square.site/s/appointments",
    "https://deeper-than-skin-llc.square.site/s/shop",
    "https://deeper-than-skin-llc.square.site/s/zz-control-nonexistent-page",
  ]) {
    try {
      const r = await get(u, { headers: { "User-Agent": UA, Accept: "text/html" } });
      const title = (r.text.match(/<title[^>]*>([^<]*)<\/title>/i) || [])[1] || "";
      const bookLinks = [...new Set([...r.text.matchAll(/https:\/\/(?:app\.)?squareup\.com\/appointments\/[^"'\s<>]+/g)].map((m) => m[0]))].slice(0, 5);
      record("info", `booking probe ${u}`, r.status === 200, `HTTP ${r.status} final=${r.url} title="${title.trim().slice(0, 80)}" appointment_links=${bookLinks.join(" ")}`);
    } catch (e) {
      record("info", `booking probe ${u}`, false, String(e));
    }
  }

  // ---------- Commerce API (read-only) ----------
  let products = [];
  try {
    const r = await get(api("public/commerce/products", { limit: 120 }));
    products = Array.isArray(r.json?.items) ? r.json.items : [];
    record("critical", "products API", r.status === 200 && r.json?.ok === true, `HTTP ${r.status}, ${products.length} active products`);
    const newShape = products.length > 0 && products.every((p) => "sold_out" in p);
    record("pending", "products API serves new sync fields (API deploy marker)", newShape, newShape ? "deployed" : "old API code still live");
    console.log("  catalog sample:", products.slice(0, 40).map((p) => `${p.name}${p.sold_out ? " [sold out]" : ""}`).join(" | "));
  } catch (e) {
    record("critical", "products API", false, String(e));
  }

  try {
    const r = await get(api("public/commerce/products", { category: "sea-moss-gel", category_slug: "sea-moss-gel", limit: 120 }));
    const items = Array.isArray(r.json?.items) ? r.json.items : [];
    record("info", "sea-moss-gel category API", r.status === 200, `HTTP ${r.status}, ${items.length} item(s): ${items.map((i) => `${i.name} (${(i.variations || []).length} variation(s))`).join("; ")}`);
    const all = products.filter((p) => /sea\s*moss/i.test(String(p.name || "")));
    console.log(`  products whose name mentions sea moss (any category): ${all.map((p) => p.name + " [" + (p.category_slugs || []).join(",") + "]").join("; ") || "none"}`);
  } catch (e) {
    record("info", "sea-moss-gel category API", false, String(e));
  }

  try {
    const r = await get(api("public/commerce/categories"));
    const cats = Array.isArray(r.json?.categories) ? r.json.categories : [];
    record("info", "categories API", r.status === 200, `${cats.length} categories: ${cats.map((c) => c.slug).join(", ")}`);
  } catch (e) {
    record("info", "categories API", false, String(e));
  }

  try {
    const r = await get(api("public/commerce/sync-status"));
    const deployed = r.status === 200 && r.json?.ok === true;
    record("pending", "sync-status endpoint (API + migration deployed)", deployed && r.json.health === "healthy",
      deployed ? `health=${r.json.health} last_success=${r.json.last_success_at} active=${r.json.active_products} failures=${r.json.consecutive_failures}` : `HTTP ${r.status} (not deployed yet)`);
  } catch (e) {
    record("pending", "sync-status endpoint", false, String(e));
  }

  try {
    const r = await get(api("public/commerce/checkout"), {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ cart: [] }),
    });
    // Only the route's own empty-cart validation counts; 400 "Unknown app_slug"
    // or 405 would mean broken routing or configuration.
    const controlled = r.status === 400 && r.json?.ok === false && r.json?.error === "cart is required";
    record("critical", "checkout endpoint rejects an empty cart with its validation error", controlled, `HTTP ${r.status} error=${JSON.stringify(r.json?.error ?? null)}`);
  } catch (e) {
    record("critical", "checkout endpoint", false, String(e));
  }

  const criticalFailures = results.filter((r) => r.level === "critical" && !r.ok);
  const pending = results.filter((r) => r.level === "pending" && !r.ok);
  console.log(`\nSUMMARY critical_failures=${criticalFailures.length} pending=${pending.length} total=${results.length}`);
  process.exit(criticalFailures.length ? 1 : 0);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
