"""Encrypted PostgreSQL/S3 snapshots and restore to a new database.

The encryption key stays outside the archive. Run against an explicitly named
backend and PostgreSQL container. Restore refuses an existing database.
"""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import json
import re
import subprocess
import tempfile
from pathlib import Path
from typing import IO, NotRequired, Protocol, TypedDict, cast

ROOT = Path(__file__).resolve().parents[2]
CRYPT = ROOT / 'apps/backend/bin/storage-crypt.php'
BRIDGE = '/app/bin/storage-backup-bridge.php'


class BackupArguments(argparse.Namespace):
    operation: str
    backend: str
    postgres: str
    database: str
    user: str
    directory: Path
    key_file: Path
    retention_days: int
    erasure_journal: Path
    journal_sha256: str
    executor_account: str | None


class ByteSource(Protocol):
    def read(self, size: int, /) -> bytes: ...


class EncryptedMetadata(TypedDict):
    size: int
    sha256: str
    encryptedSha256: str


class BackupArtifact(EncryptedMetadata):
    file: str


class Manifest(TypedDict):
    format: int
    database: str
    objects: int
    createdAt: str
    retainUntil: str
    dump: BackupArtifact
    inventory: BackupArtifact


class Snapshot(TypedDict):
    database: str
    snapshot: str


class ObjectIdentifier(TypedDict):
    kind: str
    id: str


class InventoryItem(ObjectIdentifier):
    size: int
    sha256: str | None
    inventoryComplete: NotRequired[bool]


class InventoryEntry(ObjectIdentifier, BackupArtifact):
    pass


class BridgeResult(TypedDict, total=False):
    database: str
    verified: bool


def digest_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        while chunk := stream.read(65536):
            digest.update(chunk)
    return digest.hexdigest()


def encrypt(source: ByteSource, target: Path, key: Path) -> EncryptedMetadata:
    digest = hashlib.sha256()
    size = 0
    partial = target.with_suffix(target.suffix + '.partial')
    with partial.open('xb') as output:
        process = subprocess.Popen(
            ['php', str(CRYPT), 'encrypt', str(key)], stdin=subprocess.PIPE, stdout=output
        )
        assert process.stdin
        try:
            while chunk := source.read(65536):
                digest.update(chunk)
                size += len(chunk)
                process.stdin.write(chunk)
            process.stdin.close()
            if process.wait() != 0:
                raise RuntimeError('Backup encryption failed')
        finally:
            if process.poll() is None:
                process.kill()
                process.wait()
    partial.replace(target)
    return {'size': size, 'sha256': digest.hexdigest(), 'encryptedSha256': digest_file(target)}


def bridge(
    backend: str,
    mode: str,
    *arguments: str,
    stdin: int | IO[bytes] | None = None,
    stdout: int | None = None,
) -> subprocess.Popen[bytes]:
    return subprocess.Popen(
        ['docker', 'exec', '-i', backend, 'php', BRIDGE, mode, *arguments],
        stdin=stdin,
        stdout=stdout,
    )


def encrypt_command(command: list[str], target: Path, key: Path) -> EncryptedMetadata:
    process = subprocess.Popen(command, stdout=subprocess.PIPE)
    assert process.stdout
    try:
        metadata = encrypt(process.stdout, target, key)
        if process.wait() != 0:
            raise RuntimeError('Backup source failed')
        return metadata
    finally:
        process.stdout.close()
        if process.poll() is None:
            process.kill()
            process.wait()


