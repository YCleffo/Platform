import datetime as dt
import hashlib
import tempfile
import unittest
from pathlib import Path

from backup import (
    EncryptedMetadata,
    InventoryItem,
    matches_metadata,
    read_journal,
    require_unexpired,
)


class BackupMetadataTest(unittest.TestCase):
    def test_restore_requires_an_authenticated_retention_window_that_is_still_open(self) -> None:
        now = dt.datetime(2026, 12, 27, tzinfo=dt.timezone.utc)
        start = now - dt.timedelta(days=1)
        end = now + dt.timedelta(days=1)
        require_unexpired(start.isoformat(), end.isoformat(), now)
        for created, expiry in [
            (start.isoformat(), now.isoformat()),
            (start.isoformat(), start.isoformat()),
            (end.isoformat(), end.isoformat()),
            (start.isoformat(), '2030-01-01'),
            (start.isoformat(), ''),
        ]:
            with self.subTest(expiry=expiry), self.assertRaises(RuntimeError):
                require_unexpired(created, expiry, now)

    def test_restore_pins_the_journal_separately_from_the_old_snapshot(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            snapshot = directory / 'snapshot'
            snapshot.mkdir()
            path = directory / 'journal'
            data = b'encoded-journal\n'
            path.write_bytes(data)
            digest = hashlib.sha256(data).hexdigest()
            self.assertEqual(data, read_journal(path, digest, snapshot))
            with self.assertRaises(RuntimeError):
                read_journal(path, '0' * 64, snapshot)
            old = snapshot / 'journal'
            old.write_bytes(data)
            with self.assertRaises(RuntimeError):
                read_journal(old, digest, snapshot)

    def setUp(self) -> None:
        self.actual: EncryptedMetadata = {
            'size': 7,
            'sha256': 'a' * 64,
            'encryptedSha256': 'b' * 64,
        }

    def test_original_and_modern_variant_require_the_committed_checksum(self) -> None:
        for kind in (
            'media-asset',
            'media-variant',
            'storage',
            'education',
            'homework',
            'branding',
        ):
            with self.subTest(kind=kind):
                item: InventoryItem = {'kind': kind, 'id': 'unused', 'size': 7, 'sha256': 'a' * 64}
                self.assertTrue(matches_metadata(item, self.actual))
                self.assertFalse(matches_metadata({**item, 'sha256': 'b' * 64}, self.actual))
                self.assertFalse(matches_metadata({**item, 'size': 8}, self.actual))

    def test_only_legacy_variants_allow_no_checksum_and_still_require_exact_size(self) -> None:
        item: InventoryItem = {'kind': 'media-variant', 'id': 'unused', 'size': 7, 'sha256': None}
        self.assertTrue(matches_metadata(item, self.actual))
        self.assertFalse(matches_metadata({**item, 'size': 8}, self.actual))
        for kind in ('media-asset', 'storage', 'education', 'homework', 'branding'):
            with self.subTest(kind=kind):
                self.assertFalse(matches_metadata({**item, 'kind': kind}, self.actual))
