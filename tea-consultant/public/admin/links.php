<?php

declare(strict_types=1);

/**
 * «Настройки» → «Ссылки и QR» (?tab=settings&sec=links, &id=<код>, &new=1).
 * Короткие ссылки /l/<код>: своё превью в мессенджерах (заголовок, описание,
 * картинка), UTM-метки, цель (главная, каталог, категория, чай, любая ссылка),
 * QR в PNG/SVG и счётчик переходов. Данные — в бэкенде (data/links.json).
 * Подключается из index.php.
 */

const LINK_TARGET_LABELS = [
    'home' => 'Главная',
    'catalog' => 'Каталог',
    'category' => 'Категория',
    'tea' => 'Чай',
    'url' => 'Другая ссылка',
];
const LINK_UTM_FIELDS = [
    'source' => ['Источник (utm_source)', 'vk, telegram, листовка'],
    'medium' => ['Канал (utm_medium)', 'qr, post, offline'],
    'campaign' => ['Кампания (utm_campaign)', ''],
    'content' => ['Вариант (utm_content)', 'например, место на листовке'],
];

/** @return array{list: array, link: ?array, isNew: bool, targets: ?array, errors: array, flash: ?string, apiError: ?string, form: ?array} */
function linksHandle(): array
{
    $state = ['list' => [], 'link' => null, 'isNew' => false, 'targets' => null, 'errors' => [], 'flash' => null, 'apiError' => null, 'form' => null];
    $id = isset($_GET['id']) && is_string($_GET['id']) && preg_match('/^[a-z0-9-]{1,40}$/', $_GET['id']) ? $_GET['id'] : null;
    $base = '?tab=settings&sec=links';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!productsSameOrigin()) {
            http_response_code(403);
            exit('Запрос отклонён: отправлен не со страницы админки.');
        }
        $p = $_POST;
        $action = (string) ($p['action'] ?? '');
        if ($action === 'save') {
            $type = array_key_exists((string) ($p['target_type'] ?? ''), LINK_TARGET_LABELS) ? (string) $p['target_type'] : 'home';
            $target = ['type' => $type];
            if ($type === 'tea') { $target['id'] = (string) ($p['target_tea'] ?? ''); }
            if ($type === 'category') { $target['id'] = (string) ($p['target_category'] ?? ''); }
            if ($type === 'url') { $target['url'] = trim((string) ($p['target_url'] ?? '')); }
            $utm = [];
            foreach (array_keys(LINK_UTM_FIELDS) as $k) { $utm[$k] = trim((string) ($p['utm_' . $k] ?? '')); }
            $body = [
                'name' => trim((string) ($p['name'] ?? '')),
                'title' => trim((string) ($p['title'] ?? '')),
                'description' => trim((string) ($p['description'] ?? '')),
                'active' => isset($p['active']),
                'target' => $target,
                'utm' => $utm,
            ];
            if (isset($p['image_reset'])) { $body['imageUrl'] = null; }
            if ($id !== null) {
                $body['id'] = $id;
            } else {
                $body['isNew'] = true;
                $code = strtolower(trim((string) ($p['code'] ?? '')));
                if ($code !== '') { $body['id'] = $code; }
            }
            $r = ordersApiRequest('POST', '/admin/links', $body);
            if ($r['ok'] && is_array($r['data'])) {
                $saved = (string) $r['data']['id'];
                $extra = '';
                $f = $_FILES['image'] ?? null;
                if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !isset($p['image_reset'])) {
                    $info = @getimagesize($f['tmp_name']);
                    $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
                    $up = in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
                        ? productsApiRaw('/admin/links/' . rawurlencode($saved) . '/image', $mime, (string) file_get_contents($f['tmp_name']))
                        : ['ok' => false];
                    if (!$up['ok']) { $extra = '&imgfail=1'; }
                }
                header('Location: ' . $base . '&id=' . rawurlencode($saved) . '&saved=1' . $extra);
                exit;
            }
            $state['errors'] = settingsErrors($r);
            $state['form'] = $body + ['code' => (string) ($p['code'] ?? '')];
        } elseif ($action === 'delete' && $id !== null) {
            $r = ordersApiRequest('DELETE', '/admin/links/' . rawurlencode($id));
            if ($r['ok']) {
                header('Location: ' . $base . '&deleted=1');
                exit;
            }
            $state['errors'] = [(string) ($r['error'] ?? 'Не удалось удалить')];
        }
    }

    if (isset($_GET['saved'])) { $state['flash'] = 'Сохранено.'; }
    if (isset($_GET['deleted'])) { $state['flash'] = 'Ссылка удалена. Если её QR где-то напечатан, он теперь ведёт на главную.'; }
    if (isset($_GET['imgfail'])) { $state['errors'][] = 'Ссылка сохранена, а картинка — нет: нужна JPEG, PNG или WebP.'; }

    $all = ordersApiRequest('GET', '/admin/links');
    if (!$all['ok'] || !is_array($all['data'])) {
        $state['apiError'] = $all['error'] ?? 'Не удалось получить ссылки';
        return $state;
    }
    $state['list'] = $all['data']['links'] ?? [];
    if ($id !== null) {
        foreach ($state['list'] as $l) {
            if (($l['id'] ?? '') === $id) { $state['link'] = $l; }
        }
        if ($state['link'] === null) { $state['apiError'] = 'Такой ссылки нет.'; return $state; }
    } elseif (isset($_GET['new']) || $state['form'] !== null) {
        $state['isNew'] = true;
    }
    if ($state['link'] !== null || $state['isNew']) {
        $t = ordersApiRequest('GET', '/admin/links/targets');
        $state['targets'] = $t['ok'] && is_array($t['data']) ? $t['data'] : ['teas' => [], 'categories' => [], 'home' => [], 'catalog' => []];
    }
    return $state;
}

