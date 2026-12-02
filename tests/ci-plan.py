"""Small change-selection contract tests (no WordPress, database or network)."""
import importlib.util
from pathlib import Path
import unittest
import sys

sys.dont_write_bytecode = True

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("ci_plan", ROOT / "scripts/ci-plan.py")
ci = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ci)


class Scope(unittest.TestCase):
    def test_documentation_and_source_catalog(self):
        for files in [["README.md"], ["docs/OPERATIONS.md", "docs/PROJECT-SPEC.md"], ["languages/ach-wp-accounts-fa_IR.po"], ["achworks.yaml"]]:
            result = ci.plan(files)
            self.assertFalse(any(result[key] for key in ("full", "php", "php_lint", "other_lint", "compat", "package")), files)

    def test_runtime_asset_and_translation(self):
        result = ci.plan(["assets/accounts.js", "assets/accounts.css", "languages/ach-wp-accounts-fa_IR.mo"])
        self.assertTrue(result["package"])
        self.assertTrue(result["other_lint"])
        self.assertFalse(result["php"])
        self.assertFalse(result["compat"])
        self.assertFalse(result["php_lint"])

    def test_narrow_scope_and_mixed_paths(self):
        result = ci.plan(["includes/CustomerDirectory.php", "README.md", "tests/directory.php"])
        self.assertEqual(result["cases"], ["directory"])
        self.assertTrue(result["package"])
        self.assertFalse(result["compat"])
        result = ci.plan(["includes/Updater.php", "tests/digits-scale.php", "assets/admin.js"])
        self.assertEqual(result["cases"], ["digits-scale", "updater"])
        self.assertTrue(result["other_lint"])

    def test_shared_unknown_and_infrastructure_changes(self):
        for path in ("includes/Schema.php", "includes/Unknown.php", "scripts/test-integration.sh", "tests/fixture-activate.php", ".github/workflows/ci.yml", "unknown.txt"):
            result = ci.plan([path])
            self.assertTrue(all(result[key] for key in ("full", "php", "compat", "package")), path)

    def test_compatibility_and_child_fixture(self):
        result = ci.plan(["tests/compatibility.php"])
        self.assertFalse(result["php"])
        self.assertTrue(result["compat"])
        self.assertEqual(ci.plan(["tests/recovery-confirm.php"])["cases"], ["lifecycle", "native-access-recovery"])

    def test_version_metadata_only(self):
        old = b"<?php\n/**\n * Version: 0.5.0\n * Requires PHP: 8.1\n */\necho 1;"
        new = old.replace(b"0.5.0", b"0.6.0")
        self.assertTrue(ci.version_header_only(old, new))
        self.assertFalse(ci.version_header_only(old, new.replace(b"8.1", b"8.2")))
        self.assertFalse(ci.version_header_only(old, new.replace(b"echo 1", b"echo 2")))
        result = ci.plan(["ach-wp-accounts.php"], metadata_only={"ach-wp-accounts.php"})
        self.assertEqual(result["cases"], ["updater"])
        self.assertFalse(result["compat"])
        self.assertTrue(ci.plan(["ach-wp-accounts.php"])["full"])

    def test_browser_and_optional_contracts(self):
        result = ci.plan(["tests/browser-checkout.cjs", "scripts/test-browser-fixture.sh", "tests/browser-fixture.php"])
        self.assertTrue(result["other_lint"] and result["php_lint"])
        self.assertFalse(result["php"])
        self.assertFalse(result["package"])

    def test_schedule_and_inventory(self):
        all_cases = [name for name, _ in ci.schedule([])]
        self.assertEqual(all_cases, ci.CASES)
        self.assertEqual(ci.schedule(["directory", "providers", "directory"]), [("providers", "wp"), ("directory", "wc")])
        self.assertEqual(ci.schedule(["purge"]), [("purge", "wc")])
        self.assertEqual(ci.schedule(["cli"], cli=True), [("lifecycle", "wc"), ("digits-audit", "wc"), ("cli", "wc")])
        self.assertNotIn("bridge", all_cases)
        self.assertIn("bridge", [name for name, _ in ci.schedule([], bridge=True)])
        helpers = {"install", "fixture-activate", "compatibility", "local-challenge-fixture", "recovery-confirm"} | ci.SPECIAL
        self.assertEqual({p.stem for p in (ROOT / "tests").glob("*.php")}, set(ci.CASES) | helpers)
        self.assertFalse(set(ci.MODULES) - {p.stem for p in (ROOT / "includes").glob("*.php")})
        self.assertFalse(set(" ".join(ci.MODULES.values()).split()) - set(ci.CASES))
        with self.assertRaises(ValueError):
            ci.schedule(["nonexistent"])
        with self.assertRaises(ValueError):
            ci.schedule(["cli"])

    def test_manual_full(self):
        result = ci.plan([], manual=True)
        self.assertTrue(all(result[key] for key in ("full", "php", "compat", "package")))


if __name__ == "__main__":
    unittest.main()
