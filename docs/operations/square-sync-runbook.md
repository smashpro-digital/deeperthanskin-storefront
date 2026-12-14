# Square Catalog Sync: Operations Runbook (SmashPro Digital)

Issue: #23. Audience: SmashPro engineers with server access.
Owner-facing guide: [store-owner-guide.md](store-owner-guide.md).

## Architecture

```
Square catalog/inventory ──webhook (HMAC)──►  /public/commerce/square/webhook ─┐
Hosting cron (15 min)  ──► api/cli/square-catalog-sync.php ───────────────────┼─► CatalogSyncRunner ─► MySQL mirror (spd_square_*)
GitHub Actions (backup) ─► /admin/commerce/sync (X-Sync-Token) ───────────────┘                         │
                                                                                                         ▼
GitHub Pages (static Astro) ◄── browser fetches /public/commerce/products ◄─────────────────────────── PHP API
```

- One engine (`api/lib/square_sync/`) serves every trigger. Every run is a **full reconciliation**, so missed webhooks are repaired automatically.
- Webhooks give near-real-time updates. The cron and the Actions monitor are the safety net and the alerting.
- New products work immediately via `/product/view/?id=…` (the 404 page redirects there). The daily Pages rebuild pre-renders their SEO pages.

### Interval rationale
| Trigger | Interval | Cost |
|---|---|---|
| Square webhook | real time | free |
| Hosting cron (primary schedule) | 15 min | free (existing host) |
| GitHub Actions monitor | 30 min requested; GitHub started it 1–4 times a day in December 2026 | free (public repo) |
| Pages rebuild | daily + on push | free |

**The hosting cron is required.** GitHub delays and skips scheduled runs, so the monitor alone leaves up to 18 hours between syncs.

A full sync makes roughly `ceil(objects / 100)` catalog calls plus one inventory call per 100 tracked variations. For this catalog that is about 2–5 calls per run, or roughly 500 calls a day, far below Square's limits. No paid services were added.

## Configuration (names only; never commit values)

On the API host (environment variables, or the `spd_commerce_apps` row where noted). `<APP>` = `DEEPER_THAN_SKIN`.

| Name | Purpose |
|---|---|
| `spd_commerce_apps.square_access_token` or `COMMERCE_<APP>_SQUARE_ACCESS_TOKEN` | Square production access token (existing) |
| `spd_commerce_apps.square_location_id` or `COMMERCE_<APP>_SQUARE_LOCATION_ID` | Location that sells online. Controls location availability, sold-out and inventory (existing; **verify the value**) |
| `COMMERCE_<APP>_SYNC_TOKEN` | Long random secret for `/admin/commerce/sync` and the trusted `sync_db=1` path |
| `COMMERCE_<APP>_WEBHOOK_SIGNATURE_KEY` | Signature key of the Square webhook subscription |
| `COMMERCE_<APP>_WEBHOOK_URL` | The **exact** notification URL registered in Square (see below) |
| `SQUARE_VERSION` (optional) | Square API version; default `2025-01-23` |
| `SQUARE_WEBHOOK_DEFAULT_APP_SLUG` (optional) | Tenant for the legacy `?path=square/webhook` URL; default `deeper-than-skin` |

The legacy prefix `SQUARE_APP_<APP>_` is also accepted.

### T-shirts (Printful print-on-demand)

Printful's Square integration imports an order only if it has a `reference_id` and a shipping address. The website checkout now:
- gives every order a unique `reference_id` (`DTS-YYMMDD-XXXXXXXX`; Printful shows this as the order number);
- asks for a shipping address **only** when the cart contains an item from a ship category, so sea moss checkouts are unchanged.

Optional settings (environment or the `square_sync` block of `config.php`):