function linksImg(?string $u): string
{
    if (!$u) { return ''; }
    return preg_match('#^https?://#i', $u) ? $u : '/' . ltrim($u, '/');
}

function linksClicksWord(int $n): string
{
    $m10 = $n % 10; $m100 = $n % 100;
    if ($m10 === 1 && $m100 !== 11) { return 'переход'; }
    if ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14)) { return 'перехода'; }
    return 'переходов';
}

function linksRender(array $state): void
{
    if ($state['flash']) { echo '<div class="flash">' . esc($state['flash']) . '</div>'; }
    foreach ($state['errors'] as $e) { echo '<div class="api-error">' . esc($e) . '</div>'; }
    if ($state['apiError']) {
        echo '<div class="api-error">' . esc($state['apiError']) . '</div><a class="back-link" href="?tab=settings&sec=links">← ко всем ссылкам</a>';
        return;
    }
    if ($state['link'] !== null || $state['isNew']) {
        linksRenderForm($state);
        return;
    }
    $list = $state['list'];
    ?>
    <div class="cat-toolbar">
      <a class="btn" href="?tab=settings&sec=links&new=1">+ Новая ссылка</a>
      <span class="set-hint" style="margin:0">Короткая ссылка со своим превью в мессенджерах, UTM-метками и QR. Ведёт на главную, в каталог, категорию, чай или куда угодно.</span>
    </div>
    <?php if (!$list): ?>
      <div class="set-card"><p class="set-hint" style="margin:0">Ссылок пока нет. Например: QR для листовки в чайной, ссылка для поста ВКонтакте, для визитки.</p></div>
    <?php else: ?>
      <div class="cat-list">
        <?php foreach ($list as $l):
            $clicks = (int) ($l['clicks'] ?? 0);
            $img = linksImg($l['preview']['imageUrl'] ?? null); ?>
          <div class="cat-row lk-row <?= empty($l['active']) ? 'off' : '' ?>">
            <a class="prod-thumb" href="?tab=settings&sec=links&id=<?= esc(rawurlencode((string) $l['id'])) ?>" style="<?= $img ? "background-image:url('" . esc($img) . "')" : '' ?>"></a>
            <a class="cat-main lk-main" href="?tab=settings&sec=links&id=<?= esc(rawurlencode((string) $l['id'])) ?>">
              <b><?= esc(($l['name'] ?? '') !== '' ? $l['name'] : ($l['preview']['title'] ?? $l['id'])) ?></b>
              <span class="set-hint">→ <?= esc($l['targetLabel'] ?? '') ?>
                <?php if (empty($l['active'])): ?> <span class="badge">выключена</span><?php endif; ?>
                <?php if (empty($l['targetOk'])): ?> <span class="badge lk-warn">цель недоступна</span><?php endif; ?>
              </span>
            </a>
            <span class="lk-url"><?= esc(preg_replace('#^https?://#', '', (string) $l['url'])) ?> <a href="#" class="lk-copy" data-copy="<?= esc($l['url']) ?>">копировать</a></span>
            <span class="lk-stat" title="за 7 дней: <?= (int) ($l['clicks7'] ?? 0) ?>"><?= $clicks ?> <?= linksClicksWord($clicks) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?= linksJs(null) ?>
    <?php
}

