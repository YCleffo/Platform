import unittest

from backup import EncryptedMetadata, InventoryItem, matches_metadata


class BackupMetadataTest(unittest.TestCase):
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
