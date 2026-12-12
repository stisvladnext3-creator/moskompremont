#!/usr/bin/env python3
"""Exercise the real PHP API and a disposable MySQL/MariaDB database, never production."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
from pathlib import Path
import calendar
import http.cookiejar
import json
import os
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
BASE = os.environ.get('MKR_TEST_SITE', 'http://localhost:4201')
DB = os.environ.get('MKR_TEST_DB', '')
PASSWORD = 'fixture-only-password'
DOCKER = ['env', '-u', 'DOCKER_HOST', '-u', 'DOCKER_CONTEXT', '-u', 'DOCKER_TLS',
          '-u', 'DOCKER_TLS_VERIFY', '-u', 'DOCKER_CERT_PATH', 'docker']


def sql(statement, output=False):
    cmd = (DOCKER + ['exec', '-i', DB, 'mariadb', '-uroot', '-N', '-B', 'internet_test']
           if DB else ['mysql', '-h127.0.0.1', '-uroot', '-N', '-B', 'internet_test'])
    result = subprocess.run(cmd, input=statement.encode(), capture_output=True, check=True,
                            env=os.environ | {'MYSQL_PWD': os.environ.get('MKR_TEST_DB_PASSWORD', '')})
    return result.stdout.decode().strip() if output else None


class Client:
    def __init__(self):
        self.csrf = ''
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.call('me')

    def call(self, action, body=None, expected=200, **params):
        query = urllib.parse.urlencode({'action': action, **params})
        request = urllib.request.Request(BASE + '/api/account.php?' + query,
            None if body is None else json.dumps(body).encode(),
            {'Origin': BASE, **({'Content-Type': 'application/json',
             'X-CSRF-Token': self.csrf} if body is not None else {})})
        try:
            with self.opener.open(request, timeout=30) as response:
                status, result = response.status, json.load(response)
        except urllib.error.HTTPError as error:
            status, result = error.code, json.load(error)
        self.csrf = result.get('csrf', self.csrf)
        assert status in (expected if isinstance(expected, tuple) else (expected,)), (action, status, result)
        return result

    def register(self, email):
        return self.call('register', {'first_name': email.split('@')[0].capitalize(),
            'last_name': 'Тест', 'email': email, 'telegram': '+79990001111',
            'password': PASSWORD}, 201)['user']['id']


def utc(value):
    return value.astimezone(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def parse(value):
    return datetime.strptime(value, '%Y-%m-%d %H:%M:%S').replace(tzinfo=timezone.utc)


def plus_months(value, months):
    local = value.astimezone(timezone(timedelta(hours=3)))
    month = local.year * 12 + local.month - 1 + months
    year, m0 = divmod(month, 12)
    return local.replace(year=year, month=m0 + 1,
                         day=min(local.day, calendar.monthrange(year, m0 + 1)[1])).astimezone(timezone.utc)


for _ in range(60):
    try:
        sql('SELECT 1;')
        break
    except subprocess.CalledProcessError:
        time.sleep(1)
else:
    raise AssertionError('Test database did not become ready')
schema = (ROOT / 'module/private/schema.sql').read_text()
sql(schema)
migration = (ROOT / 'module/private/migrations/012-batch-renewals.sql').read_text()
sql(migration)
sql(migration)

admin = Client()
assert admin.register('admin@example.test') == 1
people = {}
for name in ['alice', 'bob', 'carol', 'dana', 'routeronly', 'unspecified', 'removed']:
    c = Client()
    people[name] = (c, c.register(name + '@example.test'))
alice, aid = people['alice']
bob, bid = people['bob']
carol, cid = people['carol']
dana, did = people['dana']
now = datetime.now(timezone.utc).replace(microsecond=0)
catalog = {
    'alice': [('A_ACTIVE', 40), ('A_SOON', 3), ('A_EXPIRED', -2), ('A_LIFE', 'life')],
    'bob': [('B_MONTHLY', 90)],
    'carol': [('C_ACTIVE', 40), ('C_LIFE', 'life')],
    'dana': [('D_ACTIVE', 50), ('D_SOON', 2), ('D_LIFE', 'life')],
    'unspecified': [('E_UNSPECIFIED', None)],
}
names = [name for subs in catalog.values() for name, _ in subs] + ['UNASSIGNED']
admin.call('import_subscriptions', {'csv': 'name,url\n' + ''.join(
    name + ',https://fixture.example/sub/' + name + '\n' for name in names)})
subs = {}
for person, resources in catalog.items():
    client, uid = people[person]
    client.call('claim_subscriptions', {'names': ', '.join(n for n, _ in resources)})
    for sub in client.call('subscriptions')['subscriptions']:
        subs[sub['name']] = int(sub['id'])
    for name, duration in resources:
        if duration is not None:
            admin.call('admin_subscription_term_save', {'id': subs[name], 'user_id': uid,
                **({'mode': 'lifetime'} if duration == 'life' else
                   {'mode': 'until', 'expires_at': utc(now + timedelta(days=duration))})})
unassigned = int(sql("SELECT id FROM internet_subscriptions WHERE name='UNASSIGNED'", True))
admin.call('admin_subscription_term_save', {'id': unassigned, 'user_id': None,
    'mode': 'until', 'expires_at': utc(now + timedelta(days=1))})
for person, count in [('alice', 2), ('bob', 3), ('routeronly', 1)]:
    for i in range(count):
        admin.call('admin_assign_router_key', {'user_id': people[person][1],
            'label': person + '-router-' + str(i), 'key_format': 'connection',
            'key_value': f'vless://11111111-1111-4111-8111-{people[person][1]:06d}{i:06d}@fixture.example:443?encryption=none&type=tcp'})
admin.call('admin_account_delete', {'id': people['removed'][1], 'resources': 'release'})

directory = admin.call('admin_clients')
summary = directory['overview']
expected = {'total_clients': 7, 'monthly_clients': 4, 'router_clients': 3,
            'both_clients': 2, 'active_monthly_subscriptions': 6,
            'expiring_subscriptions': 2, 'expired_subscriptions': 1,
            'estimated_monthly_revenue': 1225}
assert all(summary[k] == v for k, v in expected.items()), summary
assert directory['total'] == 7
assert {x['name'] for x in summary['expiring_preview']} == {'A_SOON', 'D_SOON'}
assert {x['name'] for x in summary['expired_preview']} == {'A_EXPIRED'}
assert 'https://' not in json.dumps(summary)
for params, ids in [({'terms': 'expired'}, {aid}), ({'terms': 'expiring'}, {aid, did}),
                    ({'router_keys': 'both'}, {aid, bid}),
                    ({'router_keys': 'both', 'terms': 'expired'}, {aid}),
                    ({'q': 'bob@example.test', 'terms': 'fixed'}, {bid})]:
    result = admin.call('admin_clients', **params)
    assert {int(x['id']) for x in result['users']} == ids, (params, result)
    assert result['overview']['total_clients'] == 7
admin.call('admin_clients', expected=400, terms='invalid')
alice.call('admin_clients', expected=403)
# Summary and total are global even beyond the first 100 rows.
for i in range(101):
    sql("INSERT INTO internet_users(first_name,last_name,email,telegram,password_hash) "
        "SELECT 'Bulk','Тест','bulk-" + str(i) + "@example.test','+79990001111',password_hash FROM internet_users WHERE id=1")
page = admin.call('admin_clients', offset=100)
assert len(page['users']) == 8 and page['total'] == page['overview']['total_clients'] == 108
sql("DELETE FROM internet_users WHERE email LIKE 'bulk-%@example.test'")
assert alice.call('orders')['pricing']['unit_price'] == 175
assert bob.call('orders')['pricing']['unit_price'] == 250  # Three router keys do not give a discount.
assert carol.call('orders')['pricing']['unit_price'] == 225
assert dana.call('orders')['pricing']['unit_price'] == 200
print('PASS: live directory totals, global forecast 1225 RUB, expiry lists, combined filters, deleted/unassigned resources, pagination and all four price tiers.', flush=True)

base = {'purpose': 'renew', 'plan': 'monthly', 'devices': 1, 'months': 1}
for change, status in [({'renewal_subscription_ids': []}, 400),
    ({'renewal_subscription_ids': [subs['A_ACTIVE']] * 2}, 400),
    ({'renewal_subscription_ids': [str(subs['A_ACTIVE'])]}, 400),
    ({'renewal_subscription_ids': 'invalid'}, 400),
    ({'renewal_subscription_ids': [subs['B_MONTHLY']]}, 409),
    ({'renewal_subscription_ids': [subs['A_LIFE']]}, 409),
    ({'renewal_subscription_ids': [subs['A_ACTIVE']], 'months': 13}, 400),
    ({'renewal_subscription_ids': [subs['A_ACTIVE']], 'months': 0}, 400),
    ({'renewal_subscription_ids': [subs['A_ACTIVE']], 'plan': 'lifetime'}, 400),
    ({'renewal_subscription_ids': list(range(1, 102))}, 400),
    ({'renewal_subscription_ids': [subs['A_ACTIVE']], 'renewal_subscription_id': subs['A_SOON']}, 400)]:
    alice.call('create_order', base | change, status)

# Without 012, existing single-subscription renewals still work, while a batch fails cleanly.
sql('DROP TABLE internet_order_renewal_items')
assert alice.call('orders')['batch_renewals_ready'] is False
alice.call('create_order', base | {'renewal_subscription_ids': [subs['A_ACTIVE'], subs['A_SOON']]}, 503)
legacy = bob.call('create_order', base | {'renewal_subscription_id': subs['B_MONTHLY'], 'devices': 20}, 201)
assert legacy['amount'] == 250
bob.call('submit_payment', {'id': legacy['id'], 'reference': '12:30, fixture'})
admin.call('review_order', {'id': legacy['id'], 'status': 'paid'})
sql(migration)
sql(migration)
assert bob.call('orders')['orders'][0]['renewal']['items'][0]['applied_at']
# A genuine old order keeps its original amount/months and uses the legacy header.
old_id = 'e' * 32
sql(f"INSERT INTO internet_orders(id,user_id,plan,devices,amount,status) VALUES ('{old_id}',{bid},'monthly',4,1000,'submitted');"
    f"INSERT INTO internet_order_terms(order_id,months) VALUES ('{old_id}',1);"
    f"INSERT INTO internet_order_renewals(order_id,subscription_id,subscription_name) VALUES ('{old_id}',{subs['B_MONTHLY']},'B_MONTHLY')")
admin.call('review_order', {'id': old_id, 'status': 'paid'})
assert sql(f"SELECT amount FROM internet_orders WHERE id='{old_id}'", True) == '1000'
print('PASS: ownership, lifetime/duplicate/type/month validation, missing-migration fallback, legacy requests and pre-update paid-order history.', flush=True)

before = {s['name']: s for s in alice.call('subscriptions')['subscriptions']}
order = alice.call('create_order', base | {'renewal_subscription_ids': [subs['A_ACTIVE'], subs['A_EXPIRED']],
    'months': 2, 'devices': 999, 'amount': 1}, 201)
assert order['amount'] == 700 and order['unit_price'] == 175 and order['pricing_device_count'] == 4
assert {s['name']: s['expires_at'] for s in alice.call('subscriptions')['subscriptions']} == {n: s['expires_at'] for n, s in before.items()}
history = next(x for x in alice.call('orders')['orders'] if x['id'] == order['id'])
assert int(history['devices']) == len(history['renewal']['items']) == 2
alice.call('submit_payment', {'id': order['id'], 'reference': '12:30, fixture'})
notice = sql("SELECT body FROM internet_admin_events WHERE event_key='payment:" + order['id'] + "'", True)
assert 'A_ACTIVE' in notice and 'A_EXPIRED' in notice and '700' in notice
alice.call('review_order', {'id': order['id'], 'status': 'paid'}, 403)
confirmed_at = datetime.now(timezone.utc).replace(microsecond=0)
assert admin.call('review_order', {'id': order['id'], 'status': 'paid'})['renewed'] is True
after = {s['name']: s for s in alice.call('subscriptions')['subscriptions']}
assert parse(after['A_ACTIVE']['expires_at']) == plus_months(parse(before['A_ACTIVE']['expires_at']), 2)
expired_end = parse(after['A_EXPIRED']['expires_at'])
assert plus_months(confirmed_at, 2) <= expired_end <= plus_months(confirmed_at + timedelta(seconds=10), 2)
assert after['A_SOON']['expires_at'] == before['A_SOON']['expires_at']
assert after['A_LIFE']['term_kind'] == 'lifetime'
assert sql("SELECT COUNT(*) FROM internet_order_renewal_items WHERE order_id='" + order['id'] + "' AND applied_at IS NOT NULL", True) == '2'
assert sql("SELECT COUNT(*) FROM internet_client_notifications WHERE event_key='subscription-renewed:" + order['id'] + "'", True) == '1'
admin.call('review_order', {'id': order['id'], 'status': 'paid'}, 409)
assert {s['name']: s['expires_at'] for s in alice.call('subscriptions')['subscriptions']} == {n: s['expires_at'] for n, s in after.items()}

# Removing any chosen resource stops the whole payment confirmation, including the valid first item.
dana_before = {s['name']: s for s in dana.call('subscriptions')['subscriptions']}
broken = dana.call('create_order', base | {'renewal_subscription_ids': [subs['D_ACTIVE'], subs['D_SOON']]}, 201)
dana.call('submit_payment', {'id': broken['id'], 'reference': '12:31, fixture'})
admin.call('admin_delete_subscription', {'id': subs['D_SOON'], 'user_id': did})
admin.call('review_order', {'id': broken['id'], 'status': 'paid'}, 409)
assert next(s for s in dana.call('subscriptions')['subscriptions'] if s['name'] == 'D_ACTIVE')['expires_at'] == dana_before['D_ACTIVE']['expires_at']
assert sql("SELECT status FROM internet_orders WHERE id='" + broken['id'] + "'", True) == 'submitted'
admin.call('review_order', {'id': broken['id'], 'status': 'rejected'})
print('PASS: authoritative batch total, no early date changes, own end dates, active/expired bases, one notice, retry protection and atomic refusal after deletion.', flush=True)

# Parallel admin sessions must grant the term once. Price stays fixed even if the discount tier changes.
admin.call('import_subscriptions', {'csv': 'name,url\nC_SECOND,https://fixture.example/sub/C_SECOND\nC_THIRD,https://fixture.example/sub/C_THIRD\nE_EXPIRED,https://fixture.example/sub/E_EXPIRED\n'})
carol.call('claim_subscriptions', {'names': 'C_SECOND'})
second = next(s for s in carol.call('subscriptions')['subscriptions'] if s['name'] == 'C_SECOND')
admin.call('admin_subscription_term_save', {'id': int(second['id']), 'user_id': cid, 'mode': 'until', 'expires_at': utc(now + timedelta(days=45))})
concurrent = carol.call('create_order', base | {'renewal_subscription_ids': [subs['C_ACTIVE'], int(second['id'])]}, 201)
assert concurrent['amount'] == 400 and concurrent['pricing_device_count'] == 3
carol.call('claim_subscriptions', {'names': 'C_THIRD'})
assert carol.call('orders')['pricing']['unit_price'] == 175
carol.call('submit_payment', {'id': concurrent['id'], 'reference': '12:32, fixture'})
admin2 = Client()
admin2.call('login', {'email': 'admin@example.test', 'password': PASSWORD})
def confirm(client):
    return client.call('review_order', {'id': concurrent['id'], 'status': 'paid'}, (200, 409))
with ThreadPoolExecutor(max_workers=2) as pool:
    results = list(pool.map(confirm, [admin, admin2]))
assert sum(bool(r.get('renewed')) for r in results) == 1
paid = next(x for x in carol.call('orders')['orders'] if x['id'] == concurrent['id'])
assert int(paid['amount']) == 400 and all(int(x['unit_price']) == 200 for x in paid['renewal']['items'])
assert sql("SELECT COUNT(*) FROM internet_order_subscriptions WHERE order_id='" + concurrent['id'] + "'", True) == '2'
# Leave an expired resource for the browser filter checks.
empty, eid = people['unspecified']
empty.call('claim_subscriptions', {'names': 'E_EXPIRED'})
expired_id = int(next(s for s in empty.call('subscriptions')['subscriptions'] if s['name'] == 'E_EXPIRED')['id'])
admin.call('admin_subscription_term_save', {'id': expired_id, 'user_id': eid, 'mode': 'until', 'expires_at': utc(now - timedelta(days=1))})
artifacts = Path(os.environ.get('MKR_TEST_ARTIFACTS', '/tmp/mkr-billing-artifacts'))
artifacts.mkdir(parents=True, exist_ok=True)
(artifacts / 'billing-fixture.json').write_text(json.dumps({'overview': admin.call('admin_clients')['overview'],
    'alice_ids': [subs['A_ACTIVE'], subs['A_SOON']], 'alice_lifetime': subs['A_LIFE']}, ensure_ascii=False))
print('PASS: two concurrent confirmations grant once; invoice retains the original calculator price; fixture ready for real-browser verification.', flush=True)