function linksRenderForm(array $state): void
{
    $l = $state['link'];
    $isNew = $state['isNew'];
    $f = $state['form'] ?? $l ?? ['active' => true, 'target' => ['type' => 'home'], 'utm' => []];
    $tg = $f['target'] ?? ['type' => 'home'];
    $type = (string) ($tg['type'] ?? 'home');
    $utm = (array) ($f['utm'] ?? []);
    $T = $state['targets'];
    $action = '?tab=settings&sec=links' . ($isNew ? '&new=1' : '&id=' . rawurlencode((string) $l['id']));
    $customImg = !$isNew && !empty($l['imageUrl']);
    $sel = static fn ($a, $b) => (string) $a === (string) $b ? 'selected' : '';
    ?>
    <a class="back-link" href="?tab=settings&sec=links">← ко всем ссылкам</a>
    <div class="lk-layout">
      <form method="post" enctype="multipart/form-data" action="<?= esc($action) ?>" class="set-card lk-form" data-link-form>
        <input type="hidden" name="action" value="save">
        <h2><?= $isNew ? 'Новая ссылка' : esc(($l['name'] ?? '') !== '' ? $l['name'] : $l['id']) ?></h2>

        <div class="set-grid">
          <?php if ($isNew): ?>
            <label class="wide">Адрес ссылки
              <span class="lk-code"><span><?= esc(preg_replace('#^https?://#', '', (string) ($T['origin'] ?? PRODUCT_SITE_ORIGIN))) ?>/l/</span><input name="code" value="<?= esc($f['code'] ?? '') ?>" placeholder="пусто — случайный" pattern="[A-Za-z0-9-]{1,40}" maxlength="40"></span>
              <span class="set-hint" style="margin:0">Латиница, цифры, дефис. Потом не меняется — QR уже может быть напечатан.</span>
            </label>
          <?php endif; ?>
          <label class="wide">Название для себя<input name="name" value="<?= esc($f['name'] ?? '') ?>" placeholder="Листовка в чайной, пост ВК…" maxlength="120"></label>
        </div>

        <fieldset>
          <legend>Куда ведёт</legend>
          <div class="lk-target">
            <select name="target_type" data-target-type>
              <?php foreach (LINK_TARGET_LABELS as $k => $label): ?><option value="<?= esc($k) ?>" <?= $sel($type, $k) ?>><?= esc($label) ?></option><?php endforeach; ?>
            </select>
            <select name="target_category" data-target="category">
              <option value="">— выберите категорию —</option>
              <?php foreach ($T['categories'] ?? [] as $c): ?><option value="<?= esc($c['id']) ?>" <?= $sel($tg['id'] ?? '', $c['id']) ?>><?= esc($c['name']) ?><?= empty($c['active']) ? ' (выключена)' : '' ?></option><?php endforeach; ?>
            </select>
            <select name="target_tea" data-target="tea">
              <option value="">— выберите чай —</option>
              <?php foreach ($T['teas'] ?? [] as $t): ?><option value="<?= esc($t['id']) ?>" <?= $sel($tg['id'] ?? '', $t['id']) ?>><?= esc($t['name']) ?></option><?php endforeach; ?>
            </select>
            <input name="target_url" data-target="url" value="<?= esc($tg['url'] ?? '') ?>" placeholder="https://… или /about.html">
          </div>
        </fieldset>

        <fieldset>
          <legend>Как выглядит в мессенджерах</legend>
          <p class="set-hint">Пусто — возьмётся из того, куда ведёт ссылка (название и фото чая, категории или сайта).</p>
          <div class="set-grid">
            <label class="wide">Заголовок<input name="title" value="<?= esc($f['title'] ?? '') ?>" maxlength="150" data-pv="title"></label>
            <label class="wide">Описание<textarea name="description" rows="2" maxlength="300" data-pv="description"><?= esc($f['description'] ?? '') ?></textarea></label>
            <label class="wide">Картинка <span class="set-hint" style="margin:0">лучше горизонтальная, 1200×630</span>
              <input type="file" name="image" accept="image/jpeg,image/png,image/webp" data-pv="image">
              <?php if ($customImg): ?><span class="f-check"><input type="checkbox" name="image_reset" value="1" data-pv="reset"> убрать свою картинку</span><?php endif; ?>
            </label>
          </div>
        </fieldset>

        <details class="lk-utm" <?= array_filter($utm) ? 'open' : '' ?>>
          <summary>UTM-метки <span class="set-hint" style="margin:0">— для Яндекс Метрики, необязательно</span></summary>
          <div class="set-grid" style="margin-top:8px">
            <?php foreach (LINK_UTM_FIELDS as $k => [$label, $ph]): ?>
              <label><?= esc($label) ?><input name="utm_<?= esc($k) ?>" value="<?= esc($utm[$k] ?? '') ?>" maxlength="100" placeholder="<?= esc($k === 'campaign' ? ($isNew ? 'пусто — код ссылки' : (string) $l['id']) : $ph) ?>"></label>
            <?php endforeach; ?>
          </div>
        </details>

        <div class="lk-foot">
          <label class="f-check"><input type="checkbox" name="active" <?= !empty($f['active']) ? 'checked' : '' ?>> Ссылка работает</label>
          <button class="btn" type="submit">Сохранить</button>
        </div>
      </form>

      <aside class="lk-side">
        <div class="set-card lk-pv">
          <div class="lk-pv-img" data-pv-img></div>
          <div class="lk-pv-body">
            <div class="lk-pv-site"><?= esc(preg_replace('#^https?://#', '', (string) ($T['origin'] ?? PRODUCT_SITE_ORIGIN))) ?></div>
            <div class="lk-pv-title" data-pv-title></div>
            <div class="lk-pv-desc" data-pv-desc></div>
          </div>
        </div>

        <?php if (!$isNew): ?>
          <div class="set-card lk-qr">
            <div class="lk-qr-box" data-qr="<?= esc($l['url']) ?>"></div>
            <a class="lk-qr-url" href="<?= esc($l['url']) ?>" target="_blank" rel="noopener"><?= esc(preg_replace('#^https?://#', '', (string) $l['url'])) ?></a>
            <div class="qr-actions">
              <a href="#" data-copy="<?= esc($l['url']) ?>">копировать</a>
              <a href="#" data-qr-png="qr-<?= esc($l['id']) ?>.png">PNG</a>
              <a href="#" data-qr-svg="qr-<?= esc($l['id']) ?>.svg">SVG</a>
            </div>
          </div>
          <div class="set-card lk-stats">
            <div><b><?= (int) ($l['clicks'] ?? 0) ?></b> <?= linksClicksWord((int) ($l['clicks'] ?? 0)) ?> · за 7 дней <?= (int) ($l['clicks7'] ?? 0) ?> · за 30 — <?= (int) ($l['clicks30'] ?? 0) ?></div>
            <div class="set-hint">последний: <?= esc(fmtTime($l['lastClickAt'] ?? null)) ?></div>
            <div class="set-hint lk-dest" title="Куда попадает человек">→ <?= esc(urldecode((string) $l['destination'])) ?></div>
          </div>
          <form method="post" action="<?= esc($action) ?>" onsubmit="return confirm('Удалить ссылку? Её QR перестанет вести на «<?= esc($l['targetLabel'] ?? '') ?>» и будет открывать главную.')">
            <input type="hidden" name="action" value="delete">
            <button class="link-btn" type="submit">удалить ссылку</button>
          </form>
        <?php else: ?>
          <div class="set-card"><p class="set-hint" style="margin:0">QR появится после сохранения.</p></div>
        <?php endif; ?>
        <p class="set-hint">Telegram запоминает превью ссылки. Если поменяли заголовок или картинку, а в Telegram видно старое — отправьте ссылку боту @WebpageBot.</p>
      </aside>
    </div>
    <?= linksJs([
        'targets' => $T,
        'custom' => $customImg ? linksImg($l['imageUrl']) : null,
    ]) ?>
    <?php
}

