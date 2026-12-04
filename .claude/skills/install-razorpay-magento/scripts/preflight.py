#!/usr/bin/env python3
"""
Pre-flight checks and post-install verification for installing the
Razorpay_Magento plugin into a Magento 2 installation.

This script is READ-ONLY. It never installs, modifies, or deletes anything.
It gathers facts the agent needs to decide whether it is safe to proceed and,
afterwards, whether the install actually succeeded.

Usage:
    python3 preflight.py preflight <magento_root>
    python3 preflight.py verify    <magento_root>

Design notes:
  - Standard library only (no pip installs).
  - Secrets (DB password) are never printed. DB connectivity is tested, but the
    password is only ever passed to php in-memory, never echoed.
  - Exit code is 0 when the report was produced successfully; the PASS/WARN/FAIL
    verdicts are in the output, not the exit code (so the agent can read them).
"""

import json
import os
import re
import subprocess
import sys

# The plugin's composer.json declares: "php": "7.*|^8.1"
#   7.*   -> any PHP 7.x
#   ^8.1  -> >=8.1.0 and <9.0.0
# A PHP version is acceptable if it matches either range.
PHP_CONSTRAINT_DESCRIPTION = "7.* | ^8.1  (PHP 7.x, or 8.1 up to <9.0)"

MODULE_NAME = "Razorpay_Magento"


def run(cmd, cwd=None, timeout=120, input_text=None):
    """Run a command, return (ok, stdout, stderr). Never raises."""
    try:
        p = subprocess.run(
            cmd,
            cwd=cwd,
            capture_output=True,
            text=True,
            timeout=timeout,
            input=input_text,
        )
        return p.returncode == 0, p.stdout.strip(), p.stderr.strip()
    except FileNotFoundError:
        return False, "", f"command not found: {cmd[0]}"
    except subprocess.TimeoutExpired:
        return False, "", f"timed out after {timeout}s: {' '.join(cmd)}"
    except Exception as e:  # noqa: BLE001 - defensive, this is a diagnostic tool
        return False, "", str(e)


def check(results, name, status, detail=""):
    """status is one of PASS / WARN / FAIL / INFO."""
    results.append({"check": name, "status": status, "detail": detail})


# --------------------------------------------------------------------------- #
# Detection helpers
# --------------------------------------------------------------------------- #

def is_magento_root(path):
    needed = [
        os.path.join(path, "bin", "magento"),
        os.path.join(path, "app", "etc", "env.php"),
        os.path.join(path, "composer.json"),
    ]
    return all(os.path.exists(p) for p in needed)


def php_version():
    ok, out, _ = run(["php", "-r", "echo PHP_VERSION;"])
    if not ok or not out:
        return None
    m = re.match(r"(\d+)\.(\d+)\.(\d+)", out)
    if not m:
        return None
    return tuple(int(x) for x in m.groups()), out


def php_version_acceptable(ver_tuple):
    major, minor, _ = ver_tuple
    if major == 7:
        return True
    if major == 8 and minor >= 1:
        return True
    return False


def magento_version(root):
    # Prefer the CLI; fall back to composer.json.
    ok, out, _ = run(["php", "bin/magento", "--version", "--no-ansi"], cwd=root)
    if ok and out:
        return out
    cj = os.path.join(root, "composer.json")
    try:
        with open(cj, encoding="utf-8") as fh:
            data = json.load(fh)
        for key in ("require",):
            req = data.get(key, {})
            for pkg in ("magento/product-community-edition",
                        "magento/product-enterprise-edition"):
                if pkg in req:
                    return f"{pkg} {req[pkg]}"
    except Exception:  # noqa: BLE001
        pass
    return None


def magento_mode(root):
    ok, out, _ = run(["php", "bin/magento", "deploy:mode:show", "--no-ansi"], cwd=root)
    if ok and out:
        # e.g. "Current application mode: developer."
        m = re.search(r"mode:\s*([a-zA-Z]+)", out)
        return m.group(1) if m else out
    return None


def plugin_present(root):
    locations = []
    if os.path.isdir(os.path.join(root, "vendor", "razorpay", "magento")):
        locations.append("vendor/razorpay/magento (composer)")
    if os.path.isdir(os.path.join(root, "app", "code", "Razorpay", "Magento")):
        locations.append("app/code/Razorpay/Magento (manual)")
    return locations


def module_status(root):
    ok, out, err = run(
        ["php", "bin/magento", "module:status", MODULE_NAME, "--no-ansi"],
        cwd=root,
    )
    text = (out + "\n" + err).lower()
    if "is enabled" in text:
        return "enabled"
    if "is disabled" in text:
        return "disabled"
    if "not" in text and "exist" in text:
        return "not-installed"
    return "unknown"


def composer_available():
    ok, out, _ = run(["composer", "--version", "--no-ansi"])
    return (ok, out if ok else "")