def backup(args: BackupArguments) -> None:
    destination = args.directory.resolve()
    destination.mkdir(parents=True, exist_ok=False)
    (destination / 'objects').mkdir()
    snapshot = bridge(args.backend, 'snapshot', stdin=subprocess.PIPE, stdout=subprocess.PIPE)
    assert snapshot.stdin and snapshot.stdout
    completed = False
    try:
        descriptor = cast(Snapshot, json.loads(snapshot.stdout.readline()))
        if descriptor['database'] != args.database or not re.fullmatch(
            r'[A-Fa-f0-9-]+', descriptor['snapshot']
        ):
            raise RuntimeError('The requested database does not match the backend snapshot')
        count = 0
        with tempfile.TemporaryFile() as inventory:
            while line := snapshot.stdout.readline():
                item = cast(InventoryItem, json.loads(line))
                if item.get('inventoryComplete'):
                    completed = True
                    break
                relative = f"objects/{item['kind']}-{item['id']}.enc"
                process = bridge(
                    args.backend, 'read', item['kind'], item['id'], stdout=subprocess.PIPE
                )
                assert process.stdout
                try:
                    metadata = encrypt(process.stdout, destination / relative, args.key_file)
                    if process.wait() != 0 or not matches_metadata(item, metadata):
                        raise RuntimeError(
                            'An object is missing or differs from committed PostgreSQL metadata'
                        )
                finally:
                    process.stdout.close()
                    if process.poll() is None:
                        process.kill()
                        process.wait()
                inventory.write(
                    (json.dumps({**item, 'file': relative, **metadata}) + '\n').encode()
                )
                count += 1
            if not completed:
                raise RuntimeError('Object inventory was interrupted')
            database = encrypt_command(
                [
                    'docker',
                    'exec',
                    args.postgres,
                    'pg_dump',
                    '-U',
                    args.user,
                    '-d',
                    args.database,
                    '-Fc',
                    '--snapshot',
                    descriptor['snapshot'],
                ],
                destination / 'database.dump.enc',
                args.key_file,
            )
            inventory.seek(0)
            inventory_metadata = encrypt(
                inventory, destination / 'inventory.jsonl.enc', args.key_file
            )
        manifest: Manifest = {
            'format': 1,
            'database': args.database,
            'objects': count,
            'createdAt': dt.datetime.now(dt.timezone.utc).isoformat(),
            'retainUntil': (
                dt.datetime.now(dt.timezone.utc) + dt.timedelta(days=args.retention_days)
            ).isoformat(),
            'dump': {'file': 'database.dump.enc', **database},
            'inventory': {'file': 'inventory.jsonl.enc', **inventory_metadata},
        }
        with tempfile.TemporaryFile() as data:
            data.write(json.dumps(manifest).encode())
            data.seek(0)
            encrypt(data, destination / 'manifest.json.enc', args.key_file)
        snapshot.stdin.write(b'release\n')
        snapshot.stdin.close()
        if snapshot.wait() != 0:
            raise RuntimeError('Backup snapshot release failed')
        (destination / 'READY').write_text(
            digest_file(destination / 'manifest.json.enc') + '\n', encoding='ascii'
        )
        print(f'Encrypted backup verified: {count} objects and one consistent PostgreSQL snapshot.')
    finally:
        snapshot.stdout.close()
        if snapshot.poll() is None:
            snapshot.stdin.close()
            snapshot.wait(timeout=15)


def matches_metadata(item: InventoryItem, actual: EncryptedMetadata) -> bool:
    if actual['size'] != item['size']:
        return False
    # Variants created before the processing migration can have no committed SHA-256.
    # Their measured SHA-256 is still recorded in the authenticated archive and checked on restore.
    if item['kind'] == 'media-variant' and item['sha256'] is None:
        return True
    return actual['sha256'] == item['sha256']


def artifact(directory: Path, relative: str) -> Path:
    candidate = (directory / relative).resolve()
    if not candidate.is_relative_to(directory.resolve()) or not candidate.is_file():
        raise RuntimeError('Invalid backup artifact path')
    return candidate


def decrypt(path: Path, key: Path) -> subprocess.Popen[bytes]:
    source = path.open('rb')
    process = subprocess.Popen(
        ['php', str(CRYPT), 'decrypt', str(key)], stdin=source, stdout=subprocess.PIPE
    )
    source.close()
    return process


def require_unexpired(created: str, expiry: str, now: dt.datetime) -> None:
    try:
        if dt.datetime.fromisoformat(created) <= now < dt.datetime.fromisoformat(expiry):
            return
    except (TypeError, ValueError):
        pass
    raise RuntimeError('Backup retention window is invalid or expired')


def read_journal(path: Path, expected_sha256: str, snapshot: Path) -> bytes:
    if path.resolve().is_relative_to(snapshot.resolve()) or not path.is_file():
        raise RuntimeError('Supply the current erasure journal outside the backup')
    data = path.read_bytes()
    if not data.strip() or hashlib.sha256(data).hexdigest() != expected_sha256.lower():
        raise RuntimeError('Erasure journal does not match the current trusted digest')
    return data


