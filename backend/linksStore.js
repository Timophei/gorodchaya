// Ссылки с QR (админка → «Настройки» → «Ссылки и QR»).
// Каждая ссылка — короткий адрес /l/<код> со своим заголовком, описанием и
// картинкой для превью в мессенджерах, своими UTM-метками и целью: главная,
// каталог, категория, чай или любая ссылка. Переходы считаются здесь же.
// Хранение — как у остальных: JSON-файл, атомарная перезапись через tmp+rename.
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const DATA_DIR = process.env.DATA_DIR || path.join(__dirname, 'data');
const LINKS_PATH = process.env.LINKS_STORE_PATH || path.join(DATA_DIR, 'links.json');

const CODE_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
// Без похожих символов (0/o, 1/l/i) — код могут переписывать руками с листовки.
const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
const DAYS_KEPT = 90;

function load() {
  try {
    const raw = JSON.parse(fs.readFileSync(LINKS_PATH, 'utf8'));
    return { links: Array.isArray(raw.links) ? raw.links : [] };
  } catch {
    return { links: [] };
  }
}

let state = load();

function persist() {
  fs.mkdirSync(path.dirname(LINKS_PATH), { recursive: true });
  const tmp = `${LINKS_PATH}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(state, null, 2));
  fs.renameSync(tmp, LINKS_PATH);
}

// Переходы пишем на диск не на каждый клик, а раз в пару секунд.
let clickTimer = null;
function persistSoon() {
  if (clickTimer) return;
  clickTimer = setTimeout(() => { clickTimer = null; try { persist(); } catch (e) { console.error('links:', e.message); } }, 2000);
  clickTimer.unref();
}

function getAll() { return state.links; }
function get(id) { return state.links.find((l) => l.id === String(id || '').toLowerCase()) || null; }

function newCode() {
  for (;;) {
    let s = '';
    const bytes = crypto.randomBytes(5);
    for (const b of bytes) s += CODE_ALPHABET[b % CODE_ALPHABET.length];
    if (!get(s)) return s;
  }
}

function upsert(id, patch) {
  const now = new Date().toISOString();
  let link = get(id);
  if (!link) {
    link = {
      id, name: '', title: '', description: '', imageUrl: null,
      target: { type: 'home' }, utm: {}, active: true,
      clicks: 0, clicksByDay: {}, lastClickAt: null, createdAt: now,
    };
    state.links.unshift(link);
  }
  Object.assign(link, patch, { updatedAt: now });
  persist();
  return link;
}

function remove(id) {
  const before = state.links.length;
  state.links = state.links.filter((l) => l.id !== id);
  if (state.links.length !== before) { persist(); return true; }
  return false;
}

function registerClick(link) {
  const day = new Date().toISOString().slice(0, 10);
  link.clicks = (link.clicks || 0) + 1;
  link.lastClickAt = new Date().toISOString();
  const byDay = link.clicksByDay || {};
  byDay[day] = (byDay[day] || 0) + 1;
  const keep = Object.keys(byDay).sort().slice(-DAYS_KEPT);
  link.clicksByDay = Object.fromEntries(keep.map((k) => [k, byDay[k]]));
  persistSoon();
}

function clicksLastDays(link, days) {
  const from = new Date(Date.now() - (days - 1) * 86400000).toISOString().slice(0, 10);
  return Object.entries(link.clicksByDay || {}).reduce((n, [d, c]) => (d >= from ? n + c : n), 0);
}

module.exports = { getAll, get, upsert, remove, newCode, registerClick, clicksLastDays, CODE_RE, LINKS_PATH };
