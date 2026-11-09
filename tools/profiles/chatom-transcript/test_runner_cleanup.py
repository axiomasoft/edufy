"""Local lifecycle fixtures: no Composer, Docker, database or external calls."""
import argparse
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

SPEC = importlib.util.spec_from_file_location("transcript_profile", Path(__file__).with_name("run.py"))
RUNNER = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(RUNNER)


class ProfileCleanupTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix="edufy-transcript-cleanup-")
        self.addCleanup(self.temporary.cleanup)
        self.base = Path(self.temporary.name)
        self.repositories = [self.base / name for name in ("edufy", "chatom", "agentools")]
        for directory in self.repositories:
            directory.mkdir()
        self.output = self.base / "evidence" / "profile"
        self.args = argparse.Namespace(action="test", chatom=self.repositories[1], agentools=self.repositories[2], output=self.output)
        self.root_patch = mock.patch.object(RUNNER, "ROOT", self.repositories[0])
        self.root_patch.start()
        self.addCleanup(self.root_patch.stop)
        self.calls = []

    def materialize(self, args):
        self.calls.append(args.action)
        if args.action == "prepare":
            for name in RUNNER.PROFILE_NAMES:
                directory = self.output / name
                directory.mkdir(parents=True, exist_ok=True)
                for filename in ("composer.json", "composer.lock"):
                    (directory / filename).write_text(json.dumps({"profile": name, "file": filename}))
        elif args.action == "install":
            for name in RUNNER.PROFILE_NAMES:
                vendor = self.output / name / "vendor"
                (vendor / "composer").mkdir(parents=True)
                (vendor / "autoload.php").write_text("installed fixture")
                (vendor / "composer/installed.json").write_text('{"packages":[]}')
                if name:
                    (self.output / name / "copied-package.php").write_text("materialized owner copy")
        inputs = self.output / "inputs" / args.action
        inputs.mkdir(parents=True, exist_ok=True)
        (inputs / "source.php").write_text("source copy")
        (self.output / "host-proof.json").write_text('{"fixture":true}')
        (self.output / "host.log").write_text("fixture output")
        return 0

    def invoke(self, action=None, implementation=None):
        if action:
            self.args.action = action
        with mock.patch.object(RUNNER, "parse_arguments", return_value=self.args), mock.patch.object(
            RUNNER, "run_profile", side_effect=implementation or self.materialize
        ):
            return RUNNER.main()

    def assert_clean(self):
        for path in RUNNER.payload_paths(self.output):
            self.assertFalse(path.exists(), str(path))
        self.assertEqual('{"fixture":true}', (self.output / "host-proof.json").read_text())
        receipts = list(self.output.glob("cleanup-*.json"))
        self.assertTrue(receipts)
        self.assertEqual("completed", json.loads(receipts[-1].read_text())["cleanup"])

    def test_prepare_failure_cleans_inputs_created_before_native_try(self):
        def fail(args):
            self.materialize(args)
            raise ValueError("early prepare fixture failure")
        with self.assertRaisesRegex(ValueError, "early prepare"):
            self.invoke("prepare", fail)
        self.assert_clean()

    def test_install_failure_cleans_whole_owner_copies_and_preserves_metadata(self):
        self.invoke("prepare")
        def fail(args):
            self.materialize(args)
            raise RuntimeError("installer fixture failure")
        with self.assertRaisesRegex(RuntimeError, "installer fixture"):
            self.invoke("install", fail)
        self.assert_clean()
        self.assertTrue((self.output / "profile-content-composer.lock").is_file())

    def test_successful_test_uses_native_prepare_install_and_keeps_compact_proof(self):
        self.assertEqual(0, self.invoke())
        self.assertEqual(["prepare", "install", "test"], self.calls)
        self.assert_clean()
        receipt = json.loads(next(self.output.glob("cleanup-*.json")).read_text())
        self.assertIn("content/vendor/composer/installed.json", receipt["metadata_sha256"])

    def test_cleaned_prepare_install_test_workflow_restores_only_manifests(self):
        self.invoke("prepare")
        self.invoke("install")
        self.assert_clean()
        self.calls.clear()
        self.assertEqual(0, self.invoke("test"))
        self.assertEqual(["install", "test"], self.calls)
        self.assert_clean()

    def test_failed_test_exit_still_cleans_and_keeps_failed_exit_receipt(self):
        def fail(args):
            self.materialize(args)
            return 7 if args.action == "test" else 0
        self.assertEqual(7, self.invoke(implementation=fail))
        self.assert_clean()
        receipt = json.loads(next(self.output.glob("cleanup-*.json")).read_text())
        self.assertEqual(7, receipt["phases"][-1]["exit"])

    def test_canonical_repositories_and_service_directories_are_never_claimed(self):
        for output in [*self.repositories, self.repositories[0] / "apps/content", self.base]:
            with self.subTest(output=output):
                self.args.output = output
                with self.assertRaises(ValueError):
                    self.invoke()
        self.assertEqual([], self.calls)

    def test_unowned_materialized_output_is_not_adopted_or_deleted(self):
        vendor = self.output / "vendor"
        vendor.mkdir(parents=True)
        sentinel = vendor / "keep.php"
        sentinel.write_text("unowned")
        with self.assertRaisesRegex(ValueError, "unowned materialized"):
            self.invoke()
        self.assertEqual("unowned", sentinel.read_text())

    def test_symlink_payload_cannot_delete_canonical_owner(self):
        self.output.mkdir(parents=True)
        sentinel = self.repositories[0] / "keep.php"
        sentinel.write_text("canonical")
        (self.output / "content").symlink_to(self.repositories[0], target_is_directory=True)
        with self.assertRaisesRegex(ValueError, "redirected profile"):
            self.invoke()
        self.assertEqual("canonical", sentinel.read_text())


if __name__ == "__main__":
    unittest.main()