| Name | Purpose |
|---|---|
| `SHIP_CATEGORIES` | Comma list of Square category names that need shipping. Default: Apparel, T-Shirts, T-Shirt, Tees, Shirts, Merch, Merchandise |
| `SHIPPING_FEE_CENTS` | Flat shipping fee for carts that ship, e.g. `599`. Unset means no fee |
| `SHIPPING_FEE_NAME` | Label at checkout. Default `Shipping` |

Printful checks Square for new orders periodically (up to 24 hours; "Refresh data" in Printful speeds it up).


GitHub repository settings:

| Name | Type | Purpose |
|---|---|---|
| `SQUARE_SYNC_TOKEN` | secret | Same value as `COMMERCE_<APP>_SYNC_TOKEN` |
| `SQUARE_SYNC_MONITOR_ENABLED` | variable | `true` to enable the monitor workflow (enable **after** deploy) |
| `PUBLIC_COMMERCE_API_BASE`, `PUBLIC_COMMERCE_APP_SLUG` | secrets | Existing build settings |

## Square Developer Dashboard (manual, one-time)

1. **Application → OAuth / Access token permissions** must include `ITEMS_READ`, `INVENTORY_READ` and `MERCHANT_PROFILE_READ`. `CUSTOMERS_READ` is needed for the customer reconciliation report, and `CUSTOMERS_WRITE` only if an import is approved.
2. **Webhooks → Add subscription** (production):
   - URL: `https://smashpro.app/api/v1/index.php?path=public/commerce/square/webhook&app_slug=deeper-than-skin`
   - Events: `catalog.version.updated`, `inventory.count.updated`
   - Copy the **signature key** into `COMMERCE_<APP>_WEBHOOK_SIGNATURE_KEY`. Copy the URL **character for character** into `COMMERCE_<APP>_WEBHOOK_URL`.
   - If a subscription already points at `…?path=square/webhook`, it keeps working (same handler). Set `COMMERCE_<APP>_WEBHOOK_URL` to that URL instead.
3. **Locations:** confirm that the location ID configured above is the one the owner sells online from.

## Deploy (requires owner approval)

> Nothing below has been run. Production changes need explicit approval on issue #23.

1. **Back up the database** (hosting panel → MySQL backup, or `mysqldump` of the SmashPro DB). Keep the backup off the web root.
2. **Back up the live API files:** download `/public_html/smashpro.app/api/` over SFTP. Production has drifted from git (routes were FTP-deployed from `dev`), so diff them against this branch before uploading.
3. **Apply the migration:** run `sql/2026-12-02_square_catalog_sync.sql`. It is additive and idempotent: it creates new tables and adds columns, and does not drop or rewrite anything.
4. **Set the server configuration** listed above.
5. **Upload the API files:** `api/lib/`, `api/cli/` (including its `.htaccess`), `api/v1/index.php` and the changed routes:
   - `admin.commerce.sync.get.php`
   - `public.commerce.products.get.php`
   - `public.commerce.square.webhook.post.php`
   - `square.webhook.post.php`
   - `public.commerce.sync-status.get.php`
   - `public.commerce.square-customers.sync.php`
   - `public.waitlist.post.php`

   **Do not use `scripts/deploy-api.sh --delete`.** The server hosts routes for other apps that are not in this repository.
6. **First sync and verification:**
   ```
   curl -X POST --data "" -H "X-Sync-Token: $TOKEN" "https://smashpro.app/api/v1/index.php?path=admin/commerce/sync&app_slug=deeper-than-skin"
   ```
   Check `status`, `items_fetched`, `items_upserted` and `hidden_reasons`. A large `not_at_location` count means the location ID is wrong. If `items_deleted` is withheld, review the list before confirming with `allow_mass_removal=1`.
7. **Add the hosting cron** (cPanel → Cron Jobs):
   `0,15,30,45 * * * * php /home/<account>/public_html/smashpro.app/api/cli/square-catalog-sync.php --app=deeper-than-skin --customers` (`--customers` also adds new consented website signups to Square)
