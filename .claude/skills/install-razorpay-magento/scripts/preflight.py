#!/usr/bin/env python3
"""
Pre-flight checks and post-install verification for installing the
Razorpay_Magento plugin into a Magento 2 installation.

This script is READ-ONLY. It never installs, modifies, or deletes anything.
It gathers facts the agent needs to decide whether it is safe to proceed and,
when a prerequisite is missing or incompatible, prints a concrete REMEDIATION
suggestion (a command the agent may run ONLY after the user consents).

Usage:
    python3 preflight.py preflight <magento_root>
    python3 preflight.py verify    <magento_root>

Design notes:
  - Standard library only (no pip installs).
  - Secrets (DB password) are never printed. DB connectivity is tested, but the
    password is only ever read by php from env.php, never echoed or put on a
    command line.
  - Exit code is 0 when the report was produced; the PASS/WARN/FAIL verdicts and
    remediation hints are in the output, not the exit code.
  - The script only SUGGESTS remediations. Installing PHP/Composer modifies the
    system and must be done by the agent only with explicit user consent.
"""

import json
import os
import platform
import re
import shutil
import subprocess
import sys

# The plugin's composer.json declares: "php": "7.*|^8.1"
#   7.*   -> any PHP 7.x
#   ^8.1  -> >=8.1.0 and <9.0.0
PHP_CONSTRAINT_DESCRIPTION = "7.* | ^8.1  (PHP 7.x, or 8.1 up to <9.0)"
# A sensible, widely-available version to recommend installing when PHP is incompatible.
RECOMMENDED_PHP = "8.3"

MODULE_NAME = "Razorpay_Magento"


def run(cmd, cwd=None, timeout=120, input_text=None):
    """Run a command, return (ok, stdout, stderr). Never raises."""
    try:
        p = subprocess.run(
            cmd, cwd=cwd, capture_output=True, text=True,
            timeout=timeout, input=input_text,
        )
        return p.returncode == 0, p.stdout.strip(), p.stderr.strip()
    except FileNotFoundError:
        return False, "", f"command not found: {cmd[0]}"
    except subprocess.TimeoutExpired:
        return False, "", f"timed out after {timeout}s: {' '.join(cmd)}"
    except Exception as e:  # noqa: BLE001 - defensive, this is a diagnostic tool
        return False, "", str(e)


def check(results, name, status, detail="", remediation=""):
    """status is one of PASS / WARN / FAIL / INFO. remediation is an optional
    suggested fix command/instruction (system-modifying -> needs user consent)."""
    results.append({
        "check": name, "status": status,
        "detail": detail, "remediation": remediation,
    })


# --------------------------------------------------------------------------- #
# Platform / package manager detection (for remediation suggestions)
# --------------------------------------------------------------------------- #

def detect_platform():
    sysname = platform.system()  # Darwin, Linux, Windows
    pm = None
    for candidate in ("brew", "apt-get", "dnf", "yum", "zypper", "pacman"):
        if shutil.which(candidate):
            pm = candidate
            break
    return sysname, pm


def php_install_suggestion():
    sysname, pm = detect_platform()
    v = RECOMMENDED_PHP
    if pm == "brew":
        return (f"brew install php@{v} && brew link --overwrite --force php@{v}  "
                f"# then confirm: php -v")
    if pm == "apt-get":
        return (f"sudo apt-get update && sudo apt-get install -y "
                f"php{v}-cli php{v}-mysql php{v}-xml php{v}-mbstring php{v}-curl "
                f"php{v}-gd php{v}-bcmath php{v}-intl php{v}-soap php{v}-zip  "
                f"# then switch the active CLI: sudo update-alternatives --config php")
    if pm in ("dnf", "yum"):
        return (f"sudo {pm} install -y php-cli php-mysqlnd php-xml php-mbstring "
                f"php-gd php-bcmath php-intl php-soap php-json  "
                f"# version depends on the enabled repo/module stream")
    if sysname == "Darwin":
        return f"Install Homebrew, then: brew install php@{v}"
    return (f"Install PHP {v} (or any 7.x / 8.1+ <9.0) and its Magento-required "
            f"extensions using the system package manager.")


