# Razorpay–Magento Plugin — Onboarding & Learnings

A guide for engineers new to the `razorpay-magento` plugin. Read this before diving
into the code: the code is self-documenting, but the *mental model* and the
*operational gotchas* are not. This doc captures the "why" and "how".

> Scope: this explains how the plugin works conceptually, how it's structured, the
> payment flows, implementation caveats, and how to set up a local dev environment.
> It is intentionally free of secrets and merchant-specific values.

---

## 1. What this is (the 30-second version)

Three separate things, often confused:

- **Magento** — open-source e-commerce platform (PHP; now Adobe Commerce). It's the
  *online store*: catalog, cart, checkout, orders, admin dashboard. A merchant installs
  and runs Magento on **their own server**.
- **Razorpay** — a payment gateway / fintech service running on Razorpay's servers
  (`https://api.razorpay.com`). It *collects money* (cards, UPI, netbanking, wallets, EMI).
- **`razorpay-magento` (this repo)** — the **glue**: a Magento *module* (a.k.a. plugin/
  extension) that adds Razorpay as a payment option inside a Magento store.

```
┌─────────────┐      ┌──────────────────┐      ┌─────────────┐
│   Magento   │◄────►│  razorpay-magento │◄────►│  Razorpay   │
│ (the store) │      │   (this plugin)   │      │  (payments) │
└─────────────┘      └──────────────────┘      └─────────────┘
```

Magento does not know how to talk to Razorpay out of the box. This plugin teaches it.
Razorpay builds and maintains it so Magento merchants have an official, install-and-go
way to accept payments through Razorpay.

---

## 2. The merchant / distribution model (internalize this early)

- **Self-hosted.** Each merchant runs their *own* Magento install on their *own* server.
  Razorpay does **not** host these stores.
- **One shared codebase.** There is exactly one plugin codebase (this repo). Every
  merchant uses the same code. There is **no per-merchant code**.
- **Changes ship as versions.** A fix/feature is merged here → released on GitHub +
  Composer (Packagist) as a new version (e.g. `4.2.5` → `4.2.6`).
- **Merchants pull updates; they are not pushed.** A merchant only receives a change when
  **they** upgrade (`composer update razorpay/magento` or re-applying a `code.zip`). An
  update cannot be forced onto a merchant's server.

Consequences for development:
- **Many merchants run older versions.** Reported issues are often already fixed in a newer
  release, so checking the version is usually the first step.
- **Backward compatibility is non-negotiable.** Schema and behavior changes must not
  break merchants still on older versions.
- **"Merchant-specific" = config-driven, never code-specific.** To make behavior vary
  per merchant, ship it to everyone but gate it behind an admin **config setting** the
  merchant controls. A single merchant cannot be special-cased in shared code.
- **A merchant's live site can't be hot-fixed directly.** Fixes go into the codebase and
  ship as a release that the merchant then upgrades to. Reproduce issues on a local setup.

---

## 3. Magento fundamentals you must know

### What a "module" is
A module is a **self-contained folder of code that adds one feature** to Magento.
Magento itself is built *out of* hundreds of modules (`vendor/magento/module-sales`,
`module-checkout`, `module-payment`, ...). `Razorpay_Magento` is just one more module.

Naming is always `Vendor_ModuleName` → `Razorpay_Magento` lives at `Razorpay/Magento/`.

A folder becomes a recognized module via two files:
- `registration.php` — "a module named `Razorpay_Magento` lives here" (3 lines).
- `etc/module.xml` — name, version, and load order (`<sequence>` declares it loads
  after `Magento_Sales`, `Magento_Payment`, `Magento_Config`).

### Where modules live
- `app/code/Vendor/Module/` — modules you hand-write / develop locally. **You edit these.**
- `vendor/vendor/module/` — modules installed via Composer. **Don't edit** (overwritten on
  update). This is where `composer require razorpay/magento` puts the plugin.

Same module, same structure — only the home and workflow differ.

### Create vs. Override (the golden rule)
> **Never edit Magento core files in `vendor/magento/`.** Upgrades overwrite them, and you
> risk breaking shared behavior. Instead, create your own module and *override from the
> outside* via config in `etc/`.

