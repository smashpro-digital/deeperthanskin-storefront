/**
 * Compare the owner's Square Online shop with the Astro storefront (issue #23).
 *
 *   node scripts/compare-square-online.mjs
 *
 * Read-only. Opens the public Square Online shop in a headless browser,
 * captures the product data Square Online loads (its public store API) and
 * the rendered product cards, then diffs product names and categories
 * against the storefront commerce API. Prints public catalog data only.
 */
import { createRequire } from "node:module";
const require = createRequire(import.meta.url);
const { chromium } = require("playwright");

const SQUARE_SITE = process.env.SQUARE_SITE || "https://deeper-than-skin-llc.square.site";
const API = process.env.API_ROOT || "https://smashpro.app/api/v1/index.php";
const APP = process.env.APP_SLUG || "deeper-than-skin";

const norm = (s) =>
  String(s || "")
    .toLowerCase()
    .replace(/[™®©]/g, "")
    .replace(/&amp;/g, "&")
    .replace(/[^a-z0-9]+/g, " ")
    .trim();

function collectProducts(node, out, ctx = {}) {
  if (!node || typeof node !== "object") return;
  if (Array.isArray(node)) {
    for (const n of node) collectProducts(n, out, ctx);
    return;
  }
  const name = node.name ?? node.title;
  const looksLikeProduct =
    typeof name === "string" &&
    ("site_product_id" in node || "product_type" in node || "price" in node || "inventory" in node || "square_online_type" in node || "categories" in node && "images" in node);
  if (looksLikeProduct) {
    const cats = [];
    const c = node.categories?.data ?? node.categories ?? [];
    if (Array.isArray(c)) for (const x of c) if (x && (x.name || x.title)) cats.push(x.name || x.title);
    out.set(norm(name), {
      name,
      visibility: node.visibility ?? node.visibility_locked ?? null,
      type: node.product_type ?? node.square_online_type ?? null,
      categories: cats,
      price: node.price?.low_formatted ?? node.price?.regular_formatted ?? null,
    });
  }
  for (const v of Object.values(node)) if (v && typeof v === "object") collectProducts(v, out, ctx);
}