def composer_install_suggestion():
    sysname, pm = detect_platform()
    if pm == "brew":
        return "brew install composer"
    if pm == "apt-get":
        return "sudo apt-get install -y composer   # or use the official installer from getcomposer.org"
    if pm in ("dnf", "yum"):
        return f"sudo {pm} install -y composer   # or the official installer from getcomposer.org"
    return ("Install Composer from https://getcomposer.org/download/ "
            "(or skip Composer and use the manual app/code install path).")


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
    """True iff version matches 7.* OR ^8.1 (>=8.1,<9)."""
    major, minor, _ = ver_tuple
    if major == 7:
        return True
    if major == 8 and minor >= 1:
        return True
    return False


def php_required_extensions_missing():
    """Return a list of Magento-required PHP extensions that are not loaded.
    Best-effort; empty list means all present (or php unavailable)."""
    required = ["mysqli", "mbstring", "curl", "xml", "gd", "bcmath", "intl", "soap"]
    ok, out, _ = run(["php", "-m"])
    if not ok:
        return []
    loaded = {line.strip().lower() for line in out.splitlines()}
    return [ext for ext in required if ext.lower() not in loaded]


def magento_version(root):
    ok, out, _ = run(["php", "bin/magento", "--version", "--no-ansi"], cwd=root)
    # Sanity-check: a real version line contains a digit and mentions Magento/CLI.
    if ok and out and re.search(r"\d", out) and re.search(r"magento|cli|version", out, re.I):
        return out
    cj = os.path.join(root, "composer.json")
    try:
        with open(cj, encoding="utf-8") as fh:
            data = json.load(fh)
        req = data.get("require", {})
        for pkg in ("magento/product-community-edition",
                    "magento/product-enterprise-edition"):
            if pkg in req:
                return f"{pkg} {req[pkg]}"
    except Exception:  # noqa: BLE001
        pass
    return None


def magento_major(version_str):
    if not version_str:
        return None
    m = re.search(r"(\d+)\.(\d+)", version_str)
    return int(m.group(1)) if m else None


def magento_mode(root):
    ok, out, _ = run(["php", "bin/magento", "deploy:mode:show", "--no-ansi"], cwd=root)
    if ok and out:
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
        ["php", "bin/magento", "module:status", MODULE_NAME, "--no-ansi"], cwd=root)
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
    return ok, out if ok else ""


def db_connectivity(root):
    """Test DB connection using env.php credentials, via php. Password never printed."""
    php = r'''
if (!function_exists("mysqli_connect")) { echo "NOMYSQLI"; exit; }
mysqli_report(MYSQLI_REPORT_OFF);   // return false instead of throwing (PHP 8.1+ default)
$c = include $argv[1];
if (!isset($c["db"]["connection"]["default"])) { echo "NOENV"; exit; }
$d = $c["db"]["connection"]["default"];
$h = $d["host"] ?? "localhost"; $db = $d["dbname"] ?? "";
$u = $d["username"] ?? ""; $p = $d["password"] ?? "";
$port = 3306; if (strpos($h, ":") !== false) { list($h,$port) = explode(":",$h,2); }
$m = @mysqli_connect($h, $u, $p, $db, (int)$port);
if ($m) { echo "OK"; } else { echo "FAIL:" . trim(str_replace(array("\r","\n")," ", (string)mysqli_connect_error())); }
'''
    env_php = os.path.join(root, "app", "etc", "env.php")
    ok, out, err = run(["php", "-r", php, env_php], cwd=root)
    if not ok:
        return "ERROR", err or out
    if out.startswith("OK"):
        return "OK", ""
    if out.startswith("NOENV"):
        return "NOENV", "no default db connection in env.php"
    if out.startswith("NOMYSQLI"):
        return "NOMYSQLI", "php mysqli extension not loaded"
    return "FAIL", out.replace("FAIL:", "")


# --------------------------------------------------------------------------- #
# Commands
# --------------------------------------------------------------------------- #