function linksJs(?array $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    return <<<JS
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.min.js"></script>
<script>
(function () {
  var D = {$json};

  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function (e) {
      e.preventDefault();
      var t = b.getAttribute('data-copy'), was = b.textContent;
      (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () {
        b.textContent = 'скопировано'; setTimeout(function () { b.textContent = was; }, 1500);
      }, function () { window.prompt('Скопируйте ссылку:', t); });
    });
  });
  if (!D) return;

  // --- QR ---
  var box = document.querySelector('[data-qr]'), qr = null;
  function qrCanvas(q, cell, margin) {
    var n = q.getModuleCount(), size = (n + margin * 2) * cell;
    var c = document.createElement('canvas');
    c.width = size; c.height = size;
    var ctx = c.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, size, size);
    ctx.fillStyle = '#000';
    for (var r = 0; r < n; r++) for (var col = 0; col < n; col++) {
      if (q.isDark(r, col)) ctx.fillRect((col + margin) * cell, (r + margin) * cell, cell, cell);
    }
    return c;
  }
  function download(name, href) {
    var a = document.createElement('a'); a.href = href; a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
  }
  if (box) {
    if (typeof qrcode !== 'function') { box.textContent = 'QR не загрузился'; }
    else { qr = qrcode(0, 'M'); qr.addData(box.getAttribute('data-qr')); qr.make(); box.appendChild(qrCanvas(qr, 6, 3)); }
  }
  document.querySelectorAll('[data-qr-png]').forEach(function (b) {
    b.addEventListener('click', function (e) { e.preventDefault(); if (qr) download(b.getAttribute('data-qr-png'), qrCanvas(qr, 24, 4).toDataURL('image/png')); });
  });
  document.querySelectorAll('[data-qr-svg]').forEach(function (b) {
    b.addEventListener('click', function (e) {
      e.preventDefault(); if (!qr) return;
      var svg = qr.createSvgTag({ cellSize: 10, margin: 4, scalable: true });
      download(b.getAttribute('data-qr-svg'), URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' })));
    });
  });

  // --- цель и живое превью ---
  var form = document.querySelector('[data-link-form]');
  if (!form) return;
  var T = D.targets || {}, typeSel = form.querySelector('[data-target-type]');
  var fileImg = null;
  function el(n) { return form.elements[n]; }
  function img(u) { return !u ? '' : (/^https?:/i.test(u) ? u : '/' + String(u).replace(/^\/+/, '')); }
  function find(list, id) { for (var i = 0; i < (list || []).length; i++) if (list[i].id === id) return list[i]; return null; }
  function auto() {
    var t = typeSel.value;
    if (t === 'tea') { var x = find(T.teas, el('target_tea').value); return x ? x.auto : T.home; }
    if (t === 'category') { var c = find(T.categories, el('target_category').value); return c ? c.auto : T.home; }
    if (t === 'catalog') return T.catalog;
    return T.home;
  }
  function refresh() {
    form.querySelectorAll('[data-target]').forEach(function (el) { el.style.display = el.getAttribute('data-target') === typeSel.value ? '' : 'none'; });
    var a = auto() || {};
    el('title').placeholder = a.title || '';
    el('description').placeholder = a.description || '';
    var reset = form.querySelector('[data-pv="reset"]');
    var src = fileImg || (D.custom && !(reset && reset.checked) ? D.custom : img(a.imageUrl));
    document.querySelector('[data-pv-img]').style.backgroundImage = src ? 'url("' + src + '")' : 'none';
    document.querySelector('[data-pv-title]').textContent = el('title').value.trim() || a.title || '';
    document.querySelector('[data-pv-desc]').textContent = el('description').value.trim() || a.description || '';
  }
  form.addEventListener('input', refresh);
  form.addEventListener('change', function (e) {
    if (e.target.name === 'image') {
      var f = e.target.files && e.target.files[0];
      if (fileImg) URL.revokeObjectURL(fileImg);
      fileImg = f ? URL.createObjectURL(f) : null;
    }
    refresh();
  });
  refresh();
})();
</script>
JS;
}

