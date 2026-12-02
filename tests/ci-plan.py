"""Small change-selection contract tests (no WordPress, database or network)."""
import importlib.util
import os
import struct
import subprocess
import tempfile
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
            self.assertFalse(any(result[key] for key in ("full", "php", "php_lint", "other_lint", "compat", "package", "browser")), files)

    def test_runtime_asset_and_translation(self):
        result = ci.plan(["assets/accounts.js", "assets/accounts.css", "languages/ach-wp-accounts-fa_IR.mo"], copy_only={"languages/ach-wp-accounts-fa_IR.mo"})
        self.assertTrue(result["package"])
        self.assertTrue(result["other_lint"])
        self.assertFalse(result["php"])
        self.assertFalse(result["compat"])
        self.assertFalse(result["php_lint"])
        self.assertEqual(result["browser"], ["checkout", "admin", "ux", "fields", "security", "manual"])

    def test_narrow_scope_and_mixed_paths(self):
        result = ci.plan(["includes/CustomerDirectory.php", "README.md", "tests/directory.php"])
        self.assertEqual(result["cases"], ["directory"])
        self.assertTrue(result["package"])
        self.assertFalse(result["compat"])
        self.assertEqual(result["browser"], ["directory"])
        result = ci.plan(["includes/Updater.php", "tests/digits-scale.php", "assets/admin.js"])
        self.assertEqual(result["cases"], ["digits-scale", "updater", "purge"])
        self.assertEqual(result["minimum_cases"], ["updater", "purge"])
        self.assertEqual(result["browser"], ["admin", "ux", "fields", "manual"])
        self.assertTrue(result["other_lint"])

    def test_shared_unknown_and_infrastructure_changes(self):
        for path in ("includes/Schema.php", "includes/Unknown.php", "scripts/test-integration.sh", "tests/fixture-activate.php", "unknown.txt"):
            result = ci.plan([path])
            self.assertTrue(all(result[key] for key in ("full", "php", "compat")), path)
            self.assertEqual(result["package"],path.startswith("includes/"))
            self.assertEqual(result["minimum_cases"], [c for c in ci.CASES if c!="digits-scale"])

    def test_ci_contract_qualifies_hosted_execution_paths(self):
        for path in sorted(ci.CI_CONTRACT | {".github/workflows/new.yml"}):
            with self.subTest(path=path):
                result = ci.plan([path])
                self.assertTrue(all(result[key] for key in ("full", "php", "compat", "package")))
                self.assertEqual(result["browser"], list(ci.BROWSER))
                self.assertEqual(result["cases"], ci.CASES)
                # Proven non-functional infrastructure comments stay light.
                self.assertFalse(ci.plan([path], copy_only={path})["package"])
                self.assertFalse(ci.plan([path], copy_only={path})["browser"])

    def test_transitive_browser_consumers(self):
        # AdminView diagnostics/manual rows, OTP checkout and account UX,
        # Settings/Security revisions and the admin reflow/field previews.
        for module in ("Diagnostics", "Verification", "Security", "Settings", "Providers", "AccountFlow"):
            with self.subTest(module=module):
                result = ci.plan([f"includes/{module}.php"])
                self.assertEqual(result["browser"], list(ci.BROWSER))
                self.assertTrue(result["php"] and result["package"])
        for path in ("includes/Admin.php", "includes/AdminView.php", "includes/Abilities.php", "assets/admin.js", "assets/admin.css"):
            self.assertEqual(ci.plan([path])["browser"], ["admin", "ux", "fields", "manual"], path)
        self.assertEqual(ci.plan(["includes/CheckoutGate.php"])["browser"], ["checkout", "security"])
        self.assertEqual(ci.plan(["includes/CheckoutUi.php"])["browser"], ["checkout", "security"])
        self.assertEqual(ci.plan(["includes/CustomerDirectory.php"])["browser"], ["directory"])
        self.assertEqual(ci.plan(["includes/Updater.php"])["browser"], [])
        self.assertEqual(ci.plan(["includes/NativeAccess.php"])["browser"], list(ci.BROWSER))
        self.assertEqual(ci.plan(["includes/Unknown.php"])["browser"], list(ci.BROWSER))
        self.assertEqual(ci.plan(["languages/ach-wp-accounts-fa_IR.mo"])["browser"], list(ci.BROWSER))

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
        self.assertEqual(result["browser"],list(ci.BROWSER))
        self.assertEqual(ci.plan(["assets/customer-directory.js"])["browser"],["directory"])
        self.assertEqual(ci.plan(["tests/browser-admin.cjs"])["browser"],["admin"])
        self.assertEqual(ci.plan(["tests/bridge.php"])["optional"],["bridge"])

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
        self.assertEqual(set(ci.ASSET_BROWSER), {p.name for p in (ROOT/"assets").iterdir() if p.suffix in {".css",".js"}})
        self.assertFalse(set(" ".join(ci.BROWSER_HELPERS.values()).split()) - set(ci.BROWSER))
        self.assertFalse(set(ci.BROWSER_MODULES) - {p.stem for p in (ROOT / "includes").glob("*.php")})
        self.assertFalse(set(" ".join(ci.BROWSER_MODULES.values()).split()) - set(ci.BROWSER))
        with self.assertRaises(ValueError):
            ci.plan(["tests/directory.php"],removed={"tests/directory.php"})
        with self.assertRaises(ValueError):
            ci.schedule(["nonexistent"])
        with self.assertRaises(ValueError):
            ci.schedule(["cli"])

    def test_php_copy_and_mixed_changes(self):
        for path,old,new,expected in [
            ("includes/Settings.php","<?php\n// old\nreturn 1;","<?php\n// new\nreturn 1;",True),
            ("includes/Settings.php","<?php\n// old\nreturn 1;","<?php\n// new\nreturn 2;",False),
            ("includes/AuthPage.php","<?php esc_html_e('Orchid meadow','ach-wp-accounts');","<?php esc_html_e('Cedar grove','ach-wp-accounts');",True),
            ("includes/AdminView.php","<?php self::input('name',__('Orchid meadow','ach-wp-accounts'),$value);","<?php self::input('name',__('Cedar grove','ach-wp-accounts'),$value);",True),
            ("includes/AdminView.php","<?php self::input(__('name','ach-wp-accounts'),'Label',$value);","<?php self::input(__('other','ach-wp-accounts'),'Label',$value);",False),
            ("includes/AuthPage.php","<?php echo FormField::render($id,__('Orchid meadow','ach-wp-accounts'),[]);","<?php echo FormField::render($id,__('Cedar grove','ach-wp-accounts'),[]);",True),
            ("includes/AdminView.php","<?php self::endForm(__('Save changes','ach-wp-accounts'));","<?php self::endForm(__('Save settings','ach-wp-accounts'));",True),
            ("includes/Frontend.php","<?php $strings=['continue'=>__('Orchid meadow','ach-wp-accounts')];","<?php $strings=['continue'=>__('Cedar grove','ach-wp-accounts')];",True),
            ("includes/Frontend.php","<?php $strings=['continue'=>__('Verify','ach-wp-accounts')];","<?php $strings=['cancel'=>__('Continue','ach-wp-accounts')];",False),
            ("includes/AuthPage.php","<?php esc_html_e('OTP {code}','ach-wp-accounts');","<?php esc_html_e('OTP {wrong}','ach-wp-accounts');",False),
            ("includes/AuthPage.php","<?php if (esc_html__('Yes','ach-wp-accounts')==='Yes') {}","<?php if (esc_html__('No','ach-wp-accounts')==='Yes') {}",False),
            ("includes/AuthPage.php","<?php esc_html_e('Continue','ach-wp-accounts');","<?php esc_html_e('Continue','other-domain');",False),
            ("includes/AuthPage.php","<?php esc_html_e('Continue','ach-wp-accounts');","<?php esc_html_e('<b>Next</b>','ach-wp-accounts');",False),
            ("includes/Settings.php","<?php // comment\nreturn __LINE__;","<?php // comment\n\nreturn __LINE__;",False),
            ("ach-wp-accounts.php","<?php\n/** Plugin Name: Old */\nreturn 1;","<?php\n/** Plugin Name: New */\nreturn 1;",False),
        ]:
            with self.subTest(path=path,old=old):
                self.assertEqual(ci.copy_change(path,old.encode(),new.encode()),expected)

    def test_asserted_display_copy(self):
        old = b"<?php $strings=['sign_in_success'=>__('Sign-in successful.','ach-wp-accounts')];"
        new = old.replace(b"Sign-in successful.", b"Scope changed label")
        self.assertFalse(ci.copy_change("includes/Frontend.php", old, new))

    def test_partial_and_regex_copy_dependencies(self):
        # Regression of the reviewed checkout reconfirmation wording.
        # Keep the failure fixture independent of future approved edits to
        # the actual display copy; never make a new test depend on that copy.
        path = "includes/Frontend.php"
        label = b"Your checkout has changed. Review your order and select Pay again."
        before = b"<?php $strings=['checkout_changed'=>__('" + label + b"','ach-wp-accounts')];"
        changed = before.replace(label, b"Please confirm the recalculated purchase.")
        old_cwd = Path.cwd()
        with tempfile.TemporaryDirectory() as tmp:
            try:
                os.chdir(tmp)
                Path("tests").mkdir()
                comparison = Path("tests/browser-checkout.cjs")
                # Both original patterns independently block a false skip.
                for fragment in (
                    "status.textContent.includes('checkout has changed')",
                    "assert.match(message,/checkout has changed|review your order/i)",
                ):
                    comparison.write_text(fragment)
                    ci.acceptance_sources.cache_clear()
                    self.assertTrue(ci.asserted_copy(label.decode()))
                    self.assertFalse(ci.copy_change(path, before, changed))
                result = ci.plan([path])
                self.assertIn("checkout", result["browser"])
                self.assertIn("security", result["browser"])
                comparison.write_text(
                    "assert.match(await label.innerText(),/verified/i);\n"
                    "assert.ok(!description.innerText().includes('characters'));"
                )
                ci.acceptance_sources.cache_clear()
                self.assertTrue(ci.asserted_copy("A newly verified identity"))
                self.assertTrue(ci.asserted_copy("Provide the characters here"))
                self.assertFalse(ci.asserted_copy("Save changes"))
            finally:
                os.chdir(old_cwd)
                ci.acceptance_sources.cache_clear()

    def test_python_comments(self):
        self.assertTrue(ci.copy_change("scripts/build-release.py",b"# old\nprint(1)",b"# new\nprint(1)"))
        self.assertFalse(ci.copy_change("scripts/build-release.py",b"# old\nprint(1)",b"# new\nprint(2)"))
        self.assertFalse(ci.copy_change("scripts/build-release.py",b"# type: ignore\nprint(1)",b"# explanation\nprint(1)"))

    def test_asset_comments(self):
        for old,new,expected in [
            ("// old\nlet a=1;\n","// new\nlet a=1;\n",True),
            ("/* old */\nlet a=1;\n","/* new */\nlet a=1;\n",True),
            ("// old\nlet a=1;\n","// new\nlet a=2;\n",False),
            ("/*\n/* old */\nlet a=1;\n/* end */\n","/*\nlet a=1;\n/* end */\n",False),
            ("let x=\x60\n// old\n\x60;","let x=\x60\n// new\n\x60;",False),
            ("// old\nlet a=1;\n","// new\u2028let a=2;\nlet a=1;\n",False),
            ("//# sourceURL=old\nlet a=1;\n","//# sourceURL=new\nlet a=1;\n",False),
        ]:
            self.assertEqual(ci.copy_change("assets/accounts.js",old.encode(),new.encode()),expected)
        self.assertTrue(ci.copy_change("assets/accounts.css",b"/* old */\na{color:red}",b"/* new */\na{color:red}"))
        self.assertFalse(ci.copy_change("assets/accounts.css",b"/* old */\na{color:red}",b"/* old */\na{color:blue}"))

    def test_translation_catalog(self):
        def mo(messages):
            data={"":"Content-Type: text/plain; charset=UTF-8\n",**messages}
            rows=sorted((k.encode(),v.encode()) for k,v in data.items())
            n=len(rows); originals=28; translated=originals+8*n
            start=translated+8*n
            raw=b""; left=[]; right=[]
            for k,v in rows:
                left.append((len(k),start+len(raw)));raw+=k+b"\0"
            for k,v in rows:
                right.append((len(v),start+len(raw)));raw+=v+b"\0"
            return struct.pack("<7I",0x950412de,0,n,originals,translated,0,0)+b"".join(struct.pack("<2I",*r) for r in left+right)+raw
        a=mo({"Coral lagoon":"Coral lagoon","Use %d":"Use %d","Scope code {code}":"Scope code {code}"})
        b=mo({"Coral lagoon":"Amber orchard","Use %d":"Enter %d","Scope code {code}":"Scope OTP {code}","Scope extra translation":"Scope extra translation"})
        self.assertTrue(ci.copy_change("languages/test.mo",a,b))
        self.assertFalse(ci.copy_change("languages/test.mo",a,mo({"Coral lagoon":"Amber orchard","Use %d":"Use %s","Scope code {code}":"Scope OTP {code}"})))
        self.assertFalse(ci.copy_change("languages/test.mo",a,mo({"Coral lagoon":"Amber orchard","Use %d":"Use %d","Scope code {code}":"OTP"})))
        self.assertFalse(ci.copy_change("languages/test.mo",a,mo({"Coral lagoon":"Amber orchard","Use %d":"Use %d %Q","Scope code {code}":"Scope OTP {code}"})))
        self.assertFalse(ci.copy_change("languages/test.mo",a,mo({"Coral lagoon":"Amber orchard","Use %d":"Use %d {","Scope code {code}":"Scope OTP {code}"})))
        self.assertFalse(ci.copy_change("languages/test.mo",a,b"invalid"))
        old = mo({"Coral lagoon":"\u0628\u0627\u063a \u0645\u0631\u062c\u0627\u0646"})
        self.assertTrue(ci.copy_change("languages/test.mo",old,mo({"Coral lagoon":"\u0628\u0627\u063a \u0634\u0642\u0627\u06cc\u0642"})))
        self.assertFalse(ci.copy_change("languages/test.mo",old,mo({"Coral lagoon":"Amber orchard"})))

    def test_real_effective_merge_diff(self):
        # Verify content classification and complete first-parent scope in
        # actual Git, including two commits and target-only changes.
        old_cwd=Path.cwd()
        with tempfile.TemporaryDirectory() as tmp:
            try:
                os.chdir(tmp)
                def run(*args):
                    subprocess.run(["git",*args],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                run("init","-b","main");run("config","user.name","Fixture");run("config","user.email","fixture@example.invalid")
                Path("includes").mkdir();Path("tests").mkdir()
                Path("README.md").write_text("old")
                Path("includes/Frontend.php").write_text("<?php $strings=['send'=>__('Send','ach-wp-accounts')];")
                Path("includes/Settings.php").write_text("<?php // old\nreturn 1;")
                Path("tests/directory.php").write_text("<?php return 1;")
                Path("scripts").mkdir()
                for module in ("Diagnostics", "Verification", "Security"):
                    Path(f"includes/{module}.php").write_text("<?php return 1;")
                Path("scripts/ci-plan.py").write_text("print(1)")
                run("add",".");run("commit","-m","base");run("switch","-c","feature")
                Path("README.md").write_text("new")
                Path("includes/Frontend.php").write_text("<?php $strings=['send'=>__('Continue','ach-wp-accounts')];")
                Path("includes/Settings.php").write_text("<?php // new\nreturn 1;")
                run("add",".");run("commit","-m","copy")
                Path("tests/directory.php").write_text("<?php return 2;")
                run("add",".");run("commit","-m","functional")
                run("switch","main")
                Path("target-only.md").write_text("target")
                run("add",".");run("commit","-m","target");run("merge","--no-ff","feature","-m","effective")
                paths,metadata,copy,removed=ci.effective_paths()
                self.assertEqual(set(paths),{"README.md","includes/Frontend.php","includes/Settings.php","tests/directory.php"})
                self.assertEqual(copy,{"includes/Frontend.php","includes/Settings.php"})
                self.assertEqual(ci.plan(paths,metadata_only=metadata,copy_only=copy,removed=removed)["cases"],["directory"])
                # The hosted selector uses this same first-parent diff.
                # Exercise each reviewed shared dependency and a contract-
                # only edit without provisioning additional fixtures.
                for index, path in enumerate([
                    "includes/Diagnostics.php", "includes/Verification.php",
                    "includes/Security.php", "scripts/ci-plan.py",
                ]):
                    run("switch","-c",f"route-{index}")
                    Path(path).write_text(Path(path).read_text().replace("1","2"))
                    run("add",path);run("commit","-m","functional route")
                    run("switch","main");run("merge","--no-ff",f"route-{index}","-m","effective route")
                    paths,metadata,copy,removed=ci.effective_paths()
                    self.assertEqual(paths,[path])
                    self.assertFalse(copy)
                    result=ci.plan(paths,metadata_only=metadata,copy_only=copy,removed=removed)
                    self.assertEqual(result["browser"],list(ci.BROWSER))
                    self.assertTrue(result["package"] and result["php"])
            finally:
                os.chdir(old_cwd)

    def test_manual_full(self):
        result = ci.plan([], manual=True)
        self.assertTrue(all(result[key] for key in ("full", "php", "compat", "package")))


if __name__ == "__main__":
    unittest.main()
