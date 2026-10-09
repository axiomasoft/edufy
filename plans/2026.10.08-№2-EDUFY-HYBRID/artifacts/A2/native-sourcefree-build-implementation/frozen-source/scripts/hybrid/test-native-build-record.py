#!/usr/bin/env python3
"""Scoped, source-free negative controls. No Docker, PHP, DB or owner tree."""
import importlib.util
import json
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('native_builder', Path(__file__).with_name('build-native-authority.py'))
build = importlib.util.module_from_spec(spec)
spec.loader.exec_module(build)


class PreflightControls(unittest.TestCase):
    def test_exact_context_rejects_extra_corrupt_and_link(self):
        build.context(prepare=True)
        context = build.SCRATCH / 'build-context'
        extra = context / 'inputs/owner.php'
        extra.write_bytes(b'inert owner-source contamination fixture')
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            extra.unlink()
        recipe = context / 'Dockerfile'
        original = recipe.read_bytes()
        recipe.write_bytes(original + b'\n# changed\n')
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            recipe.write_bytes(original)
        recipe.unlink()
        recipe.symlink_to(build.RECIPE)
        try:
            with self.assertRaises(ValueError):
                build.context()
        finally:
            recipe.unlink()
            recipe.write_bytes(original)
        self.assertTrue(build.context()['source_free'])

    def test_no_caller_receipt_controls_expected_inputs(self):
        files = build.expected_files()
        self.assertEqual(24, len(files))
        self.assertEqual(build.PINS['build-extensions.sh'], build.sha(files['inputs/build-extensions.sh']))
        self.assertEqual(16, sum(name.startswith('inputs/conf.d/') for name in files))

    def test_write_scope_and_parent_link_rejected(self):
        with self.assertRaises(ValueError):
            build.owned(build.ROOT / 'scripts/hybrid/composition.py')
        link = build.SCRATCH / 'test-parent-link'
        link.symlink_to(build.SCRATCH, target_is_directory=True)
        try:
            with self.assertRaises(ValueError):
                build.owned(link / 'output')
        finally:
            link.unlink()

    def test_signed_index_duplicates_reject(self):
        record = b'Package: x\nVersion: 1\nArchitecture: amd64\nFilename: pool/x.deb\nSHA256: ' + b'0' * 64 + b'\n'
        with self.assertRaises(ValueError):
            build.package_entries(record + b'\n' + record)

    def test_oci_blob_substitution_rejected(self):
        layout = build.SCRATCH / 'test-oci'
        digest = build.sha(b'correct')
        path = layout / 'blobs/sha256' / digest
        build.write(path, b'substituted')
        with self.assertRaises(ValueError):
            build.blob(layout, {'digest': 'sha256:' + digest, 'size': 7})

    def test_schema_rejects_acceptance_flag_and_unknown_module(self):
        import jsonschema
        schema = json.loads(Path(__file__).with_name('native-build-record.schema.json').read_text())
        validator = jsonschema.Draft202012Validator(schema)
        errors = list(validator.iter_errors({'accepted': True, 'modules': {'unknown': {}}}))
        self.assertTrue(any(e.validator == 'additionalProperties' and list(e.path) == [] for e in errors))
        self.assertTrue(any(e.validator == 'additionalProperties' and list(e.path) == ['modules'] for e in errors))


if __name__ == '__main__':
    unittest.main(verbosity=2)