async function squareOnlineCatalog() {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1400, height: 1000 } });
  const fromApi = new Map();
  const apiUrls = new Set();
  page.on("response", async (res) => {
    const url = res.url();
    if (!/\/app\/store\/api\/|\/api\/v\d+\/.*products|editmysite/.test(url)) return;
    if (!(res.headers()["content-type"] || "").includes("json")) return;
    try {
      const json = await res.json();
      apiUrls.add(url.replace(/\?.*$/, ""));
      collectProducts(json, fromApi);
    } catch {}
  });

  await page.goto(`${SQUARE_SITE}/s/shop`, { waitUntil: "networkidle", timeout: 60000 });
  for (let i = 0; i < 15; i++) {
    await page.mouse.wheel(0, 2500);
    await page.waitForTimeout(700);
  }
  await page.waitForLoadState("networkidle").catch(() => {});

  const categoryNav = await page
    .$$eval("a", (as) => as.map((a) => ({ text: a.textContent.trim(), href: a.href })).filter((a) => /\/shop\//.test(a.href) && a.text))
    .catch(() => []);
  const cardNames = await page
    .$$eval('[class*="product"] h3, [class*="product"] [class*="title"], [class*="product-card"] p, a[href*="/product/"]', (els) =>
      [...new Set(els.map((e) => e.textContent.trim().split(/\n/)[0].trim()).filter((t) => t && t.length < 120))],
    )
    .catch(() => []);
  const countText = await page.evaluate(() => (document.body.innerText.match(/(\d+)\s+(items|products|results)/i) || [])[0] || "");

  // Visit each category page so category membership is captured too.
  const perCategory = {};
  for (const c of categoryNav.filter((c) => !/all items/i.test(c.text)).slice(0, 15)) {
    try {
      await page.goto(c.href, { waitUntil: "networkidle", timeout: 45000 });
      for (let i = 0; i < 6; i++) {
        await page.mouse.wheel(0, 2500);
        await page.waitForTimeout(500);
      }
      perCategory[c.text] = await page.$$eval('a[href*="/product/"]', (as) =>
        [...new Set(as.map((a) => a.textContent.trim().split(/\n/)[0].trim()).filter(Boolean))],
      );
    } catch (e) {
      perCategory[c.text] = [`(error: ${String(e).slice(0, 80)})`];
    }
  }

  await browser.close();
  return { fromApi, apiUrls: [...apiUrls], categoryNav, cardNames, countText, perCategory };
}

async function storefrontCatalog() {
  const u = new URL(API);
  u.searchParams.set("path", "public/commerce/products");
  u.searchParams.set("app_slug", APP);
  u.searchParams.set("limit", "120");
  const r = await fetch(u);
  const j = await r.json();
  const items = Array.isArray(j.items) ? j.items : [];
  const map = new Map();
  for (const p of items) {
    map.set(norm(p.name), {
      name: p.name,
      categories: (p.categories || []).map((c) => c.name || c.slug).filter(Boolean),
      variations: (p.variations || []).map((v) => v.name).filter(Boolean),
    });
  }
  return map;
}

const sq = await squareOnlineCatalog();
const sf = await storefrontCatalog();

// Union of names Square Online exposes (API data + rendered cards + category pages).
const squareNames = new Map(sq.fromApi);
if (sq.fromApi.size === 0) for (const n of sq.cardNames) if (!squareNames.has(norm(n))) squareNames.set(norm(n), { name: n, categories: [], source: "card" });
for (const [cat, names] of Object.entries(sq.perCategory)) {
  for (const n of names) {
    const k = norm(n);
    if (!k || n.startsWith("(error")) continue;
    if (!squareNames.has(k)) squareNames.set(k, { name: n, categories: [], source: "category-page" });
    const rec = squareNames.get(k);
    if (!rec.categories.includes(cat)) rec.categories.push(cat);
  }
}

console.log("=== Square Online shop ===");
console.log("store API endpoints seen:", sq.apiUrls.slice(0, 8).join(" | ") || "none");
console.log("item count text on page:", sq.countText || "(not found)");
console.log("category nav:", sq.categoryNav.map((c) => c.text).join(", "));
for (const [cat, names] of Object.entries(sq.perCategory)) console.log(`  [${cat}] ${names.length}: ${names.join(" | ")}`);
console.log(`products found: ${squareNames.size}`);
for (const p of [...squareNames.values()].sort((a, b) => a.name.localeCompare(b.name))) {
  console.log(`  - ${p.name}${p.price ? " " + p.price : ""}${p.type ? " (" + p.type + ")" : ""}${p.categories?.length ? " [" + p.categories.join(", ") + "]" : ""}`);
}

console.log("\n=== Astro storefront (commerce API) ===");
console.log(`products: ${sf.size}`);
for (const p of [...sf.values()].sort((a, b) => a.name.localeCompare(b.name))) {
  console.log(`  - ${p.name} [${p.categories.join(", ")}]${p.variations.length > 1 ? " variations: " + p.variations.join(" / ") : ""}`);
}

const missing = [...squareNames.entries()].filter(([k]) => !sf.has(k)).map(([, v]) => v);
const extra = [...sf.entries()].filter(([k]) => !squareNames.has(k)).map(([, v]) => v);

console.log(`\n=== SUMMARY === square_online=${squareNames.size} storefront=${sf.size}`);
console.log("\n=== DIFF ===");
console.log(`ON SQUARE ONLINE BUT MISSING FROM STOREFRONT (${missing.length}):`);
for (const p of missing) console.log(`  - ${p.name}${p.categories?.length ? " [" + p.categories.join(", ") + "]" : ""}`);
console.log(`ON STOREFRONT BUT NOT ON SQUARE ONLINE (${extra.length}):`);
for (const p of extra) console.log(`  - ${p.name} [${p.categories.join(", ")}]`);