function linksCss(): string
{
    return <<<'CSS'
<style>
  .set-subtabs { display: flex; gap: 6px; margin-bottom: 16px; }
  .set-subtabs a { font-size: 13.5px; padding: 6px 14px; border-radius: 999px; text-decoration: none; color: var(--tea-muted); border: 1px solid var(--tea-border); background: var(--tea-paper); }
  .set-subtabs a.on { background: var(--tea-green-dark); color: #fff; border-color: var(--tea-green-dark); }
  .lk-row { gap: 14px; }
  .lk-main { flex: 1; min-width: 0; text-decoration: none; color: inherit; }
  .lk-url { font-family: ui-monospace, Menlo, monospace; font-size: 12.5px; color: var(--tea-green-dark); white-space: nowrap; }
  .lk-copy, .qr-actions a { font-family: inherit; color: var(--tea-muted); font-size: 12px; margin-left: 6px; }
  .lk-stat { font-size: 12.5px; color: var(--tea-muted); white-space: nowrap; min-width: 90px; text-align: right; }
  .lk-warn { background: #f6e3c8 !important; color: #8a5a14 !important; }
  .lk-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 18px; align-items: start; margin-top: 10px; }
  .lk-form h2 { margin-bottom: 12px; }
  .lk-form .set-grid { margin-bottom: 12px; }
  .lk-code { display: flex; align-items: center; border: 1px solid var(--tea-border); border-radius: 8px; background: #fff; overflow: hidden; }
  .lk-code span { padding: 0 2px 0 10px; color: var(--tea-muted); font-size: 13.5px; white-space: nowrap; }
  .lk-code input { border: 0 !important; flex: 1; min-width: 80px; padding-left: 0 !important; }
  .lk-target { display: flex; gap: 8px; flex-wrap: wrap; }
  .lk-target select, .lk-target input { flex: 1; min-width: 180px; }
  .lk-target select[data-target-type] { flex: 0 0 170px; min-width: 0; }
  .lk-utm { margin: 0 0 14px; font-size: 13.5px; }
  .lk-utm summary { cursor: pointer; font-weight: 700; }
  .lk-foot { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
  .lk-side { display: flex; flex-direction: column; gap: 0; position: sticky; top: 12px; }
  .lk-side .set-card { margin-bottom: 12px; }
  .lk-pv { padding: 0 !important; overflow: hidden; }
  .lk-pv-img { aspect-ratio: 1.91 / 1; background: #efe8d8 center/cover no-repeat; }
  .lk-pv-body { padding: 10px 14px 12px; border-left: 3px solid var(--tea-green); margin: 10px 12px 12px; }
  .lk-pv-site { font-size: 12px; color: var(--tea-green-dark); font-weight: 700; }
  .lk-pv-title { font-size: 14px; font-weight: 700; margin: 2px 0; }
  .lk-pv-desc { font-size: 12.5px; color: var(--tea-muted); line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
  .lk-qr { display: flex; flex-direction: column; align-items: center; gap: 8px; text-align: center; }
  .lk-qr-box canvas { width: 168px; height: 168px; image-rendering: pixelated; display: block; }
  .lk-qr-url { font-family: ui-monospace, Menlo, monospace; font-size: 13px; color: var(--tea-green-dark); word-break: break-all; }
  .lk-stats { font-size: 13px; }
  .lk-dest { word-break: break-all; margin-bottom: 0; }
  @media (max-width: 860px) { .lk-layout { grid-template-columns: 1fr; } .lk-side { position: static; } .lk-url { display: none; } }
</style>
CSS;
}
