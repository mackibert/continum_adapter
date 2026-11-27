#!/usr/bin/env python3
"""Local credential-copy audit. Emits paths/key names only, never secret values.
Scans working-tree bytes and ZIP members, excluding Git internals and .env stores.
A clean result is not proof that unknown or encoded credentials cannot exist.
"""
import io
import json
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[1]

def main():
    values = {}
    for line in (ROOT / '.env').read_text().splitlines():
        if '=' not in line or line.lstrip().startswith('#'):
            continue
        key, value = line.split('=', 1)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        if re.search(r'PASS|SECRET|TOKEN|KEY|CREDENTIAL', key) and len(value) >= 6:
            values[key.strip()] = value.encode()
    findings, skipped = [], []
    stats = {'files': 0, 'zip_members': 0, 'private_env_files': 0}
    def inspect(name, data):
        for key, value in values.items():
            if value in data:
                findings.append({'file': name, 'env_key': key, 'kind': 'credential_copy'})
        if re.search(rb'-----BEGIN (?:RSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY-----', data):
            findings.append({'file': name, 'kind': 'private_key_marker_review'})
    for path in sorted(ROOT.rglob('*')):
        if '.git' in path.relative_to(ROOT).parts or not path.is_file():
            continue
        name = str(path.relative_to(ROOT))
        if path.name == '.env' or (path.name.startswith('.env.') and path.name != '.env.example'):
            stats['private_env_files'] += 1
            continue
        try:
            data = path.read_bytes()
            stats['files'] += 1
            inspect(name, data)
            if data.startswith(b'PK\x03\x04'):
                with zipfile.ZipFile(io.BytesIO(data)) as archive:
                    total = 0
                    for member in archive.infolist():
                        total += member.file_size
                        if member.file_size > 32*1024*1024 or total > 128*1024*1024 or member.flag_bits & 1:
                            skipped.append(name + '::' + member.filename)
                            continue
                        inspect(name + '::' + member.filename, archive.read(member))
                        stats['zip_members'] += 1
        except (OSError, zipfile.BadZipFile, RuntimeError) as error:
            skipped.append({'file': name, 'reason': type(error).__name__})
    result = {'scope': 'working tree, including ignored files and ZIP members; no Git history',
              'statistics': stats, 'findings': findings, 'unreadable_or_limited': skipped,
              'limitations': ['Unknown credentials require contextual source review.',
                              'P12 private keys remain binary credentials, protected separately.',
                              'Third-party documentation may contain private-key examples.']}
    print(json.dumps(result, indent=2))
    return int(any(f['kind'] == 'credential_copy' for f in findings) or bool(skipped))

if __name__ == '__main__':
    raise SystemExit(main())