def cmd_preflight(root):
    results = []

    # --- Prerequisite gate: is this even a Magento root? ---
    if not is_magento_root(root):
        check(results, "Magento root", "FAIL",
              f"{root} is not a Magento root (missing bin/magento, app/etc/env.php, "
              f"or composer.json). Point to the Magento install directory.")
        return results
    check(results, "Magento root", "PASS", root)

    # --- Magento version (soft check: plugin targets Magento 2.x) ---
    mver = magento_version(root)
    mmaj = magento_major(mver)
    if mver is None:
        check(results, "Magento version", "WARN", "could not determine")
    elif mmaj is not None and mmaj != 2:
        check(results, "Magento version", "FAIL",
              f"{mver} — this plugin targets Magento 2.x. Major version {mmaj} is unsupported.")
    else:
        check(results, "Magento version", "INFO", mver)

    # --- Magento mode ---
    mode = magento_mode(root)
    if mode:
        detail = mode
        if mode.lower() == "production":
            detail += " — di:compile IS required; also prefer maintenance mode + DB backup."
        check(results, "Magento mode", "INFO", detail)
    else:
        check(results, "Magento mode", "WARN", "could not determine deploy mode")

    # --- PHP version (hard dependency) ---
    pv = php_version()
    if pv is None:
        check(results, "PHP", "FAIL", "php not found on PATH or version unreadable",
              remediation=php_install_suggestion())
    else:
        ver_tuple, ver_str = pv
        if php_version_acceptable(ver_tuple):
            check(results, "PHP version", "PASS",
                  f"{ver_str} satisfies {PHP_CONSTRAINT_DESCRIPTION}")
        else:
            check(results, "PHP version", "FAIL",
                  f"{ver_str} does NOT satisfy {PHP_CONSTRAINT_DESCRIPTION}. "
                  f"composer require will refuse to install.",
                  remediation=php_install_suggestion())

        # --- PHP extensions (only meaningful if php exists) ---
        missing = php_required_extensions_missing()
        if missing:
            check(results, "PHP extensions", "WARN",
                  "missing (Magento needs these): " + ", ".join(missing),
                  remediation=php_install_suggestion())
        else:
            check(results, "PHP extensions", "PASS", "required extensions present")

    # --- Composer (needed for the composer install path) ---
    comp_ok, comp_ver = composer_available()
    if comp_ok:
        check(results, "Composer", "PASS", comp_ver)
    else:
        check(results, "Composer", "WARN",
              "composer not found — composer install path unavailable "
              "(the manual app/code path can still be used).",
              remediation=composer_install_suggestion())

    # --- Database connectivity (setup:upgrade needs it) ---
    db_state, db_detail = db_connectivity(root)
    if db_state == "OK":
        check(results, "Database connectivity", "PASS",
              "connected using env.php credentials")
    elif db_state == "NOENV":
        check(results, "Database connectivity", "WARN", db_detail)
    elif db_state == "NOMYSQLI":
        check(results, "Database connectivity", "WARN",
              db_detail, remediation=php_install_suggestion())
    else:
        check(results, "Database connectivity", "FAIL",
              f"could not connect ({db_detail}). setup:upgrade will fail. "
              f"Ensure the DB server is running and env.php credentials are correct.")

    # --- Existing install (idempotency / upgrade detection) ---
    present = plugin_present(root)
    if present:
        check(results, "Plugin already present", "WARN",
              "found at: " + "; ".join(present) + " — treat this run as a re-install/upgrade.")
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

    ok, out, _ = run(
        ["php", "bin/magento", "config:show", "payment/razorpay/active", "--no-ansi"],
        cwd=root)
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
    order = {"PASS": 0, "INFO": 0, "WARN": 1, "FAIL": 2}
    worst = "PASS"
    remediations = []
    for r in results:
        print(f"  [{r['status']:<4}] {r['check']:<{width}}  {r['detail']}")
        if order.get(r["status"], 0) > order.get(worst, 0):
            worst = r["status"]
        if r.get("remediation"):
            remediations.append((r["check"], r["status"], r["remediation"]))

    if remediations:
        print("\n  --- SUGGESTED REMEDIATION (system-modifying; run ONLY with user consent) ---")
        for name, status, fix in remediations:
            print(f"    [{status}] {name}:\n        {fix}")

    print("")
    if worst == "FAIL":
        print("VERDICT: BLOCKED — resolve/ remediate FAIL items before installing.")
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
