(() => {
  'use strict';
  const root = document.getElementById('router-installation');
  if (!root) return;
  const cabinet = !!document.getElementById('order-form');
  const money = n => new Intl.NumberFormat('ru-RU').format(n) + ' ₽';
  root.innerHTML = `
    <div class="installation-intro">
      <div><span class="installation-eyebrow">ДЛЯ ДОМА</span><h3>Роутер под ключ</h3></div>
      <svg viewBox="0 0 96 62" width="90" height="58" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2.6" aria-hidden="true">
        <path d="M12 38V12M84 38V12M26 17Q48 -4 70 17M33 24Q48 10 63 24M40 31Q48 24 56 31"/>
        <rect x="4" y="38" width="88" height="19" rx="6"/><path d="M14 47h2m7 0h2m7 0h2m23 0h19"/>
      </svg>
    </div>
    <p>Привезём роутер, установим и настроим. В пределах МКАД выезд входит в цену.</p>
    <fieldset class="installation-plans"><legend>Выберите подписку</legend>
      <label><input type="radio" name="installation_plan" value="lifetime" checked><span>Бессрочная<strong>14 000 ₽</strong><small>Без ежемесячных платежей</small></span></label>
      <label><input type="radio" name="installation_plan" value="monthly"><span>Помесячная<strong>11 000 ₽</strong><small>Ежемесячный платёж уточняется при заказе</small></span></label>
    </fieldset>
    <details><summary>Как рассчитывается выезд за МКАД</summary>
      <p>До 10 км — 1 500 ₽, свыше 10 и до 25 км — 3 000 ₽, свыше 25 и до 50 км — 4 500 ₽. Дальше добавляем по 100 ₽ за каждый километр сверх 50 км. Используем расстояние по прямой от МКАД по данным DaData, округлённое вверх.</p><p>Для КП Александровский в Красногорске выезд стоит 3 000 ₽, для КП Южные озёра в Чехове — 4 500 ₽. Эти цены фиксированы.</p>
    </details>
    <label class="installation-address">Адрес установки
      <input id="installation-address" type="text" maxlength="500" autocomplete="off" placeholder="Город, улица, дом, корпус" aria-describedby="installation-hint">
    </label>
    <button type="button" id="installation-moscow">Добавить Москву</button>
    <p class="installation-help" id="installation-hint">Укажите город или посёлок, улицу и дом без квартиры. Для проверки адреса используем DaData. Для посёлков с фиксированной ценой достаточно указать округ, название КП и адрес дома.</p>
    <button id="installation-calculate" type="button">Рассчитать стоимость</button>
    <div class="installation-result" id="installation-result" role="status" aria-live="polite" hidden></div>
    <label class="installation-confirm" hidden><input id="installation-confirm" type="checkbox"><span></span></label>
    <a id="installation-next" href="account.html#router" hidden>Оформить в личном кабинете →</a>`;
  const input = root.querySelector('#installation-address'), result = root.querySelector('#installation-result');
  const calculate = root.querySelector('#installation-calculate'), next = root.querySelector('#installation-next');
  const plan = () => root.querySelector('input[type=radio]:checked').value;
  const confirm = root.querySelector('#installation-confirm');
  confirm.onchange = () => root.dispatchEvent(new Event('quotechange'));
  const moscow = root.querySelector('#installation-moscow');
  let quote = null, revision = 0;
  moscow.onclick = () => {
    input.value = 'Москва, ' + input.value.trim();
    input.dispatchEvent(new Event('input'));
    input.focus();
  };
  function offerChoices(choices) {
    result.hidden = false;
    result.textContent = 'Выберите точный адрес для расчёта. Проверьте город, дом и корпус.';
    for (const address of choices) {
      const button = document.createElement('button');
      button.type = 'button'; button.className = 'installation-choice';
      button.textContent = address;
      button.onclick = () => {
        input.value = address; input.dispatchEvent(new Event('input'));
        calculate.focus(); calculate.click();
      };
      result.append(button);
    }
  }
  function show() {
    moscow.hidden = !!quote || /(?:^|[\s,])москва(?:[\s,]|$)/iu.test(input.value);
    confirm.parentElement.hidden = !cabinet || !quote?.community;
    if (!quote?.community) confirm.checked = false;
    else confirm.nextElementSibling.textContent = 'Подтверждаю адрес установки в посёлке «' + quote.community + '»';
    result.replaceChildren(); result.hidden = !quote; next.hidden = cabinet || !quote;
    if (quote) {
      const row = document.createElement('p'), fee = document.createElement('p'), sum = document.createElement('strong');
      row.textContent = quote.address;
      fee.textContent = (quote.community ? quote.community + ' · Фиксированный тариф' : quote.distance_km ? quote.distance_km + ' км за МКАД' : 'В пределах МКАД') + ' · Выезд ' + money(quote.travel_fee);
      sum.textContent = 'Итого с установкой ' + money(quote[plan()]);
      result.append(row, fee, sum);
      next.href = 'account.html#router-' + plan();
    }
    root.dispatchEvent(new Event('quotechange'));
  }
  input.addEventListener('input', () => { revision++; quote = null; show(); });
  input.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); calculate.click(); } });
  root.querySelectorAll('input[type=radio]').forEach(radio => radio.onchange = () => { if (quote) show(); });
  async function publicQuote(address) {
    const me = await fetch('api/account.php?action=me', { cache: 'no-store' }).then(r => r.json());
    const response = await fetch('api/account.php?action=router_quote', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf }, body: JSON.stringify({ address })
    });
    const data = await response.json();
    if (!response.ok) throw Error(data.error || 'Расчёт недоступен. Попробуйте позже.');
    return data;
  }
  let request = publicQuote;
  calculate.onclick = async () => {
    const id = ++revision;
    quote = null; show(); result.hidden = false; result.textContent = 'Проверяем адрес…'; calculate.disabled = true;
    try {
      const address = input.value.trim();
      if (!address) throw Error('Введите город, улицу и номер дома.');
      const data = await request(address);
      if (revision !== id) return;
      if (data.choices?.length) { offerChoices(data.choices); return; }
      if (!data.quote) throw Error('Уточните населённый пункт, дом и корпус.');
      quote = data.quote; show();
    } catch (error) {
      if (revision === id) { result.hidden = false; result.textContent = error.message; }
    } finally { calculate.disabled = false; }
  };
  window.MKRInstallation = {
    connect(fn) { request = fn; },
    restore(data) {
      if (!input.value && data) { quote = data; input.value = data.address; }
      if (location.hash === '#router-monthly') root.querySelector('[value=monthly]').checked = true;
      show();
    },
    selected() {
      if (!quote || (quote.community && !confirm.checked)) return null;
      return { purpose: 'router', plan: plan(), quote_id: quote.id, confirmed_community: quote.community };
    },
    clear() { revision++; quote = null; input.value = ''; show(); }
  };
})();
