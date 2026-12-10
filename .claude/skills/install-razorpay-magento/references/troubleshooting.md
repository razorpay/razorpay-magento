# Install-time troubleshooting

Common failures during installation and how to resolve them. Load when a Phase 2 command
fails or verification does not pass.

| Symptom | Likely cause | Fix |
|---|---|---|
| `composer require` fails with a PHP version / platform requirement error | Server PHP is outside `7.*` or `^8.1` | Install a compatible PHP, or use a PHP version that satisfies the constraint. This is the pre-flight PHP FAIL. |
| `composer require` cannot find the package or times out | No network / Packagist unreachable / auth required | Check connectivity and Composer auth. As a fallback, use the manual `app/code` install path. |
| `module:enable` says "Unknown module" | Code not placed where Magento looks, or `registration.php` missing | For composer path, confirm `vendor/razorpay/magento` exists; for manual path, confirm `app/code/Razorpay/Magento/registration.php` exists. |
| `setup:di:compile` fails | Stale generated code, or developer-mode quirk | Clear `generated/` (`rm -rf generated/code` — confirm first) and retry. In developer mode this step can be skipped. |
| `setup:upgrade` fails to connect to the database | DB down or wrong credentials in `app/etc/env.php` | Fix DB / credentials. Pre-flight flags this as a DB-connectivity warning. |
| `setup:upgrade` errors mid-way on production | No backup / risky on live data | Restore from backup, enable maintenance mode, retry. Never run on production without a backup. |
| After install, Razorpay not visible in admin payment methods | Cache not flushed | `php bin/magento cache:flush`; if still missing, clear cache from admin System → Cache Management. |
| Admin shows "One or more Cache Types are invalidated" banner | Normal after config save | `php bin/magento cache:flush`. |
| `module:status` shows disabled after enable | Enable step did not persist / config cache | Re-run `module:enable Razorpay_Magento` then `cache:flush`. |
| Verification: `payment/razorpay` config node not readable | Keys not yet entered / cache | Expected before Phase 4. Enter keys in admin, save, flush cache, re-verify. |
| "Column not found ... rzp_webhook_notified_at" (later, at runtime) | `setup:upgrade` did not run / schema not applied | Run `php bin/magento setup:upgrade`. |

## General rules

- If a command fails, capture and report the actual error output. Do not continue the
  sequence as if it succeeded.
- Re-run `scripts/preflight.py preflight <root>` to re-assess state after fixing a
  blocker, before resuming Phase 2.
- When in doubt about whether the target is production, stop and ask the user.
