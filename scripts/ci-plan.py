#!/usr/bin/env python3
"""Choose verification from the effective PR merge diff, not just its last commit."""
import argparse
import ast
import json
import os
import re
import sys
from pathlib import Path
import subprocess

# Preserve fixture order (WP-only before WooCommerce, destructive purge last).
CASES = (
    "integration security manual-verification manual-reconnect providers abilities standalone "
    "woocommerce accounts experience native-registration native-machine native-password-alias "
    "checkout purchase frontend directory operations admin lifecycle native-access-recovery "
    "digits-audit digits-scale updater purge"
).split()
WP_ONLY = set(CASES[:CASES.index("woocommerce")])
AUTH = "accounts experience native-registration native-machine native-password-alias standalone checkout purchase frontend native-access-recovery"
OTP = "integration security manual-verification manual-reconnect"
OPERATOR = "abilities operations admin security manual-verification"
# Explicit known consumers. Shared bootstrap/storage/policy/identity and any
# unknown path deliberately fall back to the complete suite.
MODULES = {
    "Abilities": OPERATOR,
    "Admin": OPERATOR,
    "AdminView": "admin security manual-verification",
    "Appearance": "frontend admin security manual-verification",
    "AuthPage": AUTH,
    "CheckoutGate": AUTH + " lifecycle",
    "CheckoutUi": "native-registration checkout purchase frontend",
    "CustomerDirectory": "directory",
    "Diagnostics": OPERATOR,
    "DigitsSource": "digits-audit digits-scale lifecycle native-access-recovery manual-verification",
    "FormField": "frontend admin security manual-verification",
    "Frontend": AUTH + " security",
    "Migration": "digits-audit digits-scale lifecycle native-access-recovery manual-verification",
    "Operations": OPERATOR,
    "Privacy": "lifecycle native-access-recovery manual-verification purge",
    "Providers": "providers " + OPERATOR + " accounts",
    "RegistrationRecovery": "lifecycle accounts operations abilities",
    "Updater": "updater",
}
# These helpers need native browser/optional integrations, not a full PHP
# database suite merely because a fixture source changed.
SPECIAL = {
    "baseline-upgrade", "bridge", "cli", "browser-fixture", "browser-provider",
    "browser-router", "browser-ux-fixture",
}
LINT_SUFFIXES = {".php", ".js", ".cjs", ".sh", ".py"}


def plan(paths, *, manual=False, metadata_only=()):
    full = compat = package = False
    selected, lint = set(), set()
    full = manual
    for path in paths:
        p = Path(path)
        if path == "README.md" or (p.parts[0] == "docs" and p.suffix == ".md") or path in {"achworks.yaml", ".gitignore"}:
            continue
        if p.suffix in LINT_SUFFIXES:
            lint.add(path)
        if path == "LICENSE":
            package = True
        elif path == "ach-wp-accounts.php":
            if path in metadata_only:
                selected.add("updater")
                package = True
            else:
                full = compat = package = True
        elif len(p.parts) == 2 and p.parts[0] == "includes" and p.suffix == ".php":
            package = True
            if p.stem in MODULES:
                selected.update(MODULES[p.stem].split())
            else:
                full = compat = True
        elif len(p.parts) == 2 and p.parts[0] == "assets" and p.suffix in {".css", ".js", ".svg", ".png", ".jpg", ".jpeg", ".webp", ".woff", ".woff2"}:
            package = True
        elif len(p.parts) == 2 and p.parts[0] == "languages" and p.suffix == ".po":
            pass  # Source-only catalog, excluded from runtime ZIP.
        elif len(p.parts) == 2 and p.parts[0] == "languages" and p.suffix in {".mo", ".json"}:
            package = True
        elif len(p.parts) == 2 and p.parts[0] == "tests":
            if p.suffix == ".php" and p.stem in CASES:
                selected.add(p.stem)
            elif p.stem == "compatibility":
                compat = True
            elif p.stem == "local-challenge-fixture":
                selected.update(OTP.split())
            elif p.stem == "recovery-confirm":
                selected.update(["lifecycle", "native-access-recovery"])
            elif p.stem in SPECIAL or p.name.startswith("browser-"):
                pass
            else:
                full = compat = True
        elif path == "scripts/audit-digits.php":
            selected.add("digits-audit")
        elif path == "scripts/build-release.py":
            selected.add("updater")
            package = True
        elif path == "scripts/test-browser-fixture.sh":
            pass
        else:
            # Runner, fixture installer/activation, workflow, selector or
            # unclassified new paths: never silently under-test.
            full = compat = True
    if full:
        compat = package = True
    php_lint = full or any(Path(p).suffix == ".php" for p in lint)
    other_lint = full or any(Path(p).suffix != ".php" for p in lint)
    php = full or bool(selected)
    return {
        "full": full, "cases": [case for case in CASES if case in selected],
        "php": php, "compat": compat, "package": package, "lint": sorted(lint),
        "php_lint": php_lint, "other_lint": other_lint,
    }