| Want to… | Mechanism | Declared in | Example in this repo |
|---|---|---|---|
| Tweak a method's input/output | **Plugin / interceptor** | `di.xml` | `Plugin/CsrfValidatorSkip.php` |
| Replace a class entirely | **Preference** | `di.xml` | — |
| React after an event | **Observer** | `events.xml` | `Observer/AfterPlaceOrderObserver.php` |
| Reconfigure deps | **virtualType / arguments** | `di.xml` | `RazorpayLogger` |
| Change UI | **Layout / template override** | `view/` + layout XML | checkout JS |

Note the terminology clash: Magento uses **"Plugin"** for the interceptor technique
above (the `Plugin/` folder), *and* "plugin" colloquially for the whole module. Different
meanings — watch context.

---

## 4. Repo anatomy (folder by folder)

```
razorpay-magento/
├── registration.php  Registers the module with Magento
├── composer.json     Package name razorpay/magento, deps (razorpay/razorpay SDK, PHP)
├── etc/              CONFIGURATION — the wiring that ties everything to Magento
│   ├── module.xml        module name/version/load order
│   ├── payment.xml       registers "Razorpay" as a payment method
│   ├── config.xml        default config values
│   ├── di.xml            dependency injection + plugins/interceptors + RazorpayLogger
│   ├── events.xml        maps Magento events → Observers
│   ├── crontab.xml       schedules the Cron jobs
│   ├── adminhtml/        admin config fields (Key ID/Secret inputs)
│   ├── frontend/         frontend routes (URL → Controller)
│   ├── graphql/ + schema.graphqls   GraphQL API (headless checkout)
│   └── csp_whitelist.xml allows loading Razorpay's checkout script
├── Controller/       URL endpoints (the payment flow entry points)
│   ├── BaseController.php            shared parent: loads keys, builds $this->rzp
│   └── Payment/
│       ├── Order.php       creates the Razorpay order (order->create)
│       ├── Callback.php    browser returns here after payment (Path A)
│       ├── Validate.php    verifies payment signature, marks order paid (Path A)
│       ├── Webhook.php     server-to-server confirmation from Razorpay (Path B)
│       ├── ResetCart.php   resets cart after order
│       └── FormDataAnalytics.php  telemetry endpoint (NOT payments)
├── Model/            Business logic + data (the "brains")
│   ├── Config.php          reads plugin settings (keys, enabled, timeouts)
│   ├── PaymentMethod.php    payment method definition: capture, refund
│   ├── OrderLink.php + ResourceModel/   maps Magento order ↔ Razorpay order (DB)
│   ├── WebhookEvents.php / WebhookUrl.php   webhook handling
│   ├── TrackPluginInstrumentation.php       telemetry / instrumentation helper
│   └── Resolver/           GraphQL implementations (PlaceRazorpayOrder, etc.)
├── Observer/         React to Magento events
│   ├── AfterPlaceOrderObserver.php    runs after an order is placed
│   └── AfterConfigSaveObserver.php    runs when merchant saves config
├── Plugin/           Intercept Magento's own methods (overrides)
│   ├── CsrfValidatorSkip.php          skip CSRF for Razorpay callback/webhook URLs
│   └── Sales/...OrderIdentityPlugin   tweak order-confirmation email behavior
├── Cron/             Scheduled background jobs
│   ├── CancelPendingOrders.php            cancel unpaid orders after timeout
│   ├── UpdateOrdersToProcessing.php       (legacy) finalize webhook-confirmed orders
│   └── UpdateOrdersToProcessingV2.php     current version of the above
├── Setup/
│   └── UpgradeSchema.php   adds custom DB columns (e.g. rzp_webhook_notified_at)
├── Constants/OrderCronStatus.php   shared constant values
└── view/             Frontend: checkout JS, templates, layout
    ├── frontend/      razorpay-payments.js, razorpay-method.js, razorpay-form.html
    └── adminhtml/     admin UI pieces
```

Mental model: the folders are *workers*; `etc/` is the *job board* telling Magento which
worker to call and when. Nothing runs unless `etc/` wires it up.

---

## 5. The payment flow (how money actually moves)

