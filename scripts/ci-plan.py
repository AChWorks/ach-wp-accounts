#!/usr/bin/env python3
"""Choose verification from the effective PR merge diff, not just its last commit."""
import argparse
import ast
import gettext
from functools import lru_cache
import io
import json
import os
import re
import sys
import tokenize
from pathlib import Path
import shutil
import struct
import subprocess

# Preserve fixture order (WP-only before WooCommerce, destructive purge last).
CASES = (
    "integration security manual-verification manual-reconnect providers abilities standalone "
    "woocommerce accounts experience native-registration native-machine native-password-alias "
    "checkout purchase frontend directory operations admin lifecycle native-access-recovery "
    "digits-audit digits-scale updater purge"
).split()
WP_ONLY = set(CASES[:CASES.index("woocommerce")])
# Functional browser work has a separate, targeted acceptance scope; it
# must not be confused with a native PHP unit/integration suite.
BROWSER = ("checkout", "directory", "admin", "ux", "fields", "security", "manual")
ADMIN_BROWSER = "admin ux fields manual"
CHECKOUT_BROWSER = "checkout security"
ACCOUNT_BROWSER = "checkout admin ux fields security manual"
ASSET_BROWSER = {
    "accounts.js": "checkout ux fields security manual",
    "accounts.css": "checkout admin ux fields security manual",
    "checkout-block.js": "checkout",
    "admin.js": ADMIN_BROWSER,
    "admin.css": ADMIN_BROWSER,
    "customer-directory.js": "directory",
}
# Explicitly bounded browser adapters and machine-only operations.
# Shared services and unknown runtime modules fall back to all browser
# suites: Settings/verification/diagnostics also feed native authentication,
# admin projections and fixture setup through indirect consumers.
BROWSER_MODULES = {
    "CustomerDirectory": "directory",
    "Admin": ADMIN_BROWSER,
    "AdminView": ADMIN_BROWSER,
    "Appearance": ACCOUNT_BROWSER,
    "AuthPage": ACCOUNT_BROWSER,
    "CheckoutUi": CHECKOUT_BROWSER,
    "CheckoutGate": CHECKOUT_BROWSER,
    "Frontend": ACCOUNT_BROWSER,
    "FormField": ACCOUNT_BROWSER,
    "BrowserApi": ACCOUNT_BROWSER,
    "Abilities": ADMIN_BROWSER,
    "Operations": ADMIN_BROWSER,
    "CLI": "",
    "DigitsSource": "",
    "Migration": "",
    "RegistrationRecovery": "",
    "Updater": "",
}
# Changes to the selection/execution contract must exercise its hosted
# native, browser and staging-package branches, not merely unit tests.
CI_CONTRACT = {
    ".github/workflows/ci.yml", "scripts/ci-plan.py",
    "scripts/ci-php-scope.php",
}
BROWSER_HELPERS = {
    "browser-checkout.cjs": "checkout",
    "browser-directory.cjs": "directory",
    "browser-directory-fixture.php": "directory",
    "browser-admin.cjs": "admin",
    "browser-ux.cjs": "ux",
    "browser-field-states.cjs": "fields",
    "browser-security.cjs": "security",
    "browser-manual.cjs": "manual",
    "browser-field-geometry.cjs": "checkout admin ux fields security",
    "browser-interaction.cjs": "checkout ux",
    "browser-ux-fixture.php": "ux fields",
    "browser-fixture.php": "checkout directory admin ux fields security manual",
    "browser-express.js": "checkout",
    "browser-token.js": "checkout",
}
AUTH = "accounts experience native-registration native-machine native-password-alias standalone checkout purchase frontend native-access-recovery"
OTP = "integration security manual-verification manual-reconnect"
OPERATOR = "abilities operations admin security manual-verification"
# Explicit known consumers. Shared bootstrap/storage/policy/identity and any
# unknown path deliberately fall back to the complete suite.
MODULES = {
    "Abilities": OPERATOR + " digits-audit lifecycle",
    "Admin": OPERATOR,
    "AdminView": "admin security manual-verification",
    "Appearance": "frontend admin security manual-verification",
    "AuthPage": AUTH + " admin",
    "CheckoutGate": AUTH + " lifecycle abilities operations",
    "CheckoutUi": "native-registration checkout purchase frontend",
    "CustomerDirectory": "directory",
    "Diagnostics": OPERATOR + " integration manual-reconnect accounts experience checkout purchase lifecycle native-access-recovery standalone",
    "DigitsSource": "digits-audit digits-scale",
    "FormField": "frontend admin security manual-verification",
    "Frontend": AUTH + " security admin manual-verification",
    "Migration": "digits-audit digits-scale lifecycle native-access-recovery",
    "Operations": OPERATOR,
    "Privacy": "lifecycle native-access-recovery manual-verification purge",
    "Providers": "providers " + OPERATOR + " integration manual-reconnect accounts experience native-registration checkout purchase lifecycle native-access-recovery standalone",
    "RegistrationRecovery": "lifecycle accounts operations abilities",
    "Updater": "updater purge",
}
# These helpers need native browser/optional integrations, not a full PHP
# database suite merely because a fixture source changed.
SPECIAL = {
    "baseline-upgrade", "bridge", "cli", "browser-fixture", "browser-provider",
    "browser-directory-fixture",
    "browser-router", "browser-ux-fixture",
}
LINT_SUFFIXES = {".php", ".js", ".cjs", ".sh", ".py"}


