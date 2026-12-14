
<img width="1877" height="847" alt="image" src="https://github.com/user-attachments/assets/cc35796a-110c-4f39-b1db-6b166f92f223" />

# Deeper Than Skin — Storefront
**Wellness that begins within.**
This repository contains the official storefront and brand landing experience for **Deeper Than Skin**, a holistic wellness brand centered on intentional healing, community, and original provision.

The site is built as a **static, high‑performance frontend** and integrates with **Square** for secure checkout, service bookings, and subscriptions — allowing us to stay lean, flexible, and aligned with our event‑driven sales model.

---

## 🌱 Live Site
👉 [https://shop.deeperthanskin.store/]

---

## 🧭 Project Purpose

Deeper Than Skin is evolving beyond traditional e‑commerce.

This storefront serves as:
- A **brand‑first landing experience**
- A gateway to curated wellness products
- A bridge between commerce and community
- The public-facing entry point ahead of our Genesis community launch

Commerce supports the mission — it does not define it.

---

## 🛍️ What This Site Supports

- Detox & cleanse kits  
- Cold‑pressed juices  
- Sea moss & herbal products  
- Ionic footbath service bookings  
- Event‑based and seasonal product drops  
- Square-powered checkout & subscriptions  

---

## 🧱 Tech Stack

- **HTML5 / CSS3 / Vanilla JavaScript**
- **GitHub Pages** (static hosting)
- **Square** (payments, bookings, subscriptions)
- No frameworks, no lock‑in, optimized for speed and clarity

---

## 🔐 Security & Architecture

- No secrets or private keys stored in this repository
- Payments and sensitive data are handled entirely by Square
- Safe to remain a public repository
- Designed for long-term maintainability

---

## 🌿 Brand Ecosystem

- **DeeperThanSkin.store** → Commerce & services  
- **ReturnToTheGarden.co** → Community, governance, and education  
- **Genesis (mobile app)** → Daily practice & accountability *(coming later)*  

Each layer has a distinct purpose and audience.

---

## 🚀 Deployment

This site is deployed via **GitHub Pages** directly from the `main` branch.

Updates go live automatically on commit.

### API Deploy Workflow

API files are transferred over SFTP only. The scripts check the server against the key in
`scripts/api-host-key` before they send the password, and stop if it differs.
For a manual transfer, set FileZilla to SFTP on port 2222, never FTP.
Credentials are loaded from a local `.env.ftp` file and must never be committed.

1. Install `lftp` and `ssh`.
   - Git Bash/MSYS2: install the `lftp` package through MSYS2.
   - WSL Ubuntu: `sudo apt update && sudo apt install lftp`.
   - macOS: `brew install lftp`.
   - On this Windows workstation, MSYS2 is installed at `C:\msys64` and the npm
     scripts call `C:\msys64\usr\bin\bash.exe` directly.

2. Create local credentials in `.env.ftp`. An `FTP_PORT` line from an older copy is ignored.

   ```bash
   FTP_HOST=your-host
   FTP_USER=your-user
   FTP_PASS=your-password
   FTP_REMOTE_ROOT=/public_html/smashpro.app
   ```

3. Deploy API routes only. This uploads changed files from `api/v1/routes/` to
   `$FTP_REMOTE_ROOT/api/v1/routes/` and does **not** delete remote files.

   ```bash
   npm run deploy:api-routes
   ```

   The scripts cannot delete remote files, because other projects keep files in
   the same folders. Remove an old route file by hand, by name. Server `.htaccess`
   files in `api/v1` are managed on the server and are not uploaded.

4. Deploy the full `api/` folder when router/bootstrap files changed.

   ```bash
   npm run deploy:api
   ```

   Full API deploys never delete remote files either.
   The scripts exclude `.env*`, config files, logs, tests, SQL, README/scratch
   files, `.git`, `.github`, and `node_modules`.

5. Verify with the health check or Postman:

   ```http
   GET {{api_base}}?path=health
   ```

   For Square customer sync updates, use a dry run first:

   ```http
   POST {{api_base}}?path=public/commerce/square-customers/sync&app_slug=deeper-than-skin&api_key={{api_key}}
   Content-Type: application/json

   {
     "limit": 25,
     "dry_run": true
   }
   ```

Frontend files do not deploy through these scripts; the storefront still deploys through
the normal GitHub Pages build from `main`. Keep `.vscode/sftp.json` local only.

---

## 🔄 Square Catalog Sync & Operations

Square is the source of truth for products. Changes reach the site automatically (webhooks + scheduled reconciliation).

- Store owner guide: [docs/operations/store-owner-guide.md](docs/operations/store-owner-guide.md)
- Engineering runbook (deploy, config names, monitoring, rollback): [docs/operations/square-sync-runbook.md](docs/operations/square-sync-runbook.md)
- Customer email reconciliation: [docs/operations/customer-email-reconciliation.md](docs/operations/customer-email-reconciliation.md)
- Tests: `npm test` (PHP sync tests + build + browser tests, synthetic data only)

---

## ✨ Built With Intention

Created in partnership with **SmashPro Digital**  
Product Strategy • UX/UI • Web & Mobile Engineering

© Deeper Than Skin. All rights reserved.
