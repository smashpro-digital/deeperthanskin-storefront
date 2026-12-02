/**
 * Browser regression tests for the storefront (issue #23).
 *
 * Runs against the built site (`npm run build` first) served by
 * `astro preview`. Every commerce API call is answered with SYNTHETIC data
 * via request interception, so no real products, customers or payments
 * are touched and no network access is needed.
 *
 *   npm run build && npm run test:e2e
 */
import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join, resolve, dirname } from "node:path";
import { fileURLToPath } from "node:url";
import { createRequire } from "node:module";

const require = createRequire(import.meta.url);
const { chromium } = require("playwright");

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const DIST = join(ROOT, "dist");
const PORT = 4329;
const BASE = `http://127.0.0.1:${PORT}`;
const BOOKING_HOST = "https://deeper-than-skin-llc.square.site";
const LIVE_BOOKING_URL = "https://deeper-than-skin-llc.square.site/s/appointments";

const NEW_PRODUCT = {
  id: "SYNTH_ITEM_NEWKIT",
  name: "Synthetic Detox Kit",
  description: "Synthetic product created after the last site build.",
  image_url: "",
  variation_id: "SYNTH_VAR_NEWKIT",
  price_money: { amount: 4500, currency: "USD" },
  has_price: true,
  variations: [
    {
      id: "SYNTH_VAR_NEWKIT",
      variation_id: "SYNTH_VAR_NEWKIT",
      name: "Regular",
      price_money: { amount: 4500, currency: "USD" },
      has_price: true,
      is_active: true,
      sold_out: false,
    },
  ],
  has_variations: false,
  purchase_options: [],
  categories: [],
  category_slugs: [],
  is_active: true,
  sold_out: false,
};

let server;
let browser;
const checkoutRequests = [];

function waitForServer(url, timeoutMs = 30000) {
  const started = Date.now();
  return new Promise((resolveP, reject) => {
    const tick = async () => {
      try {
        const r = await fetch(url);
        if (r.status < 500) return resolveP();
      } catch {}
      if (Date.now() - started > timeoutMs) return reject(new Error("preview server did not start"));
      setTimeout(tick, 300);
    };
    tick();
  });
}

async function newPage() {
  const page = await browser.newPage();
  await page.route("**/*", async (route) => {
    const url = new URL(route.request().url());
    if (url.origin === BASE) return route.continue();

    if (url.hostname === "smashpro.app") {
      const path = url.searchParams.get("path") || "";
      if (path === "public/commerce/products") {
        return route.fulfill({ json: { ok: true, count: 1, items: [NEW_PRODUCT] } });
      }
      if (path === "public/commerce/checkout") {
        checkoutRequests.push(JSON.parse(route.request().postData() || "{}"));
        return route.fulfill({ json: { ok: true, checkout_url: "https://checkout.example.test/pay/synthetic" } });
      }
      return route.fulfill({ json: { ok: true, items: [], categories: [] } });
    }

    if (url.hostname === "checkout.example.test") {
      return route.fulfill({ contentType: "text/html", body: "<h1>Synthetic Square checkout</h1>" });
    }
    return route.abort(); // fonts, analytics, CDNs: not needed for these checks
  });
  return page;
}

before(async () => {
  server = spawn("npx", ["astro", "preview", "--host", "127.0.0.1", "--port", String(PORT)], {
    cwd: ROOT,
    stdio: "ignore",
  });
  await waitForServer(BASE + "/");
  browser = await chromium.launch();
});

after(async () => {
  await browser?.close();
  server?.kill();
});

test("a product created in Square after the last build opens via the runtime product page", async () => {
  const page = await newPage();
  await page.goto(`${BASE}/product/${NEW_PRODUCT.id}/`);
  await page.waitForURL(/\/product\/view\/\?id=SYNTH_ITEM_NEWKIT/);
  await page.getByText(NEW_PRODUCT.name).first().waitFor({ timeout: 10000 });
  await page.close();
});

test("Buy now sends the selected Square variation to checkout and redirects to Square", async () => {
  const page = await newPage();
  checkoutRequests.length = 0;
  await page.goto(`${BASE}/product/view/?id=${NEW_PRODUCT.id}`);
  await page.locator("#checkout").click();
  await page.waitForURL("https://checkout.example.test/pay/synthetic");
  assert.equal(checkoutRequests.length, 1);
  assert.deepEqual(checkoutRequests[0].cart, [{ variation_id: "SYNTH_VAR_NEWKIT", qty: 1 }]);
  await page.close();
});

test("Add to cart stores the item with its variation", async () => {
  const page = await newPage();
  await page.goto(`${BASE}/product/view/?id=${NEW_PRODUCT.id}`);
  await page.locator("#add").click();
  const cart = await page.evaluate(() => {
    for (let i = 0; i < localStorage.length; i++) {
      const v = localStorage.getItem(localStorage.key(i));
      if (v && v.includes("SYNTH_VAR_NEWKIT")) return v;
    }
    return null;
  });
  assert.ok(cart, "cart in localStorage contains the synthetic variation");
  await page.close();
});

test("booking buttons link to the owner's Square Appointments page", async () => {
  const page = await newPage();
  for (const path of ["/", "/detox-experience/", "/services/"]) {
    await page.goto(BASE + path);
    const hrefs = await page.$$eval("a[href]", (as) => as.map((a) => a.href));
    const booking = hrefs.filter((h) => /appointments|book/i.test(h) && /square/i.test(h));
    assert.ok(booking.length > 0, `${path} has a booking link`);
    for (const h of booking) {
      assert.ok(h.startsWith(BOOKING_HOST), `${path}: ${h} should point to ${BOOKING_HOST}`);
      // /appointments (without /s/) is a dead Square page as of 2026-12-02.
      assert.ok(!/square\.site\/appointments\/?$/.test(h), `${path}: ${h} is the dead booking URL; use ${LIVE_BOOKING_URL}`);
    }
  }
  await page.close();
});

test("built pages contain no placeholder booking or checkout links", () => {
  const offenders = [];
  const walk = (dir) => {
    for (const name of readdirSync(dir)) {
      const p = join(dir, name);
      if (statSync(p).isDirectory()) walk(p);
      else if (p.endsWith(".html")) {
        const html = readFileSync(p, "utf8");
        if (/REPLACE_WITH|-LINK["']|squareup\.com\/appointments\/book\/[A-Z-]+LINK/.test(html)) offenders.push(p);
      }
    }
  };
  walk(DIST);
  assert.deepEqual(offenders, []);
});
