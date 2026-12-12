#!/usr/bin/env python3
"""Package only the deployment files from a successfully verified revision."""
from pathlib import Path
import argparse
import hashlib
import json
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[1]
FILES = [
    'account.html', 'api/account.php', 'assets/account.css', 'assets/account.js',
    'private/runtime.php', 'private/order-renewals.php', 'private/pricing.php',
    'private/client-overview.php', 'private/support-tools.php',
    'private/migrations/010-order-renewals.sql', 'private/migrations/012-batch-renewals.sql',
]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--validation-summary', type=Path, required=True)
    parser.add_argument('--previews', type=Path)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    validation = json.loads(args.validation_summary.read_text())
    assert validation['conclusion'] == 'success', 'The validation run must pass first'
    source = validation['source_commit']
    payload = {}
    for name in FILES:
        value = (ROOT / 'module' / name).read_bytes()
        committed = subprocess.check_output(['git', 'show', source + ':module/' + name], cwd=ROOT)
        assert value == committed, 'Unverified deployment file: ' + name
        payload['site/' + name] = value
    payload['database-update.sql'] = (
        '-- Обновление действующей базы кабинета. Повторный импорт безопасен.\n\n' +
        (ROOT / 'module/private/migrations/010-order-renewals.sql').read_text() + '\n' +
        (ROOT / 'module/private/migrations/012-batch-renewals.sql').read_text()).encode()
    payload['README.txt'] = (ROOT / 'website-tests/UPDATE-CLIENTS-RENEWALS.txt').read_bytes()
    if args.previews:
        for name in ['clients-overview-desktop.png', 'clients-overview-mobile.png', 'batch-renewal-mobile.png']:
            path = args.previews / name
            if path.exists():
                payload['previews/' + name] = path.read_bytes()
    validation['files'] = {name: hashlib.sha256(value).hexdigest() for name, value in payload.items()}
    payload['validation.json'] = (json.dumps(validation, ensure_ascii=False, indent=2) + '\n').encode()
    args.output.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(args.output, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for name, value in payload.items():
            archive.writestr(name, value)
    with zipfile.ZipFile(args.output) as archive:
        assert archive.testzip() is None
        assert not any(name.endswith('/config.php') or 'fixture-billing' in name for name in archive.namelist())
    print(json.dumps({'archive': str(args.output), 'bytes': args.output.stat().st_size,
                      'sha256': hashlib.sha256(args.output.read_bytes()).hexdigest()}, indent=2))


if __name__ == '__main__':
    main()