### Creating the order
1. Customer picks Razorpay at checkout; the frontend JS (`view/frontend/`) calls
   `Controller/Payment/Order.php`.
2. `BaseController` has already loaded the merchant's keys and built a Razorpay API client:
   ```php
   $this->key_id     = $this->config->getConfigData(Config::KEY_PUBLIC_KEY);
   $this->key_secret = $this->config->getConfigData(Config::KEY_PRIVATE_KEY);
   $this->rzp        = new Api($this->key_id, $this->key_secret);
   ```
3. `Order.php` builds a payload (amount in **paise**, currency, line items, shipping,
   customer details) and calls:
   ```php
   $order = $this->rzp->order->create($orderPayload);   // → HTTPS POST to Razorpay
   ```
4. This `create()` lives in the **SDK** (`vendor/razorpay/razorpay/src/Order.php`), which
   calls `src/Request.php` → `POST https://api.razorpay.com/v1/orders`, authenticating with
   the merchant's Key ID/Secret (HTTP Basic Auth). **Do not edit the SDK from this repo** —
   it's a separate package (`razorpay-php`).
5. Razorpay returns an order id (`order_...`). The plugin sends it to the browser, which
   opens the Razorpay checkout popup. **The customer pays Razorpay directly** — the money
   collection does not pass through the Magento server.

### Confirming the payment — TWO independent paths (the key concept)
This redundancy is deliberate: it keeps confirmation reliable even if one path fails.

```
                 Customer pays in Razorpay popup
                            │
         ┌──────────────────┴───────────────────┐
         ▼ PATH A: Callback (sync, browser)       ▼ PATH B: Webhook (async, server→server)
  Callback.php → Validate.php                 Webhook.php
  verifyPaymentSignature()                    verifyWebhookSignature()
  (uses the API Key Secret)                   (uses the separate WEBHOOK secret)
  Marks order Processing immediately          Stores rzp_webhook_notified_at
                                              → Cron finalizes it after a wait
```

- **Path A (Callback/Validate)** depends on the customer's browser completing the round
  trip. Fast, but browser-dependent.
- **Path B (Webhook)** is Razorpay's servers independently POSTing to the store. Works even
  if the customer closes the tab / loses network. **This is the source of truth / safety net.**

---

## 6. Signature verification — there are TWO, with different secrets

Both paths cryptographically verify the message is genuinely from Razorpay (prevents a user
forging "payment succeeded"). **Never weaken or bypass this.**

| | Path A (Callback) | Path B (Webhook) |
|---|---|---|
| Method | `verifyPaymentSignature()` (`Validate.php`) | `verifyWebhookSignature()` (`Webhook.php`) |
| Secret | **API Key Secret** | **Webhook Secret** (a *separate* value) |
| Inputs | `razorpay_payment_id` + `razorpay_order_id` + `razorpay_signature` | raw body + `X-Razorpay-Signature` header |

**Gotcha:** the **Webhook Secret is not the API Key Secret.** The merchant configures it in
*both* the Razorpay Dashboard and the Magento admin, and they must match. If it's blank,
`Webhook.php` returns early and does nothing → webhooks silently don't work. This is a
frequent cause of "webhooks aren't firing".

---

## 7. The Callback↔Webhook race condition & the crons

Both paths can fire for the same order, risking **double processing** (double invoice /
double "paid"). Handled by a deliberate delay + idempotency:

- The webhook does **not** finalize immediately. It stores `rzp_webhook_notified_at` on the
  order (a custom column from `Setup/UpgradeSchema.php`).
- `Cron/UpdateOrdersToProcessingV2.php` only picks up orders where
  `rzp_webhook_notified_at < (now - PROCESS_ORDER_WAIT_TIME)` (≈ 5 minutes). This gives
  Path A (callback) time to finish first; if the order is already Processing, the cron skips
  it. There's also a `sleep(1)` on `order.paid` and HTTP 409 handling for concurrency.

The crons are **load-bearing**, not optional:

| Cron | Job | Symptom if it never runs |
|---|---|---|
| `UpdateOrdersToProcessingV2` | Finalize webhook-confirmed orders (after the wait) | Paid orders stuck "pending" |
| `CancelPendingOrders` | Cancel unpaid orders after a timeout (default ~30 min; max age 12h) | Abandoned orders pile up |

