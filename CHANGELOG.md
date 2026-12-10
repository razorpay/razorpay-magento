
# Change Log


## [4.3.0] - 2026-11-26

### Security
- Every route that accepts an order id now proves that the caller owns the order, through the checkout session, the customer token, the masked cart id or a signed callback token (`MAGM-R01`, `MAGM-R02`, `MAGM-B01`, `MAGM-B02`, `MAGM-B03`).
- `placeRazorpayOrder` and `resetCart` now require a customer token or `masked_cart_id`, refuse an order that is not in state `new` and payment method Razorpay, and `placeRazorpayOrder` reuses the Razorpay order already linked to the Magento order instead of replacing it.
- The callback verifies the caller owns the order; its failure branch uses the session's last order and ignores the request id.
- Every path that marks an order paid now checks that the payment belongs to the order's Razorpay order, is authorized or captured and not refunded, and that the Razorpay order amount matches the Magento grand total (`MAGM-R02`, `MAGM-B27`).
- `Validate` verifies the signature against the order's own Razorpay order instead of a leftover session value.
- An order can only be paid through the store it was placed on (`MAGM-R10`).
- The callback token and the masked cart id are no longer written to the log, and the cancel cron no longer cancels invoiced or paid orders.
- The storefront order controller no longer derives its webhook URL from the request Host header. It now builds the URL from the configured `web/unsecure/base_url` / `web/secure/base_url` only, and skips its self-heal registration entirely when the base URL still uses the `{{base_url}}` placeholder — so an anonymous request can no longer trigger a webhook re-point to an attacker-controlled host. The admin config-save observer remains the authoritative registration path (`ISS-3985262`).
- A JSON request body that is valid but not an object/array (`"foo"`, `null`, a bare number) no longer causes an unhandled `TypeError` / HTTP 500 in the `Validate` and `Webhook` controllers; such bodies are now rejected as a malformed request (`ISS-3985262`).

### Changed
- `placeRazorpayOrder` returns `callback_token`, and the `RazorpayOrder` GraphQL type exposes it.
- **Breaking — headless / GraphQL storefronts must be updated to this plugin version.** The GraphQL schema and order flow changed in 4.3.0, so a frontend built against an older plugin version will not work with 4.3.0 or later until it is updated:
  - `placeRazorpayOrder` and `resetCart` now require `masked_cart_id` (guest) or a customer token. Requests that send only `order_id` get a `graphql-authorization` error.
  - The response `callback_token` must be appended to the hosted checkout `callback_url` as `&token=<callback_token>`.
  - The `RazorpayOrder` type gained `callback_token`, so regenerate GraphQL client types.
  - After upgrading, re-run `bin/magento setup:upgrade` and `bin/magento setup:di:compile`.
  - See the "Working with GraphQL" section of the README for the updated mutations.

## [4.2.5] - 2026-11-05