def plan(paths, *, manual=False, metadata_only=(), copy_only=(), removed=()):
    full = compat = package = False
    selected, lint, browser, optional = set(), set(), set(), set()
    full = manual
    package = manual
    for path in paths:
        p = Path(path)
        suffix = p.suffix.lower()
        if path in copy_only:
            continue
        if path == "README.md" or (p.parts[0] == "docs" and p.suffix == ".md") or path in {"achworks.yaml", ".gitignore"}:
            continue
        if suffix in LINT_SUFFIXES:
            lint.add(path)
        if len(p.parts)==2 and p.parts[0] in {"includes","assets","languages"} and suffix!=".po":
            package=True
        if path in CI_CONTRACT or p.parts[:2] == (".github", "workflows"):
            full = compat = package = True
            browser.update(BROWSER)
        elif path == "LICENSE":
            package = True
        elif path == "ach-wp-accounts.php":
            if path in metadata_only:
                selected.add("updater")
                package = True
            else:
                full = compat = package = True
                browser.update(BROWSER)
        elif len(p.parts) == 2 and p.parts[0] == "includes" and suffix == ".php":
            package = True
            browser.update(BROWSER_MODULES.get(p.stem," ".join(BROWSER)).split())
            if p.stem in {"CLI","Migration","DigitsSource","Privacy","Abilities","Settings","Lifecycle"}:
                optional.add("wp-cli")
            if p.stem in {"Abilities","Migration","DigitsSource","Operations","Settings","Diagnostics","RegistrationRecovery"}:
                optional.add("bridge")
            if p.stem in MODULES:
                selected.update(MODULES[p.stem].split())
            else:
                full = compat = True
        elif len(p.parts) == 2 and p.parts[0] == "assets" and suffix in {".css", ".js", ".svg", ".png", ".jpg", ".jpeg", ".webp", ".woff", ".woff2"}:
            package = True
            browser.update(ASSET_BROWSER.get(p.name," ".join(BROWSER)).split())
        elif len(p.parts) == 2 and p.parts[0] == "languages" and suffix == ".po":
            pass  # Source-only catalog, excluded from runtime ZIP.
        elif len(p.parts) == 2 and p.parts[0] == "languages" and suffix in {".mo", ".json", ".php"}:
            package = True
            # Invalid/unclassifiable compiled catalog changes need native
            # translation/rendering checks; proven copy-only changes skip.
            selected.update(["frontend","admin","directory"])
            browser.update(BROWSER)
        elif len(p.parts) == 2 and p.parts[0] == "tests":
            if p.suffix == ".php" and p.stem in CASES:
                if path not in removed:
                    selected.add(p.stem)
                else:
                    full = compat = True
            elif p.stem == "compatibility":
                compat = True
            elif p.stem == "local-challenge-fixture":
                selected.update(OTP.split())
            elif p.stem == "recovery-confirm":
                selected.update(["lifecycle", "native-access-recovery"])
            elif p.name.startswith("browser-"):
                browser.update(BROWSER_HELPERS.get(p.name," ".join(BROWSER)).split())
            elif p.stem in SPECIAL:
                optional.add({"baseline-upgrade":"baseline","cli":"wp-cli","bridge":"bridge"}.get(p.stem,p.stem))
            else:
                full = compat = True
        elif path == "scripts/audit-digits.php":
            selected.add("digits-audit")
        elif path == "scripts/build-release.py":
            selected.add("updater")
            package = True
        elif path == "scripts/test-browser-fixture.sh":
            # All browser modes consume this shared HTTPS/fixture setup.
            browser.update(BROWSER)
        else:
            # Runner, fixture installer/activation, workflow, selector or
            # unclassified new paths: never silently under-test.
            full = compat = True
            if path in {"scripts/test-integration.sh", "tests/install.php", "tests/fixture-activate.php"}:
                browser.update(BROWSER)
    if full:
        compat = True
        selected.update(CASES)
    if removed:
        # If a canonical test is removed without updating its inventory,
        # schedule validation must fail rather than silently pass.
        missing=set(removed)&{f"tests/{case}.php" for case in CASES}
        if missing:
            raise ValueError("Removed canonical cases require inventory reconciliation: "+", ".join(sorted(missing)))
    php_lint = full or any(Path(p).suffix.lower() == ".php" for p in lint)
    other_lint = full or any(Path(p).suffix.lower() != ".php" for p in lint)
    php = bool(selected)
    return {
        "full": full, "cases": [case for case in CASES if case in selected],
        "browser": [case for case in BROWSER if case in browser],
        "optional": sorted(optional),
        "minimum_cases": [case for case in CASES if case in selected and case!="digits-scale"],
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
    paths, metadata_only, copy_only, removed = [], set(), set(), set()
    raw=git("diff", "--raw", "--no-renames", "--abbrev=40", "-z", parents[1], parents[0]).split(b"\0")
    for i in range(0,len(raw)-1,2):
        mode_before,mode_after,sha_before,sha_after,status=raw[i].decode().split()
        path=os.fsdecode(raw[i+1])
        paths.append(path)
        if Path(path).suffix==".mo" and status!="D" and mode_after=="100644":
            catalog(git("cat-file","blob",sha_after))
        if status=="D":
            removed.add(path)
        # Do not classify additions, deletions, renames or mode/symlink
        # transitions as copy-only, even if a displayed name is similar.
        if status!="M" or mode_before.removeprefix(":")!=mode_after or mode_after!="100644":
            continue
        if Path(path).suffix not in {".php",".js",".cjs",".css",".mo",".py"}:
            continue
        old,new=(git("cat-file","blob",sha) for sha in (sha_before,sha_after))
        if path=="ach-wp-accounts.php" and version_header_only(old,new):
            metadata_only.add(path)
        elif copy_change(path,old,new):
            copy_only.add(path)
    return paths,metadata_only,copy_only,removed


def catalog(data):
    # GNUTranslations validates the binary offsets/encoding using stdlib.
    messages=gettext.GNUTranslations(io.BytesIO(data))._catalog
    return messages


def format_contract(value):
    pattern = r"%(?:\d+\$)?[-+0 '#]*\d*(?:\.\d+)?[bcdeEfFgGhHosuxX%]|\{[^{}]*\}"
    fields = re.findall(pattern, value)
    # An unrecognized directive must never disappear from the comparison.
    # Bare percent labels also take the conservative path, not sprintf's
    # runtime error path. Nested or incomplete brace fields are ambiguous.
    if any(c in re.sub(pattern, "", value) for c in "%{}"):
        return None
    return fields


@lru_cache(maxsize=None)
def acceptance_sources(root):
    tests = root / "tests"
    if not tests.is_dir():
        return "", "", ""
    source = "\n".join(path.read_text(encoding="utf-8") for path in tests.iterdir()
                       if path.is_file() and path.suffix in {".php", ".js", ".cjs"})
    # Text comparisons include partial matches and literal regex branches.
    # Inspect their actual text, not arbitrary identifiers/fixture keys.
    comparisons = "\n".join(line.casefold() for line in source.splitlines()
                             if re.search(r"includes\(|str_contains\(|getByText\(|getByRole\(|innerText\(|textContent|assert\.match\(|\.test\(", line))
    return source, source.casefold(), comparisons


def asserted_copy(value):
    if not value:
        return False
    source, folded_source, comparisons = acceptance_sources(Path.cwd())
    variants = (value, json.dumps(value, ensure_ascii=True)[1:-1])
    # Exact literal dependencies; fragments embedded in markup are also
    # covered by the conservative checks below.
    if any(q + v + q in source for v in variants for q in ("'", '"', chr(96))):
        return True
    words = re.findall(r"[^\W_]+", value.casefold())
    # Conservative literal fragments in existing text comparisons, not a
    # general-purpose parser or interpreter of test expressions.
    for a,b in zip(words, words[1:]):
        if re.search(r"(?<!\w)" + re.escape(a) + r"[ \t]+" + re.escape(b) + r"(?!\w)", folded_source):
            return True
    for word in words:
        if any(q + word + q in comparisons for q in ("'", '"', chr(96))):
            return True
        if re.search(r"(?:/|\|)" + re.escape(word) + r"(?:/|\|)", comparisons):
            return True
    return False


def plain_catalog_change(old,new):
    try:
        before,after=catalog(old),catalog(new)
    except (OSError,ValueError,UnicodeError,LookupError,IndexError,struct.error):
        return False
    if before.get("")!=after.get(""):
        return False
    for key in before.keys() | after.keys():
        if before.get(key)==after.get(key):
            continue
        # Plural/context keys are not ordinary display-copy additions.
        if not isinstance(key,str) or not key:
            return False
        a,b=before.get(key),after.get(key)
        if any(not isinstance(v,str) or not v or any(c in v for c in "<>") for v in (a,b) if v is not None):
            return False
        contracts = [format_contract(v) for v in (key, a, b) if v is not None]
        if any(v is None for v in contracts):
            return False
        if a is None or b is None:
            if any(contracts):
                return False
        elif not all(v == contracts[0] for v in contracts[1:]):
            return False
        elif bool(re.search(r"[\u0600-\u06ff]", a)) != bool(re.search(r"[\u0600-\u06ff]", b)):
            # Existing Persian browser assertions require Arabic-script
            # text. Losing or changing this script-presence contract is
            # not an ordinary copy edit.
            return False
        if any(asserted_copy(v) for v in (key, a, b) if v is not None):
            return False
    return True


def line_comments(data,css=False):
    # In the project's current JS/CSS subset no template literal or
    # escaped multiline string can make a standalone comment into data.
    # U+2028/2029 are JavaScript line terminators, not comment contents.
    if b"\x60" in data or b"\xe2\x80\xa8" in data or b"\xe2\x80\xa9" in data or re.search(rb"\\[ \t]*[\r\n]",data):
        return None
    block=rb"(?m)^([ \t]*/\*)([^\r\n]*?)(\*/[ \t]*)(?=\r?$)"
    directive=rb"@|sourceMappingURL|sourceURL|eslint|istanbul|prettier|webpack|ts-ignore|/\*|\*/"
    def replace_block(match):
        if re.search(directive,match[2],re.I):
            return match[0]
        # Preserve delimiters and position: deleting a closing delimiter
        # inside another multiline comment could expose or hide code.
        return match[1]+b"comment"+match[3]
    result=re.sub(block,replace_block,data)
    if not css:
        def replace_line(match):
            if re.search(directive,match[1],re.I):
                return match[0]
            return b""
        result=re.sub(rb"(?m)^[ \t]*//([^\r\n]*)(?:\r?\n|$)",replace_line,result)
    return result


def copy_change(path,old,new):
    suffix=Path(path).suffix
    if suffix==".php":
        # Restrict skip to native lexer-supported source; if PHP is absent
        # or the parser rejects a file, use normal functional validation.
        php=shutil.which("php")
        if not php:
            return False
        try:
            payload=json.dumps({"path":path,"before":old.decode(),"after":new.decode()})
            result=subprocess.run([php,str(Path(__file__).with_name("ci-php-scope.php"))],input=payload,text=True,capture_output=True,check=True)
            decision = json.loads(result.stdout)
            return decision["copy"] and not any(asserted_copy(v) for v in decision["labels"])
        except (UnicodeError,ValueError,KeyError,subprocess.CalledProcessError):
            return False
    if suffix in {".js",".cjs",".css"}:
        a,b=line_comments(old,css=suffix==".css"),line_comments(new,css=suffix==".css")
        return a is not None and a==b
    if suffix==".mo":
        return plain_catalog_change(old,new)
    if suffix==".py":
        try:
            def directives(source):
                return [t.string for t in tokenize.tokenize(io.BytesIO(source).readline)
                        if t.type==tokenize.COMMENT and re.search(r"^#!|coding[:=]|type:|noqa|pragma:|fmt:|pylint:|ruff:",t.string)]
            return directives(old)==directives(new) and ast.dump(ast.parse(old,type_comments=True))==ast.dump(ast.parse(new,type_comments=True))
        except (SyntaxError,UnicodeError,tokenize.TokenError):
            return False
    return False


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
        suffix = path.suffix.lower()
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
    parser.add_argument("--browser-schedule", action="store_true")
    args = parser.parse_args()
    if args.lint:
        lint_files(json.loads(os.environ["CI_PLAN"]), args.lint)
        return
    if args.browser_schedule:
        requested=os.environ.get("ACH_BROWSER_SUITE","all").split()
        if not requested or set(requested)=={"all"}:
            requested=BROWSER
        if set(requested)-set(BROWSER):
            parser.error("Unknown browser suite: "+", ".join(sorted(set(requested)-set(BROWSER))))
        print("\n".join(case for case in BROWSER if case in requested))
        return
    if args.schedule:
        requested = os.environ.get("ACH_TEST_CASES", "").split()
        for name, mode in schedule(requested, cli=bool(os.environ.get("WP_CLI_PHAR")),
                                   bridge=bool(os.environ.get("BRIDGE_ARCHIVE") or os.environ.get("ADAPTER_ARCHIVE"))):
            print(f"{name}:{mode}")
        return
    paths, metadata, copy, removed = ([], set(), set(), set()) if args.manual else effective_paths()
    # Check the selection contract only when its inputs/fixture inventory
    # change, or when a developer explicitly requests complete validation.
    if args.manual or any(
        p not in copy and (p.startswith(("tests/", ".github/workflows/"))
                           or p in CI_CONTRACT | {"scripts/test-integration.sh", "scripts/test-browser-fixture.sh"})
        for p in paths
    ):
        subprocess.run([sys.executable, "tests/ci-plan.py"], check=True)
    selection = plan(paths, manual=args.manual, metadata_only=metadata, copy_only=copy, removed=removed)
    print("Copy-only paths: " + json.dumps(sorted(copy)))
    print(json.dumps(selection, indent=2))
    if "GITHUB_OUTPUT" in os.environ:
        with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as out:
            print("plan=" + json.dumps(selection, separators=(",", ":")), file=out)
            for key in ("php", "compat", "package", "php_lint", "other_lint", "full"):
                print(f"{key}={str(selection[key]).lower()}", file=out)
            print("cases=" + " ".join(selection["cases"]), file=out)
            print("browser=" + " ".join(selection["browser"]), file=out)
            print("minimum_cases=" + " ".join(selection["minimum_cases"]), file=out)


if __name__ == "__main__":
    main()
