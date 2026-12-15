#!/usr/bin/env python3
"""
Convenience wrapper: post-install verification.

Equivalent to `python3 preflight.py verify <magento_root>`.

Usage:
    python3 verify.py <magento_root>
    python3 verify.py verify <magento_root>
"""

import os
import runpy
import sys

HERE = os.path.dirname(os.path.abspath(__file__))


def main():
    args = sys.argv[1:]
    # Accept both "verify <root>" and "<root>".
    if args and args[0] == "verify":
        args = args[1:]
    if len(args) != 1:
        print(__doc__)
        sys.exit(2)
    root = args[0]
    sys.argv = [os.path.join(HERE, "preflight.py"), "verify", root]
    runpy.run_path(os.path.join(HERE, "preflight.py"), run_name="__main__")


if __name__ == "__main__":
    main()