def git(*args):
    return subprocess.check_output(["git", *args])


def effective_paths():
    # Actions checks out the PR merge commit. First-parent diff includes
    # additions, deletions and both sides of renames without API pagination.
    parents = git("rev-list", "--parents", "-n", "1", "HEAD").decode().split()
    if len(parents) != 3:
        raise RuntimeError("Expected a pull-request merge commit")
    paths = [os.fsdecode(p) for p in git("diff", "--no-renames", "--name-only", "-z", parents[1], parents[0]).split(b"\0") if p]
    metadata_only = set()
    entry = "ach-wp-accounts.php"
    if entry in paths:
        try:
            old, new = (git("show", f"{commit}:{entry}") for commit in (parents[1], parents[0]))
        except subprocess.CalledProcessError:
            pass  # Added/deleted or unreadable entry needs full verification.
        else:
            if version_header_only(old, new):
                metadata_only.add(entry)
    return paths, metadata_only


def version_header_only(old, new):
    """Recognize an exact stable/dev version-header edit, not other PHP changes."""
    pattern = rb"(?m)^( \* Version: )([0-9]+\.[0-9]+\.[0-9]+(?:-dev)?)(\r?)$"

    def normalize(data):
        end = data.find(b"*/")
        if not data.startswith(b"<?php") or end < 0:
            return None
        header = data[:end]
        if len(re.findall(pattern, header)) != 1:
            return None
        return re.sub(pattern, rb"\g<1>VERSION\g<3>", header) + data[end:]

    before, after = normalize(old), normalize(new)
    return old != new and before is not None and before == after


def schedule(requested, *, cli=False, bridge=False):
    """One authoritative sequence for full and focused native fixtures."""
    if requested:
        unknown = set(requested) - set(CASES) - {"cli"}
        if unknown or ("cli" in requested and not cli):
            raise ValueError(f"Unknown/special-mode case or missing WP_CLI_PHAR: {sorted(unknown or {'cli'})}")
        selected = set(requested)
        if "cli" in selected:
            # The native CLI integration consumes these reviewed migration
            # fixtures; do not rerun unrelated auth or checkout programs.
            selected.update({"lifecycle", "digits-audit"})
    else:
        selected = set(CASES)
        if cli:
            selected.add("cli")
        if bridge:
            selected.add("bridge")
    order = list(CASES)
    order[order.index("digits-scale"):order.index("digits-scale")] = ["cli", "bridge"]
    return [(name, "wp" if name in WP_ONLY else "wc") for name in order if name in selected]


def lint_files(selection, kind):
    files = ([os.fsdecode(p) for p in git("ls-files", "-z").split(b"\0") if p]
             if selection["full"] else selection["lint"])
    for file in files:
        path = Path(file)
        if not path.is_file():
            continue  # Deleted paths still influence the plan.
        suffix = path.suffix
        if kind == "php" and suffix == ".php":
            subprocess.run(["php", "-l", file], check=True)
        elif kind == "other":
            if suffix in {".js", ".cjs"}:
                subprocess.run(["node", "--check", file], check=True)
            elif suffix == ".sh":
                subprocess.run(["bash", "-n", file], check=True)
            elif suffix == ".py":
                ast.parse(path.read_text(encoding="utf-8"), filename=file)


def main():
    os.chdir(Path(__file__).resolve().parents[1])
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manual", action="store_true")
    parser.add_argument("--lint", choices=["php", "other"])
    parser.add_argument("--schedule", action="store_true")
    args = parser.parse_args()
    if args.lint:
        lint_files(json.loads(os.environ["CI_PLAN"]), args.lint)
        return
    if args.schedule:
        requested = os.environ.get("ACH_TEST_CASES", "").split()
        for name, mode in schedule(requested, cli=bool(os.environ.get("WP_CLI_PHAR")),
                                   bridge=bool(os.environ.get("BRIDGE_ARCHIVE") or os.environ.get("ADAPTER_ARCHIVE"))):
            print(f"{name}:{mode}")
        return
    paths, metadata = ([], set()) if args.manual else effective_paths()
    # Check the selection contract only when its inputs/fixture inventory
    # change, or when a developer explicitly requests complete validation.
    if args.manual or any(p.startswith("tests/") or p in {
        "scripts/ci-plan.py", "scripts/test-integration.sh", ".github/workflows/ci.yml"
    } for p in paths):
        subprocess.run([sys.executable, "tests/ci-plan.py"], check=True)
    selection = plan(paths, manual=args.manual, metadata_only=metadata)
    print(json.dumps(selection, indent=2))
    if "GITHUB_OUTPUT" in os.environ:
        with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as out:
            print("plan=" + json.dumps(selection, separators=(",", ":")), file=out)
            for key in ("php", "compat", "package", "php_lint", "other_lint", "full"):
                print(f"{key}={str(selection[key]).lower()}", file=out)
            print("cases=" + " ".join(selection["cases"]), file=out)


if __name__ == "__main__":
    main()