### Added
- [Added support for sending bundle child products as individual Razorpay line items for SKU-based bank offer evaluation.](https://github.com/razorpay/razorpay-magento/pull/553)

## [4.2.4] - 2026-08-12

### Fixed
- [Fixed order creation failing with "sku: the length must be no more than 128" for products with long SKUs, by truncating `sku` to 128 characters before sending to Razorpay.](https://github.com/razorpay/razorpay-magento/pull/549)

## [4.2.3] - 2026-08-06

### Added
- [Added PHP 8.5 support.](https://github.com/razorpay/razorpay-magento/pull/547)

### Changed
- Added a stale PR cleanup workflow via centralized pr-manager.

## [4.2.2] - 2026-05-28

### Added
- [Added device fingerprinting and Shield data-parameter sharing for fraud detection (Magento).](https://github.com/razorpay/razorpay-magento/pull/536)

### Fixed
- Fixed handling of `X-Forwarded-For` header to correctly take only the first (client) IP when multiple proxy IPs are present.

## [4.2.1] - 2026-01-16
- Fixed custom order status update

## [4.2.0] - 2025-12-20
- [Removed unused `genesis.yml` workflow file.](https://github.com/razorpay/razorpay-magento/pull/531)
- Enhance webhook handling by adding filter rzp_order_id

## [4.1.9] - 2025-07-16
- Added Magento plugin instrumentation.

## [4.1.8] - 2025-02-12
- [Implemented `CsrfAwareActionInterface` for the Webhook controller.](https://github.com/razorpay/razorpay-magento/pull/516)

## [4.1.7] - 2024-12-16
- [Added a setting for the age of orders to be picked up by the `CancelPendingOrder` cron.](https://github.com/razorpay/razorpay-magento/pull/507)
- [Fixed a bug in the Magento callback flow.](https://github.com/razorpay/razorpay-magento/pull/510)
- [Updated README.](https://github.com/razorpay/razorpay-magento/pull/496)

## [4.1.6] - 2024-06-06
- [Fixed a bug in the table setup notification.](https://github.com/razorpay/razorpay-magento/pull/494)
- [Fixed a bug in fetching order webhook data.](https://github.com/razorpay/razorpay-magento/pull/489)
- Removed the semgrep workflow.

## [4.1.5] - 2024-04-30
- [Fixed a bug in the cancel-pending-orders cron.](https://github.com/razorpay/razorpay-magento/pull/484)

## [4.1.4] - 2024-04-02
- Fixed, database upgrade from version 3.x.
- Fixed, FPX orders not getting updated.

## [4.1.3] - 2024-02-15
- Fixed, new Razorpay order creation bug.
- Added debug mode for additional logging.
- Added notification message for incorrect Razorpay table setup.
- Fixed, paid orders cancelled by cron bug.

## [4.1.2] - 2023-11-30
- [Added order notes.](https://github.com/razorpay/razorpay-magento/pull/465)

## [4.1.1] - 2023-11-16
- [Blocked unsupported currencies: KWD, OMR, BHD.](https://github.com/razorpay/razorpay-magento/pull/461)
- [Added an FAQ section to the README.](https://github.com/razorpay/razorpay-magento/pull/460)

## [4.1.0] - 2023-09-28
- [Reduced DB latency in order/webhook processing.](https://github.com/razorpay/razorpay-magento/pull/455)
- Added a delay before processing `order.paid` webhooks to reduce race conditions with the normal checkout flow.

## [4.0.5] - 2023-07-25
- Logger fix for refund online.
- Added referer url in hosted checkout options.
- Fixed usage of increment_id to entity_id in Reset Cart graphql.

## [4.0.4] - 2023-05-15
- Added a GraphQL mutation and resolver for Reset Cart.
- Added `referrer` URL support to both the normal and GraphQL order-creation flows.

## [4.0.3-beta] - 2023-05-09
- Issues resolved: Order email fix for Webhook Controller, Update Order Cronjob and GraphQL SetRzpPaymentDetailsForOrder.
- Cancel Reset Cart Order Cron: Orders which are reseted by closing payment popup window at checkout page have new state and canceled status, this cron will move these orders to canceled state to release inventory.

## [4.0.3] - 2023-02-27
- Order email fix for Webhook Controller, Update Order Cronjob and GraphQL SetRzpPaymentDetailsForOrder.
- Cancel Reset Cart Order Cron: Orders which are reseted by closing payment popup window at checkout page have new state and canceled status, this cron will move these orders to canceled state to release inventory.

## [4.0.2] - 2022-12-12
- Removed SecureHtmlRenderer to support Magento 2.3.x
- Fixed path for Razorpay SDK directory at class TrackPluginInstrumentation

## [4.0.1] - 2022-11-11
- [Restricted supported PHP versions to 7.* and up to 8.1.](https://github.com/razorpay/razorpay-magento/pull/387)
- Added an easy signup link to the plugin settings page.
- Added plugin usage/segmentation instrumentation (datalake events on refund, plugin upgrade, and config save), while excluding `key_id`/`key_secret` from event data.
- Updated the Lumberjack logging URL and added hostname whitelisting.

## [4.0.0] - 2022-09-19
**This module can be used to place order before payment in Magento, in new state and pending status.**

### Changed
- [Now a notification will be displayed whenever a new version update is released.](https://github.com/razorpay/razorpay-magento/pull/380)
- [Instructions have been updated to set up cron with Magento.](https://github.com/razorpay/razorpay-magento/pull/376)

### Fixed
- [Order status mismatch on Magento and Razorpay dashboard is resolved. Correct order status will reflect on both the dashboards.](https://github.com/razorpay/razorpay-magento/pull/222)
- [Webhook secret will not be removed from core config data on version upgrade. Configuration of webhook will remain same.](https://github.com/razorpay/razorpay-magento/pull/377)

## [3.7.3] - 2021-01-07

### Changed
- [Added, support for subscription webhook events](https://github.com/razorpay/razorpay-magento/pull/300).
### Fixed
- [Fixed issue, Webhook gets disabled in case of mutistore site](https://github.com/razorpay/razorpay-magento/pull/301).
- [Fixed issue, Verify the active quote, before placing order in callback](https://github.com/razorpay/razorpay-magento/pull/299).

## [3.7.2] - 2021-12-06

### Changed
### Fixed
- [Fixed issue, related with new RZP order ID generation for same quote and cart amount](https://github.com/razorpay/razorpay-magento/pull/292).
- [Added, Change order status to `Payment Review` in case of amount mismatch (By using setting configs)](https://github.com/razorpay/razorpay-magento/pull/296).

## [3.7.1] - 2021-10-20

### Changed
### Fixed
- [Fixed issue, related with quote ID missing in the callback url](https://github.com/razorpay/razorpay-magento/pull/288).
- [Added webhook order cron under `razorpay` group](https://github.com/razorpay/razorpay-magento/pull/289).

## [3.7.0] - 2021-10-07

### Changed
### Fixed
- [Added Cron, to create missing webhook orders](https://github.com/razorpay/razorpay-magento/pull/284).
- [Added `payment.authorize` webhook event](https://github.com/razorpay/razorpay-magento/pull/284).

## [3.6.4] - 2021-09-20

### Changed
### Fixed
- [Fixed to validate order amount in webhook)](https://github.com/razorpay/razorpay-magento/pull/275).
- [Fixed paymentId validation](https://github.com/razorpay/razorpay-magento/pull/276).
- [Added refund through invoice credit memo](https://github.com/razorpay/razorpay-magento/pull/272).

## [3.6.3] - 2021-07-12

### Changed
### Fixed
- [Fixed to avoid api calls in observer (In case order gets updated again by other modules)](https://github.com/razorpay/razorpay-magento/pull/269).
- [Added latest release upgrade notification](https://github.com/razorpay/razorpay-magento/pull/264).
- [Additional Config support for magento GraphQL](https://github.com/razorpay/razorpay-magento/pull/268).

## [3.6.2] - 2021-06-23

### Changed
### Fixed
- [Fixed webhook localhost url validation](https://github.com/razorpay/razorpay-magento/pull/257).

 Fixed webhook localhost url validation.

## [3.6.1] - 2021-06-17

### Changed
### Fixed
- [Signature issue, billing address validation](https://github.com/razorpay/razorpay-magento/pull/254).

 Fixed webhook signature mismatch issue and added validation for shipping/billing address and shipping method for quote, before creating RZP order.

## [3.6.0] - 2021-06-11

### Added

- [GraphQL Support](https://github.com/razorpay/razorpay-magento/pull/240).

 Razorpay GraphQL Support added in this release. Please follow the readme file for instructions of uses. 

### Changed
### Fixed

## [3.5.3] - 2021-06-03

### Added

- [Actual amount paid in order comments section ( In case of Offer/Fee applied on RZP dashboard.)](https://github.com/razorpay/razorpay-magento/pull/249).

### Changed

Added label for front-end to fix radio button selection issue.

### Fixed

- [Webhook signature mismatch](https://github.com/razorpay/razorpay-magento/pull/251).
