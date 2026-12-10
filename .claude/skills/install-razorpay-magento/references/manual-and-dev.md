# Manual steps, dev-only recovery, and install-path details

Load this when a run reaches a manual checkpoint, hits an admin-access wall, uses the
manual `app/code` install path, or needs webhook setup.

---

## 1. Entering API keys (merchant secret — human does this)

The plugin needs the merchant's Razorpay API keys to work. These are entered by the
**human in the Magento admin UI**, never by the agent.

1. Admin → **Stores → Configuration → Sales → Payment Methods → Razorpay**.
2. **Enabled = Yes**.
3. **Key ID** and **Key Secret** — from the Razorpay Dashboard. Use **test mode** keys
   first (`rzp_test_…`); switch to live (`rzp_live_…`) only after a successful test order.
4. **Save Config**, then flush cache if prompted.

The agent must not request, display, store, or transmit these values.

---

## 2. Webhook setup (recommended for reliable order updates)

Order confirmation has two paths: a browser callback and a server-to-server **webhook**.
The webhook is the reliable one (works even if the customer closes the tab). Configure it:

1. In the **Razorpay Dashboard**, add a webhook pointing at the store's Razorpay webhook
   URL and choose a **webhook secret**. (The store's webhook URL is shown in / derived
   from the plugin; `WebhookUrl.php` builds it.)
2. In the **Magento admin** Razorpay config, enable webhooks and enter the **same
   webhook secret**.
3. The webhook secret in both places MUST match, and is **separate from** the API Key
   Secret. If the webhook secret is blank in the admin, the plugin silently ignores
   incoming webhooks.

---

## 3. Dev-only admin recovery (NEVER on production)

These are conveniences for a throwaway local dev box where there is no real data and no
mail server. Do NOT use them on a merchant/production store. Always confirm with the user
that the target is a disposable dev environment first.

### Find the admin URL
The admin path is randomized for security:
```
php bin/magento info:adminuri
```
Combine with the base URL (`php bin/magento config:show web/unsecure/base_url`).

### Reset / create an admin password
Only on dev. Password needs 7+ chars with letters and numbers:
```
php bin/magento admin:user:create \
  --admin-user='admin' --admin-password='<CHOOSE>' \
  --admin-email='<email>' --admin-firstname='admin' --admin-lastname='admin'
```

### The Magento 2.4 Two-Factor Auth wall (dev-only)
Magento 2.4 forces admin 2FA and emails a setup link. On a dev box with no mail server
that link never arrives, blocking login. For **local dev only**, disable the 2FA
modules — this is a security-weakening action and requires explicit user confirmation
that the box is disposable:
```
php bin/magento module:disable Magento_TwoFactorAuth Magento_AdminAdobeImsTwoFactorAuth
php bin/magento cache:flush
```
On older patch levels only `Magento_TwoFactorAuth` exists; drop the second name if it
errors as an unknown module.

> On a real store, do NOT disable 2FA. Configure an authenticator instead
> (`php bin/magento security:tfa:google:set-secret …`) or complete the emailed flow.

---

## 4. Manual / local-code install path (`app/code`)

Used to run a specific local checkout of the plugin (e.g. for development), instead of
the published Composer package.

1. Copy or symlink the plugin source into the Magento install:
   ```
   ln -s /path/to/razorpay-magento <magento_root>/app/code/Razorpay/Magento
   ```
2. Ensure the Razorpay PHP SDK (`razorpay/razorpay`) is available. The Composer path
   pulls it automatically; the manual path does not. Either `composer require
   razorpay/razorpay` in the Magento root, or rely on the plugin's zip-install fallback
   (some files manually `require` the bundled SDK — do not assume the autoloader has it).
3. Continue with `module:enable` → `cron:install` → `setup:di:compile` (prod) →
   `setup:upgrade` → `cache:flush`.

---

## 5. Upgrading an existing install

If pre-flight reports the plugin is already present, this is an upgrade, not a fresh
install:
```
composer update razorpay/magento
php bin/magento setup:upgrade
php bin/magento cache:flush
```
For the zip/manual path, replace the code under `app/code/Razorpay/Magento/` with the new
version, then run `setup:upgrade` + `cache:flush`.