def db_connectivity(root):
    """Test DB connection using env.php credentials, via php. Password never printed."""
    php = r'''
$c = include $argv[1];
if (!isset($c["db"]["connection"]["default"])) { echo "NOENV"; exit; }
$d = $c["db"]["connection"]["default"];
$h = $d["host"] ?? "localhost"; $db = $d["dbname"] ?? "";
$u = $d["username"] ?? ""; $p = $d["password"] ?? "";
$port = 3306; if (strpos($h, ":") !== false) { list($h,$port) = explode(":",$h,2); }
$m = @mysqli_connect($h, $u, $p, $db, (int)$port);
if ($m) { echo "OK"; } else { echo "FAIL:" . mysqli_connect_error(); }
'''
    env_php = os.path.join(root, "app", "etc", "env.php")
    ok, out, err = run(["php", "-r", php, env_php], cwd=root)
    if not ok:
        return "ERROR", err or out
    if out.startswith("OK"):
        return "OK", ""
    if out.startswith("NOENV"):
        return "NOENV", "no default db connection in env.php"
    return "FAIL", out.replace("FAIL:", "")


# --------------------------------------------------------------------------- #
# Commands
# --------------------------------------------------------------------------- #

def cmd_preflight(root):
    results = []

    if not is_magento_root(root):
        check(results, "Magento root", "FAIL",
              f"{root} is not a Magento root (missing bin/magento, app/etc/env.php, "
              f"or composer.json). Point to the Magento install directory.")
        return results

    check(results, "Magento root", "PASS", root)

    mver = magento_version(root)
    check(results, "Magento version", "INFO" if mver else "WARN",
          mver or "could not determine")

    mode = magento_mode(root)
    if mode:
        status = "INFO"
        detail = mode
        if mode.lower() == "production":
            detail += " — di:compile IS required; also prefer maintenance mode + DB backup."
        check(results, "Magento mode", status, detail)
    else:
        check(results, "Magento mode", "WARN", "could not determine deploy mode")

    pv = php_version()
    if pv is None:
        check(results, "PHP", "FAIL", "php not found on PATH or version unreadable")
    else:
        ver_tuple, ver_str = pv
        if php_version_acceptable(ver_tuple):
            check(results, "PHP version", "PASS",
                  f"{ver_str} satisfies {PHP_CONSTRAINT_DESCRIPTION}")
        else:
            check(results, "PHP version", "FAIL",
                  f"{ver_str} does NOT satisfy {PHP_CONSTRAINT_DESCRIPTION}. "
                  f"composer require will refuse to install.")

    comp_ok, comp_ver = composer_available()
    check(results, "Composer", "PASS" if comp_ok else "WARN",
          comp_ver if comp_ok else "composer not found — composer install path "
          "unavailable; the manual app/code path can still be used.")

    db_state, db_detail = db_connectivity(root)
    if db_state == "OK":
        check(results, "Database connectivity", "PASS", "connected using env.php credentials")
    elif db_state == "NOENV":
        check(results, "Database connectivity", "WARN", db_detail)
    else:
        check(results, "Database connectivity", "WARN",
              f"could not connect ({db_detail}). setup:upgrade will fail without a DB.")

    present = plugin_present(root)
    if present:
        check(results, "Plugin already present", "WARN",
              "found at: " + "; ".join(present) + " — this may be a re-install/upgrade.")
        check(results, "Module status", "INFO", module_status(root))
    else:
        check(results, "Plugin already present", "PASS", "not yet installed (clean install)")

    return results


def cmd_verify(root):
    results = []
    if not is_magento_root(root):
        check(results, "Magento root", "FAIL", f"{root} is not a Magento root")
        return results

    present = plugin_present(root)
    check(results, "Plugin files present", "PASS" if present else "FAIL",
          "; ".join(present) if present else "no plugin files found in vendor/ or app/code/")

    status = module_status(root)
    check(results, "Module status", "PASS" if status == "enabled" else "FAIL",
          status + (" (expected: enabled)" if status != "enabled" else ""))

    # Is Razorpay registered as a payment method config node?
    ok, out, _ = run(
        ["php", "bin/magento", "config:show", "payment/razorpay/active", "--no-ansi"],
        cwd=root,
    )
    if ok:
        check(results, "Payment method registered", "PASS",
              f"payment/razorpay/active = {out or '(set)'}")
    else:
        check(results, "Payment method registered", "WARN",
              "payment/razorpay config node not readable yet (may need cache flush / keys).")

    return results


def print_report(title, results):
    print(f"\n=== {title} ===")
    width = max((len(r["check"]) for r in results), default=10)
    worst = "PASS"
    order = {"PASS": 0, "INFO": 0, "WARN": 1, "FAIL": 2}
    for r in results:
        print(f"  [{r['status']:<4}] {r['check']:<{width}}  {r['detail']}")
        if order.get(r["status"], 0) > order.get(worst, 0):
            worst = r["status"]
    print("")
    if worst == "FAIL":
        print("VERDICT: BLOCKED — resolve FAIL items before installing.")
    elif worst == "WARN":
        print("VERDICT: PROCEED WITH CAUTION — review WARN items (especially DB / production).")
    else:
        print("VERDICT: READY.")
    print("")


def main():
    if len(sys.argv) != 3 or sys.argv[1] not in ("preflight", "verify"):
        print(__doc__)
        sys.exit(2)
    command, root = sys.argv[1], os.path.abspath(sys.argv[2])
    if command == "preflight":
        print_report("Pre-flight checks", cmd_preflight(root))
    else:
        print_report("Post-install verification", cmd_verify(root))


if __name__ == "__main__":
    main()