8. **Configure the Square webhook** (above). Then edit a test item's description in Square and confirm the change on the site within about a minute.
9. **Merge the PR to `main`.** GitHub Pages deploys the frontend. Then set `SQUARE_SYNC_TOKEN` and `SQUARE_SYNC_MONITOR_ENABLED=true`.
10. **Verify production:**
    - `GET …?path=public/commerce/sync-status&app_slug=deeper-than-skin` returns `health: healthy`.
    - `/category/sea-moss-gel/` lists every Sea Moss Gel item that Square has in that category.
    - Book buttons open the Square Appointments page.
    - A test checkout reaches the Square payment page (do not complete payment).
11. **Owner acceptance:** the owner makes a real edit in Square and confirms it on the site.

## Monitoring

- `GET …?path=public/commerce/sync-status&app_slug=deeper-than-skin` is public and returns no secrets or PII. `health` is one of `healthy`, `degraded`, `stale` (no success in 60 min), `failing` (3+ failed runs) or `never_synced`.
- History is in the `spd_square_sync_runs` table (stats JSON per run). Webhook audit is in `spd_square_webhook_events`.
- **Alerts:** the GitHub monitor opens a `square-sync-alert` issue, which emails watchers, and closes it automatically when the sync recovers. It checks the health right after its own sync, so it does not notice a missing hosting cron.

## Manual sync fallback

Use any of these:
- `curl -X POST --data "" -H "X-Sync-Token: …" "https://smashpro.app/api/v1/index.php?path=admin/commerce/sync&app_slug=deeper-than-skin"`
- GitHub → Actions → "Square catalog sync" → **Run workflow**
- SSH: `php api/cli/square-catalog-sync.php --app=deeper-than-skin`

## Troubleshooting

| Symptom | Check |
|---|---|
| `failed`: "Database migration not applied" | Run the SQL migration |
| `failed`: "Square API HTTP 401" | Token revoked or expired: rotate it in Square, update the config |
| `failed`: "Square returned no catalog items" | Wrong token or environment. The storefront is protected and kept as is |
| `warning`: "Removal withheld" | Many items vanished at once. Confirm with the owner, then re-run with `allow_mass_removal=1` |
| Items hidden with `not_at_location` | Location ID mismatch, or item not enabled at the online location |
| `warning`: "Configured Square location would hide N of M sellable items" | The location ID doesn't match where the owner's items are sold. The location filter was ignored so the site stays populated. Fix the location ID. Use `allow_location_hiding=1` only if the hiding is intended |
| `items_without_category` > 0 | Items with no Square category show in Shop/search but on no category page. The owner assigns a category in Square |
| A category page misses new items | The new items may sit under a differently named Square category (e.g. "Sea Moss Gels" vs "Sea Moss Gel"). Compare category names in Square against the page slug |
| Items hidden with `no_fixed_price` | Variable-price items cannot be sold online. The owner sets a price |
| Webhook returns 503 | Signature key or URL not configured |
| Webhook returns 401 | `COMMERCE_<APP>_WEBHOOK_URL` does not exactly match Square's URL, or wrong key |
| `health` is `stale` but `last_status` is `success` | The hosting cron is missing or not running ("Deploy", step 7). In `spd_square_sync_runs`, its runs have the trigger `cron`; GitHub's have `schedule` |
| Monitor workflow stopped running | GitHub pauses schedules after 60 days without repo activity. Re-enable it. The hosting cron is unaffected |

## Rollback

- **API:** re-upload the files backed up in deploy step 2. The new tables and columns can stay; old code ignores them.
- **Catalog data:** each sync only upserts or hides rows. To undo, restore the DB backup from step 1.
- **Frontend:** revert the merge commit on `main`. Pages redeploys the previous build.
- **Automation:** set `SQUARE_SYNC_MONITOR_ENABLED=false`, remove the cron entry, and disable the Square webhook subscription.

## Customer email reconciliation

See [customer-email-reconciliation.md](customer-email-reconciliation.md).
