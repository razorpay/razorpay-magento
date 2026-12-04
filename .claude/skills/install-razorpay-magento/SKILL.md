---
name: install-razorpay-magento
description: Guides an assisted, safe installation of the Razorpay_Magento payment plugin into an existing Magento 2 store. Use when a user asks to install, set up, add, or upgrade the Razorpay plugin / Razorpay payment method in their Magento, or to configure a local Magento dev environment for this plugin. Handles pre-flight compatibility checks, the install + enable + upgrade command sequence, verification, and the manual steps (API keys, 2FA) that a human must do. Safe by default so it can be run by merchants on real stores as well as by engineers on dev setups.
---

# Install Razorpay_Magento into Magento 2

## Purpose

Install (or upgrade) the `Razorpay_Magento` plugin into an existing Magento 2
installation, as an **assisted** workflow: the agent runs the deterministic steps,
pauses at every step that is irreversible, security-sensitive, or needs a human
secret, and verifies the result. It automates roughly the deterministic 80%; the
remaining 20% (API keys, enabling the method, a real test payment) is inherently
manual.

## When to use

Trigger on requests like: "install the Razorpay plugin in my Magento", "add Razorpay
as a payment method", "set up razorpay-magento locally", "upgrade the Razorpay
Magento plugin", or "configure a Magento dev environment for this plugin".

This skill installs the plugin **into a Magento store**. It does NOT install Magento
itself — a working Magento 2 install must already exist.

## Audience & safety posture

This workflow may be run by a **merchant on a real (possibly production) store** or by
an **engineer on a throwaway dev box**. Treat every run as potentially production:

- **Never** run destructive or security-weakening steps automatically. Disabling 2FA,
  resetting an admin password, dropping DB rows, or `setup:upgrade` on an un-backed-up
  production DB require an explicit, informed "yes" from the user first.
- Before any database-mutating step (`setup:upgrade`), confirm a backup exists and
  recommend maintenance mode.
- Secrets (Razorpay API keys, DB passwords) are entered by the human, never guessed,
  logged, or sent anywhere. The agent must not read them back into chat.

## Core principle

> Automate the deterministic command sequence. Pause for every human checkpoint.
> Verify before declaring success. When unsure whether the target is production, ask.

---

## Workflow

### Phase 0 — Locate the Magento root and run pre-flight

1. Determine the Magento installation root (the directory containing `bin/magento`,
   `app/etc/env.php`, `composer.json`, `pub/`, `vendor/`). Ask the user if not obvious.
   This is NOT the plugin repo — it is the store's install directory.
2. Run the read-only pre-flight check:
   ```
   python3 scripts/preflight.py preflight <magento_root>
   ```
3. Read the verdict:
   - **BLOCKED (any FAIL):** stop and resolve first. The common FAIL is an incompatible
     **PHP version** — the plugin requires `7.*` or `^8.1` (PHP 7.x, or 8.1 up to <9.0);
     `composer require` will refuse otherwise.
   - **PROCEED WITH CAUTION (WARN):** review each warning. A DB-connectivity warning means
     `setup:upgrade` will fail. A "plugin already present" warning means this is a
     re-install/upgrade — adjust accordingly.
   - **READY:** continue.
4. Note the **Magento mode** from the report:
   - `developer` — `setup:di:compile` is optional.
   - `production` — `setup:di:compile` is required; treat the box as production and
     apply the full safety posture (backup + maintenance mode confirmations).

### Phase 1 — Confirm intent and safety (human checkpoint)

Before changing anything, confirm with the user:
- Is this a **dev/test** environment or a **real/production** store?
- For production: is there a **recent DB backup**? Offer to enable **maintenance mode**
  around the install (`php bin/magento maintenance:enable` … `maintenance:disable`).
- Which **install method**:
  - **Composer** (published release): `composer require razorpay/magento` — recommended
    for merchants; pulls the `razorpay/razorpay` SDK automatically.
  - **Manual / local code**: copy or symlink the plugin source into
    `app/code/Razorpay/Magento/` — used to test a specific checkout of this repo. With
    this path the SDK is not auto-resolved by Composer; ensure `razorpay/razorpay` is
    available (see references/manual-and-dev.md).

