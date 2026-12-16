#!/usr/bin/env python3
"""Create only disposable payment/config fixtures for the test server."""
from pathlib import Path
import base64
import os

root = Path(__file__).resolve().parents[1]
image = root / 'module/images/payment/fixture-billing.png'
image.parent.mkdir(parents=True, exist_ok=True)
image.write_bytes(base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0OcAAAAASUVORK5CYII='))
config = Path(os.environ.get('RUNNER_TEMP', '/tmp')) / 'billing-config.php'
config.write_text("""<?php return [
 'dsn'=>'mysql:host=127.0.0.1;port=3306;dbname=internet_test;charset=utf8mb4',
 'db_user'=>'root','db_password'=>getenv('MKR_TEST_DB_PASSWORD') ?: '','origin'=>'http://localhost:4201',
 'secure_cookies'=>false,'admin_user_ids'=>[1],'admin_email'=>'admin@example.test',
 'dadata_token'=>'test-token','dadata_secret'=>'test-secret',
 'mail'=>['enabled'=>true,'transport'=>'mail','from'=>'fixture@example.test'],'qr_image'=>'images/payment/fixture-billing.png',
 'recipient'=>'Тестовый получатель'];
""")

# Run the address request against a local test double, with no paid requests.
router = root / 'module/private/router-installation.php'
source = router.read_text()
assert 'https://cleaner.dadata.ru/api/v1/clean/address' in source
source = source.replace('https://suggestions.dadata.ru/suggestions/api/4_1/rs/suggest/address', 'http://127.0.0.1:4202/suggest')
router.write_text(source.replace('https://cleaner.dadata.ru/api/v1/clean/address', 'http://127.0.0.1:4202/clean/address'))
