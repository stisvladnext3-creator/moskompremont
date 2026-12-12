const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const base = process.env.MKR_TEST_SITE || 'http://localhost:4201';
const artifacts = process.env.MKR_TEST_ARTIFACTS || '/tmp/mkr-billing-artifacts';
const fixture = JSON.parse(fs.readFileSync(path.join(artifacts, 'billing-fixture.json')));
const digits = value => Number(value.replace(/[^0-9]/g, ''));

(async () => {
  const browser = await chromium.launch({ headless: true, ...(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {}), args: ['--no-sandbox'] });
  const errors = [];
  async function login(email, width) {
    const context = await browser.newContext({ viewport: { width, height: 1100 } });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    page.on('dialog', dialog => dialog.accept());
    await page.goto(base + '/account.html');
    await page.locator('#login-form [name=email]').fill(email);
    await page.locator('#login-form [name=password]').fill('fixture-only-password');
    await page.locator('#login-form button[type=submit]').click();
    await page.locator('#cabinet-section').waitFor({ state: 'visible' });
    return { context, page };
  }
  async function action(page, name, fn) {
    const response = page.waitForResponse(r => r.url().includes('action=' + name));
    await fn();
    const r = await response;
    assert.equal(r.status(), name === 'create_order' ? 201 : 200, await r.text());
    return r.json();
  }
  async function directory(page, fn) {
    const result = await action(page, 'admin_clients', fn);
    await page.waitForFunction(count => document.querySelectorAll('#admin-clients > article').length === count, result.users.length);
    return result;
  }
  async function fits(page) {
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'horizontal overflow');
  }
  try {
    const admin = await login('admin@example.test', 1280);
    const p = admin.page;
    await directory(p, () => p.locator('[data-admin-tab=clients]').click());
    for (const [key, count] of Object.entries(fixture.overview)) {
      if (['total_clients', 'monthly_clients', 'router_clients', 'both_clients', 'expiring_subscriptions', 'expired_subscriptions', 'estimated_monthly_revenue'].includes(key)) {
        assert.equal(digits(await p.locator('[data-metric="' + key + '"] strong').innerText()), count, key);
      }
    }
    let data = await directory(p, () => p.locator('#clients-router-filter').selectOption('both'));
    assert.equal(data.users.length, 2);
    data = await directory(p, () => p.locator('#clients-term-filter').selectOption('expired'));
    assert.equal(data.users.length, 0); // Expired client's resources are device links only.
    assert.equal(digits(await p.locator('[data-metric=total_clients] strong').innerText()), 7);
    data = await directory(p, () => p.locator('[data-metric=expired_subscriptions] button').click());
    assert.equal(data.users.length, 1);
    assert.equal(data.users[0].email, 'unspecified@example.test');
    assert.equal(await p.locator('#clients-term-filter').inputValue(), 'expired');
    assert(await p.locator('#admin-clients [data-expired=true]').count() > 0);
    data = await directory(p, () => p.locator('[data-metric=expiring_subscriptions] button').click());
    assert(data.users.some(x => x.email === 'alice@example.test'));
    assert(await p.locator('#admin-clients .client-expiring-note').count() > 0);
    await directory(p, () => p.locator('[data-metric=total_clients] button').click());
    await p.locator('#clients-query').fill('bob@example.test');
    data = await directory(p, () => p.locator('#clients-search button').click());
    assert.equal(data.users.length, 1);
    assert.equal(data.overview.total_clients, 7);
    await directory(p, () => p.locator('[data-metric=total_clients] button').click());
    await fits(p);
    await p.locator('#clients-overview').scrollIntoViewIfNeeded();
    await p.screenshot({ path: path.join(artifacts, 'clients-overview-desktop.png') });
    await p.setViewportSize({ width: 390, height: 1100 });
    await fits(p);
    await p.locator('#clients-overview').scrollIntoViewIfNeeded();
    await p.screenshot({ path: path.join(artifacts, 'clients-overview-mobile.png') });
    await p.setViewportSize({ width: 1280, height: 1100 });

    const client = await login('alice@example.test', 390);
    const c = client.page;
    await c.locator('[data-client-tab=payments]').click();
    await c.locator('#order-purpose option[value=renew]:not([disabled])').waitFor({ state: 'attached' });
    await c.locator('#order-purpose').selectOption('renew');
    assert(await c.locator('#order-renewal-subscriptions input[value="' + fixture.alice_lifetime + '"]').isDisabled());
    assert(await c.locator('#order-submit').isDisabled());
    await c.locator('#renewals-select-all').click();
    assert.equal(await c.locator('#order-renewal-subscriptions input:checked').count(), 3);
    await c.locator('#renewals-clear').click();
    assert.equal(await c.locator('#order-renewal-subscriptions input:checked').count(), 0);
    for (const id of fixture.alice_ids) await c.locator('#order-renewal-subscriptions input[value="' + id + '"]').check();
    await c.locator('#order-months').selectOption('2');
    assert.equal(digits((await c.locator('#order-total').innerText()).split(' за ')[0]), 700);
    assert((await c.locator('#order-pricing-basis').innerText()).includes('Ключи роутеров не учитываются'));
    assert(await c.locator('#order-devices-label').isHidden());
    assert(!(await c.locator('#order-submit').isDisabled()));
    await fits(c);
    await c.locator('#order-form').scrollIntoViewIfNeeded();
    await c.screenshot({ path: path.join(artifacts, 'batch-renewal-mobile.png') });
    const order = await action(c, 'create_order', () => c.locator('#order-submit').click());
    assert.equal(order.amount, 700);
    assert.equal(order.pricing_device_count, 4);
    assert.deepEqual(order.renewal_subscription_ids, fixture.alice_ids.slice().sort((a, b) => a - b));
    const card = c.locator('[data-order-id="' + order.id + '"]');
    await card.waitFor();
    assert.equal(await card.locator('.renewal-order-items li').count(), 2);
    await card.locator('form input').fill('12:40, browser fixture');
    await action(c, 'submit_payment', () => card.getByRole('button', { name: /Я оплатил/ }).click());
    await p.locator('[data-admin-tab=payments]').click();
    const adminCard = p.locator('[data-order-id="' + order.id + '"]');
    await adminCard.waitFor();
    assert.equal(await adminCard.locator('.renewal-order-items li').count(), 2);
    const approved = await action(p, 'review_order', () => adminCard.getByRole('button', { name: 'Подтвердить оплату и продлить', exact: true }).click());
    assert.equal(approved.renewed, true);
    await action(c, 'orders', () => c.locator('#refresh-orders').click());
    await c.waitForFunction(id => Array.from(document.querySelectorAll('[data-order-id="' + id + '"] .renewal-order-items li')).every(li => li.textContent.includes('продлена до')), order.id);
    assert.equal(await card.locator('.renewal-order-items li').count(), 2);
    await fits(c);
    await c.locator('#logout-button').click();
    await c.locator('#auth-section').waitFor({ state: 'visible' });
    assert.equal(await c.locator('#order-renewal-subscriptions input').count(), 0);
    assert.deepEqual(errors, []);
    console.log('PASS browser: all metrics, combined/global filters, expiry badges, 390px/1280px layout, multi-select/clear, lifetime exclusion, exact 700 RUB quote, payment submission, admin confirmation, both dates and logout privacy.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