### Phase 2 — Install and register (run from the Magento root)

Run these in order. Stop and report if any command fails; do not blindly continue.

1. **Install the code** (one of):
   ```
   composer require razorpay/magento        # composer path
   ```
   or place the code under `app/code/Razorpay/Magento/` (manual path).
2. **Enable the module:**
   ```
   php bin/magento module:enable Razorpay_Magento
   ```
3. **Install cron jobs** (needed for order-status updates and cancel-pending-orders):
   ```
   php bin/magento cron:install
   ```
4. **Compile DI** (required in production mode; optional in developer mode):
   ```
   php bin/magento setup:di:compile
   ```
5. **Run setup upgrade** — DATABASE-MUTATING. Confirm backup/maintenance first on
   production (Phase 1):
   ```
   php bin/magento setup:upgrade
   ```
6. **Flush cache:**
   ```
   php bin/magento cache:flush
   ```

### Phase 3 — Verify

Run the read-only verification:
```
python3 scripts/verify.py verify <magento_root>     # alias: preflight.py verify
```
Expect: plugin files present, `module:status` = enabled, and the `payment/razorpay`
config node readable. If `module:status` is not enabled, re-check Phase 2 output.

### Phase 4 — Manual steps the human must do (checkpoints)

These cannot be fully automated and must be surfaced to the user:

1. **Admin access.** Direct the user to the admin panel. The admin path is randomized;
   find it with `php bin/magento info:adminuri`. (Dev-only recovery steps — admin
   password reset, the Magento 2.4 2FA wall — are in references/manual-and-dev.md and
   must only be used on dev boxes, never production.)
2. **Enter API keys (secret — human-entered).** In the admin:
   Stores → Configuration → Sales → Payment Methods → Razorpay. Set **Enabled = Yes**,
   enter the merchant's **Key ID** and **Key Secret** (test keys `rzp_test_…` first),
   click **Save Config**. The agent must NOT ask for or handle the secret values itself.
3. **Webhook (recommended).** For reliable order updates, set up the webhook + webhook
   secret in both the Razorpay Dashboard and the Magento admin (they must match). See
   references/manual-and-dev.md.
4. **Cache.** If the admin shows an invalidated-cache banner, run `php bin/magento
   cache:flush` again.

### Phase 5 — Validate end-to-end (human-assisted)

Guide the user to place a **test-mode** order: add a product → checkout → choose
Razorpay → pay with test credentials → confirm the order reaches Processing. This is the
only proof the integration truly works; the command steps succeeding is not sufficient.

---

## Idempotency & re-runs

- Re-running is generally safe: `module:enable` is a no-op if already enabled;
  `setup:upgrade` re-applies pending schema only. If pre-flight reports the plugin is
  already present, treat the run as an **upgrade** (`composer update razorpay/magento`
  then `setup:upgrade`) rather than a fresh install.
- If a run is interrupted, re-run pre-flight first to see the current state before
  resuming.

## Bundled resources

- `scripts/preflight.py` — read-only pre-flight checks AND post-install verification
  (`preflight` and `verify` subcommands). Never mutates anything.
- `scripts/verify.py` — thin convenience wrapper that calls `preflight.py verify`.
- `references/manual-and-dev.md` — the manual/dev-only details: admin password reset,
  the 2.4 2FA wall (dev-only), webhook setup, the manual `app/code` install path, and
  SDK handling for zip installs.
- `references/troubleshooting.md` — common install-time failures and their fixes.

## Hard rules (do not violate)

1. Never disable 2FA, reset an admin password, or weaken any security control without an
   explicit, informed confirmation, and never on a production store.
2. Never run `setup:upgrade` on a production DB without confirming a backup exists.
3. Never request, store, echo, or transmit Razorpay API keys or DB passwords. Keys are
   entered by the human in the admin UI.
4. Never edit Magento core (`vendor/magento/`) or the Razorpay SDK (`vendor/razorpay/
   razorpay/`) as part of installation.
5. If any command fails, stop and report the real output — do not fabricate success.
