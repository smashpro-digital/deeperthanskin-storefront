# Customer Email Records: Findings and Reconciliation Procedure

Issue: #23. This file is public. **Never add customer names, addresses or counts tied to individuals here.** Real results go only in the private report file and in private correspondence with the owner.

## What the code shows (evidence)

| Website form | Where the address went | In Square? |
|---|---|---|
| Waitlist / newsletter (`/`, `/signup`, `/ritual-list`) → `public/waitlist` | `spd_waitlist` (SmashPro MySQL) | **No** on `main`. A `dev`-only Square customer sync existed but was never merged |
| Older waitlist route (`waitlist.post.php`) | `spd_users` + `spd_user_applications` | No |
| Starter-kit quiz / `/trial` → `public/quiz-lead` | **Not stored.** Emailed to the owner's notification address only | No |
| Waitlist confirmation emails | `spd_email_logs` (recipient and subject) | n/a, secondary evidence only |

Conclusion: website sign-ups were never transferred to the Square Customer Directory. That is why the owner cannot find them in Square. Records in `spd_waitlist` and the legacy tables are **recoverable**. Quiz and trial leads exist only in the owner's mailbox; they could be exported from there as CSV and fed to the tool with `--csv`. No other email-marketing integration (Mailchimp, Klaviyo and so on) exists in this repository.

### Consent caveat
The signup forms send `consent=1` from a hidden field rather than a checkbox, so the stored flag shows that the form was submitted, not that the person explicitly opted in to marketing. The reconciliation report labels this, and imports never set Square marketing preferences. The owner should treat imported contacts as **not confirmed for campaigns** until consent is verified. Recommended follow-up (needs owner decision): add an explicit, unchecked marketing opt-in checkbox to the forms.

## Procedure

**Import into Square (approved backfill, then automatic):**
```
# one-time backfill: refused unless expected_count matches the current dry-run count
curl -s -X POST --data "" -H "X-Sync-Token: <sync token>" \
  "https://smashpro.app/api/v1/index.php?path=admin/commerce/customer-sync&app_slug=deeper-than-skin&mode=backfill&approved_by=<name>&expected_count=<n>"
```
- After the backfill, the 15-minute cron with `--customers` adds new consented signups automatically: at most 10 per run, withheld if more than 50 are waiting.
- It only creates customers. It never edits or deletes anyone and never sets marketing preferences.
- Every created Square customer id is logged in `spd_square_customer_sync_log` (email stored as a hash) for rollback. Responses are counts only.
- Optional: set `CUSTOMER_GROUP_ID` in the `square_sync` block of `config.php` to add imported customers to a Square group, for example "Website signups".
- The Square token needs `CUSTOMERS_READ` and `CUSTOMERS_WRITE`.

**Quick dry run without SSH (counts only):**
```
curl -s -X POST --data "" -H "X-Sync-Token: <sync token>" \
  "https://smashpro.app/api/v1/index.php?path=admin/commerce/customer-reconcile&app_slug=deeper-than-skin"
```
This is read-only and returns aggregate counts only: no addresses or names. It needs the Square token to have `CUSTOMERS_READ`. The detailed report and any import still use the CLI below.


1. **Dry run** (read-only everywhere; on the API host):
   ```
   php api/cli/customer-email-reconcile.php --app=deeper-than-skin \
     --report=/home/<account>/private/dts-customer-reconcile.csv
   ```
   Stdout shows only counts and masked samples:
   - sources and row counts
   - invalid addresses and duplicates
   - matched in Square
   - local-only (recoverable), with and without recorded consent
   - Square-only
   - Square unsubscribes
   - consent conflicts

   The CSV has full detail. Keep it private and delete it when done.
2. **Owner review:** share the counts privately with the owner and agree which records to import (default: local-only with recorded consent).
3. **Approved import** (adds customers only; never edits or deletes):
   ```
   php api/cli/customer-email-reconcile.php --app=deeper-than-skin \
     --apply --approved-by="<owner name>" --backup-dir=/home/<account>/private/backups \
     [--group-id=<Square customer group for "Website signups">]
   ```
   - A JSON backup of every local source row and of the Square directory is written first.
   - Deterministic idempotency keys make re-runs safe.
   - Each profile gets a note stating its source and consent status.
4. Post **aggregate counts only** to issue #23.

If records turn out to be unrecoverable (for example, quiz leads no longer in the mailbox), document the gap and its cause in private correspondence. Do not reconstruct data from guesses.
