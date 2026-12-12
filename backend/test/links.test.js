// Ссылки с QR: свои заголовок и картинка для превью, UTM, цель, счётчик переходов.
const test = require('node:test');
const assert = require('node:assert');
const { startServer, sampleTea } = require('./helpers');

const BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';

test('Ссылки и QR', async (t) => {
  const s = await startServer();
  t.after(() => s.stop());
  const go = (code, ua = BROWSER) => fetch(`${s.base}/go/l/${code}`, { redirect: 'manual', headers: { 'User-Agent': ua } });

  await s.api('POST', '/teas', { key: true, body: sampleTea({ slug: 'lun-czin', shortDescription: '<p>Весенний зелёный чай</p>' }) });

  await t.test('без ключа админки ссылки не видны и не создаются', async () => {
    assert.equal((await s.api('GET', '/admin/links')).status, 401);
    assert.equal((await s.api('POST', '/admin/links', { body: { name: 'x' } })).status, 401);
  });

  let code;
  await t.test('новая ссылка без адреса получает случайный код и ведёт на главную', async () => {
    const r = await s.api('POST', '/admin/links', { key: true, body: { name: 'Листовка', isNew: true } });
    assert.equal(r.status, 201);
    code = r.body.id;
    assert.match(code, /^[a-z2-9]{5}$/);
    assert.ok(r.body.url.endsWith(`/l/${code}`));
    assert.equal(new URL(r.body.destination).pathname, '/');
    assert.equal(new URL(r.body.destination).searchParams.get('utm_campaign'), code, 'campaign по умолчанию — код ссылки');
  });

  await t.test('ссылка на чай: превью по умолчанию берётся из чая, UTM подставляются', async () => {
    const r = await s.api('POST', '/admin/links', { key: true, body: {
      id: 'vesna', isNew: true, target: { type: 'tea', id: 'longjing' },
      utm: { source: 'vk', medium: 'post', campaign: '' },
    } });
    assert.equal(r.status, 201);
    assert.equal(r.body.preview.title, 'Лун Цзин');
    assert.equal(r.body.preview.description, 'Весенний зелёный чай');
    const d = new URL(r.body.destination);
    assert.equal(d.pathname, '/tea/lun-czin');
    assert.equal(d.searchParams.get('utm_source'), 'vk');
    assert.equal(d.searchParams.get('utm_medium'), 'post');
    assert.equal(d.searchParams.get('utm_campaign'), 'vesna');
  });

  await t.test('занятый адрес не даётся второй раз', async () => {
    const r = await s.api('POST', '/admin/links', { key: true, body: { id: 'vesna', isNew: true } });
    assert.equal(r.status, 400);
  });

  await t.test('свои заголовок и описание попадают в превью страницы ссылки', async () => {
    await s.api('POST', '/admin/links', { key: true, body: { id: 'vesna', title: 'Весенний чай со скидкой <10%>', description: 'Только в декабре' } });
    const r = await go('vesna', 'TelegramBot (like TwitterBot)');
    assert.equal(r.status, 200);
    const html = await r.text();
    assert.ok(html.includes('<meta property="og:title" content="Весенний чай со скидкой &lt;10%&gt;">'), 'заголовок экранирован');
    assert.ok(html.includes('og:description" content="Только в декабре"'));
    assert.ok(html.includes('/tea/lun-czin?utm_source=vk'), 'на странице есть переход на цель');
  });

  await t.test('переходы людей считаются, сборщики превью — нет', async () => {
    await go('vesna'); await go('vesna'); await go('vesna', 'WhatsApp/2.23');
    const list = (await s.api('GET', '/admin/links', { key: true })).body.links;
    const l = list.find((x) => x.id === 'vesna');
    assert.equal(l.clicks, 2);
    assert.equal(l.clicks7, 2);
  });

  await t.test('выключенная и несуществующая ссылки ведут на главную', async () => {
    await s.api('POST', '/admin/links', { key: true, body: { id: code, active: false } });
    const off = await go(code);
    assert.equal(off.status, 302);
    assert.equal(off.headers.get('location'), '/');
    assert.equal((await go('net-takoy')).status, 302);
  });

  await t.test('своя ссылка: только https:// или адрес на сайте, javascript: не пройдёт', async () => {
    const bad = await s.api('POST', '/admin/links', { key: true, body: { isNew: true, target: { type: 'url', url: 'javascript:alert(1)' } } });
    assert.equal(bad.status, 400);
    const ok = await s.api('POST', '/admin/links', { key: true, body: { isNew: true, target: { type: 'url', url: '/about.html' } } });
    assert.equal(new URL(ok.body.destination).pathname, '/about.html');
  });

  await t.test('удалённый чай: ссылка не ломается, ведёт в каталог', async () => {
    await s.api('DELETE', '/teas/longjing', { key: true });
    const l = (await s.api('GET', '/admin/links', { key: true })).body.links.find((x) => x.id === 'vesna');
    assert.equal(l.targetOk, false);
    assert.equal(new URL(l.destination).pathname, '/catalog.html');
  });

  await t.test('удаление ссылки', async () => {
    assert.equal((await s.api('DELETE', '/admin/links/vesna', { key: true })).status, 204);
    assert.equal((await s.api('DELETE', '/admin/links/vesna', { key: true })).status, 404);
  });
});