Both are config-gated (`isCancelPendingOrderCronEnabled()`, etc.) and require Magento's
OS-level cron to actually be running (`bin/magento cron:install` + a real crontab).

---

## 8. Implementation caveats

- **Amount / paise.** Amounts are sent to Razorpay in **paise** (`toPaise()`), i.e. 1/100 of a
  rupee. Line items, shipping, and discounts must reconcile with the total `amount`.
- **Currency.** Unsupported currencies are rejected in `Order.php`; multi-currency stores are
  an edge case to account for.
- **Zip vs Composer install.** Some code (e.g. `UpdateOrdersToProcessingV2.php`) manually
  `require`s the SDK "in case of zip installation without composer" — the autoloader cannot be
  assumed to have it in every install path.

---

## 9. Local dev environment setup

You develop and debug against a local Magento install with this plugin in it. High-level
steps (run all `bin/magento` commands from the Magento root, not this repo):

1. **Have a running Magento** (e.g. 2.4.x). Confirm the root: it contains `bin/magento`,
   `app/`, `pub/`, `vendor/`, and `composer.json`.
2. **Get the plugin in.** Either:
   - Composer (published version): `composer require razorpay/magento`, or
   - Local code (to test *this* checkout): symlink/copy this repo to
     `app/code/Razorpay/Magento/`.
3. **Register it:**
   ```
   bin/magento module:enable Razorpay_Magento
   bin/magento cron:install
   bin/magento setup:di:compile        # production mode only
   bin/magento setup:upgrade           # runs Setup/UpgradeSchema.php (DB changes)
   bin/magento cache:flush
   bin/magento module:status Razorpay_Magento   # expect "Module is enabled"
   ```
4. **Admin login issues you may hit (dev only):**
   - Admin path is randomized — find it with `bin/magento info:adminuri`.
   - No admin password? Reset: `bin/magento admin:user:create ...` (password needs 7+ chars,
     letters + numbers).
   - **2FA wall** ("configure Two-Factor Authorization"): Magento 2.4 forces 2FA and the
     setup email goes nowhere on a dev box with no mail server. For local dev, disable it:
     `bin/magento module:disable Magento_TwoFactorAuth Magento_AdminAdobeImsTwoFactorAuth`
     then `cache:flush`. **Never do this on a merchant/production system.**
5. **Configure Razorpay:** Admin → Stores → Configuration → Sales → Payment Methods →
   Razorpay. Set Enabled = Yes, enter **test-mode** Key ID/Secret (`rzp_test_...`), Save Config.
6. **Verify end-to-end:** add a product to cart → checkout → Razorpay popup → pay in test mode
   → confirm the order is marked Processing. (Requires valid test-mode keys, which you can
   generate from the Razorpay Dashboard in test mode.)

> Keys, admin URLs, and passwords are environment-specific secrets — keep them out of this
> doc and out of git.

---

## 10. Glossary

- **Paise** — 1/100 of a rupee. Amounts to Razorpay are in paise (₹20 → `2000`).
- **API Key ID / Secret** — authenticate the plugin to a merchant's Razorpay account. Test
  keys start with `rzp_test_`, live keys with `rzp_live_`.
- **Webhook Secret** — a *separate* secret used only to verify webhook signatures. Not the
  API Key Secret.
- **Callback (Path A)** — synchronous, browser-driven payment confirmation.
- **Webhook (Path B)** — asynchronous, server-to-server payment confirmation; the reliable one.
- **Interceptor "Plugin"** — Magento's technique for wrapping an existing method (the `Plugin/`
  folder). Distinct from "plugin" meaning the whole module.
- **Observer** — code that reacts to a Magento event.
- **Preference** — a full class replacement.
- **di.xml** — dependency-injection + override wiring.
- **setup:upgrade** — applies module DB schema/data changes.
- **Credit memo** — Magento's mechanism for issuing a refund.

---

*Keep this doc updated as the plugin evolves. If you learn something non-obvious about how
the plugin behaves, add it to §8 so the next person doesn't rediscover it the hard way.*