def restore(args: BackupArguments) -> None:
    journal = read_journal(args.erasure_journal, args.journal_sha256, args.directory)
    configuration = bridge(args.backend, 'config', stdout=subprocess.PIPE)
    configured, _ = configuration.communicate(timeout=15)
    if (
        configuration.returncode != 0
        or cast(BridgeResult, json.loads(configured)).get('database') != args.database
    ):
        raise RuntimeError('The restore backend must point to the explicitly named new database')
    directory = args.directory.resolve()
    if not (directory / 'READY').is_file():
        raise RuntimeError('Restore requires a completed backup')
    manifest_path = directory / 'manifest.json.enc'
    if (directory / 'READY').read_text(encoding='ascii').strip() != digest_file(manifest_path):
        raise RuntimeError('Backup manifest integrity mismatch')
    process = decrypt(manifest_path, args.key_file)
    payload, _ = process.communicate(timeout=30)
    if process.returncode != 0 or len(payload) > 1048576:
        raise RuntimeError('Cannot authenticate backup manifest')
    manifest = cast(Manifest, json.loads(payload))
    if manifest.get('format') != 1:
        raise RuntimeError('Unsupported backup format')
    require_unexpired(manifest['createdAt'], manifest['retainUntil'], dt.datetime.now(dt.timezone.utc))
    for entry in (manifest['dump'], manifest['inventory']):
        if digest_file(artifact(directory, entry['file'])) != entry['encryptedSha256']:
            raise RuntimeError('Backup ciphertext integrity mismatch')
    if not re.fullmatch(r'[a-zA-Z_][a-zA-Z0-9_]{0,62}', args.database):
        raise RuntimeError('Invalid target database name')
    # createdb refuses an existing target. No DROP, TRUNCATE or overwrite option exists.
    subprocess.run(
        ['docker', 'exec', args.postgres, 'createdb', '-U', args.user, args.database], check=True
    )
    dump = decrypt(artifact(directory, manifest['dump']['file']), args.key_file)
    assert dump.stdout
    database = subprocess.Popen(
        [
            'docker',
            'exec',
            '-i',
            args.postgres,
            'pg_restore',
            '-U',
            args.user,
            '-d',
            args.database,
            '--no-owner',
            '--no-privileges',
            '--exit-on-error',
            '--single-transaction',
        ],
        stdin=dump.stdout,
    )
    dump.stdout.close()
    if database.wait() != 0 or dump.wait() != 0:
        raise RuntimeError('PostgreSQL restore failed')
    inventory = decrypt(artifact(directory, manifest['inventory']['file']), args.key_file)
    assert inventory.stdout
    count = 0
    try:
        for line in inventory.stdout:
            item = cast(InventoryEntry, json.loads(line))
            path = artifact(directory, item['file'])
            if digest_file(path) != item['encryptedSha256']:
                raise RuntimeError('Object backup ciphertext integrity mismatch')
            plaintext = decrypt(path, args.key_file)
            assert plaintext.stdout
            writer = bridge(
                args.backend,
                'write',
                item['kind'],
                item['id'],
                str(item['size']),
                item['sha256'],
                stdin=plaintext.stdout,
                stdout=subprocess.PIPE,
            )
            plaintext.stdout.close()
            result, _ = writer.communicate()
            receipt: BridgeResult = (
                cast(BridgeResult, json.loads(result)) if writer.returncode == 0 else {}
            )
            if (
                writer.returncode != 0
                or plaintext.wait() != 0
                or receipt.get('verified') is not True
                or receipt.get('database') != args.database
            ):
                raise RuntimeError('Restored object failed its full SHA-256 verification')
            count += 1
        if inventory.wait() != 0 or count != manifest['objects']:
            raise RuntimeError('Restored inventory is incomplete')
    finally:
        inventory.stdout.close()
        if inventory.poll() is None:
            inventory.kill()
            inventory.wait()
    # Erasure handlers may need the object bytes. Never report recovery as complete
    # until the current journal has been replayed on the isolated destination.
    command = ['docker', 'exec', '-i', args.backend, 'php', 'yii', 'privacy/erasure/journal', 'replay']
    if args.executor_account:
        command.append('--executor-account=' + args.executor_account)
    subprocess.run(command, input=journal, check=True)
    print(f'Restore verified: database and {count} objects checked, erasures reconciled.')


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('operation', choices=['backup', 'restore'])
    parser.add_argument('--backend', required=True)
    parser.add_argument('--postgres', required=True)
    parser.add_argument('--database', required=True)
    parser.add_argument('--user', required=True)
    parser.add_argument('--directory', type=Path, required=True)
    parser.add_argument('--key-file', type=Path, required=True)
    parser.add_argument('--retention-days', type=int, default=30)
    parser.add_argument('--erasure-journal', type=Path)
    parser.add_argument('--journal-sha256')
    parser.add_argument('--executor-account')
    args = parser.parse_args(namespace=BackupArguments())
    if not args.key_file.is_file() or args.key_file.stat().st_size != 32:
        parser.error('Supply a separate private 32-byte encryption key file')
    if not 1 <= args.retention_days <= 3650:
        parser.error('Retention must be between 1 and 3650 days')
    if args.operation == 'backup':
        backup(args)
    else:
        if not args.erasure_journal or not args.journal_sha256:
            parser.error('Restore requires --erasure-journal and its trusted --journal-sha256')
        restore(args)


if __name__ == '__main__':
    main()
