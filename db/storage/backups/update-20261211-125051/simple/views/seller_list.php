<?php
/**
 * views/seller_list.php
 * expects: $rows, $columns, $q   (opsional: $search_placeholder)
 * Kolom TETAP agar header & body selalu sinkron, apa pun isi db_table_columns().
 */

/* Kolom yang TIDAK BOLEH dirender mentah (hash / metadata). */
$hiddenCols = ['password', 'pass', 'password_hash', 'new_password'];

/* Peta label -> kunci data. Urutan array = urutan kolom tabel. */
$cols = [
    'id'              => 'ID',
    'username'        => 'Username',
    'full_name'       => 'Nama Lengkap',
    'email'           => 'Email',
    'phone'           => 'Telepon',
    'balance'         => 'Saldo',
    'telegram_chat_id'=> 'Telegram',
    'is_active'       => 'Status',
    'created_at'      => 'Dibuat',
];
/* Buang kolom yang memang tidak ada di tabel (mis. DB lama tanpa email). */
$available = is_array($columns ?? null) ? array_keys($columns) : array_keys($rows[0] ?? []);
$cols = array_filter(
    $cols,
    fn($label, $key) => !in_array($key, $hiddenCols, true)
        && (in_array($key, $available, true) || in_array($key, ['id','username','balance','is_active'], true)),
    ARRAY_FILTER_USE_BOTH
);
$colCount = count($cols);
?>

<div class="toolbar">
  <a class="btn btn-primary btn-sm"
     href="<?= h(url(['t' => SELLER_VIEW, 'add' => '1', 'q' => null])) ?>">+ Tambah seller</a>

  <form class="inline" method="get" action="admin.php">
    <input type="hidden" name="t" value="<?= h(SELLER_VIEW) ?>">
    <input type="search" name="q" id="quickFilter" class="input"
           value="<?= h((string) ($q ?? '')) ?>"
           placeholder="Cari seller… ( / )" aria-keyshortcuts="/" autocomplete="off">
    <?php if (!empty($q)): ?>
      <a class="btn btn-xs" href="<?= h(url(['t' => SELLER_VIEW, 'q' => null])) ?>">×</a>
    <?php endif; ?>
  </form>

  <span class="muted" id="rowCount"><?= $colCount ?> kolom · <?= count($rows) ?> baris</span>
</div>

<div class="table-wrap">
  <table class="grid" data-filterable data-empty-row="#sellerEmpty">
    <thead>
      <tr>
        <?php foreach ($cols as $label): ?><th><?= h($label) ?></th><?php endforeach; ?>
        <th class="col-actions">Aksi</th>
      </tr>
    </thead>
    <tbody>
      <?php if (!$rows): ?>
        <tr id="sellerEmpty" data-empty="1">
          <td colspan="<?= $colCount + 1 ?>" class="empty-row">Belum ada seller.</td>
        </tr>
      <?php else: ?>
        <tr id="sellerEmpty" data-empty="1" hidden>
          <td colspan="<?= $colCount + 1 ?>" class="empty-row">Tidak ada hasil untuk filter ini.</td>
        </tr>
      <?php endif; ?>

      <?php foreach ($rows as $r):
          $rid     = (string) ($r['id'] ?? '');
          $active  = (int) ($r['is_active'] ?? 0) === 1;
          $tg      = (string) ($r['telegram_chat_id'] ?? '');
      ?>
        <tr data-username="<?= h(strtolower((string) ($r['username'] ?? ''))) ?>">
          <?php foreach ($cols as $key => $label): ?>
            <?php if ($key === 'id'): ?>
              <td class="mono"><?= h($rid) ?></td>

            <?php elseif ($key === 'username'): ?>
              <td><b><?= h((string) ($r['username'] ?? '')) ?></b></td>

            <?php elseif ($key === 'balance'): ?>
              <td class="num"><?= number_format((float) ($r['balance'] ?? 0), 2) ?></td>

            <?php elseif ($key === 'telegram_chat_id'): ?>
              <td>
                <?php if ($tg !== ''): ?>
                  <button type="button" class="reveal btn-link"
                          data-value="<?= h($tg) ?>"
                          title="Klik untuk menampilkan/menyembunyikan"><?= str_repeat('•', 8) ?></button>
                <?php else: ?>
                  <span class="muted">—</span>
                <?php endif; ?>
              </td>

            <?php elseif ($key === 'is_active'): ?>
              <td>
                <span class="badge <?= $active ? 'badge-on' : 'badge-off' ?>">
                  <?= $active ? 'Aktif' : 'Nonaktif' ?>
                </span>
              </td>

            <?php elseif ($key === 'created_at'): ?>
              <td class="mono muted"><?= h(substr((string) ($r['created_at'] ?? ''), 0, 16)) ?></td>

            <?php else: ?>
              <td><?= h((string) ($r[$key] ?? '')) ?: '<span class="muted">—</span>' ?></td>
            <?php endif; ?>
          <?php endforeach; ?>

          <td class="row-actions">
            <a class="btn btn-xs"
               href="<?= h(url(['t' => SELLER_VIEW, 'edit' => $rid, 'q' => null])) ?>">Edit</a>

            <a class="btn btn-xs"
               href="<?= h(url(['t' => SELLER_VIEW, 'edit' => $rid, 'pw' => '1', 'q' => null])) ?>">Reset PW</a>

            <form method="post" action="admin.php" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="table"  value="<?= h(SELLER_TABLE) ?>">
              <input type="hidden" name="action" value="seller_toggle">
              <input type="hidden" name="id"     value="<?= h($rid) ?>">
              <button class="btn btn-xs btn-warn js-confirm" type="submit"
                      data-confirm="Ubah status seller #<?= h($rid) ?>?">
                <?= $active ? 'Nonaktifkan' : 'Aktifkan' ?>
              </button>
            </form>

            <?php if ($rid !== ''): ?>
            <form method="post" action="admin.php" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="table"  value="<?= h(SELLER_TABLE) ?>">
              <input type="hidden" name="action" value="seller_delete">
              <input type="hidden" name="id"     value="<?= h($rid) ?>">
              <button class="btn btn-xs btn-danger js-confirm" type="submit"
                      data-confirm="Hapus permanen seller &quot;<?= h((string) ($r['username'] ?? $rid)) ?>&quot; (#<?= h($rid) ?>)?">
                Hapus
              </button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<script>
(function () {
  'use strict';
  var table = document.querySelector('table[data-filterable]');
  if (!table) return;

  var input   = document.getElementById('quickFilter');
  var emptyEl = table.querySelector('[data-empty]');
  var counter = document.getElementById('rowCount');
  var rows    = Array.prototype.slice.call(table.tBodies[0].rows)
                  .filter(function (tr) { return !tr.hasAttribute('data-empty'); });

  function applyFilter() {
    var term = (input.value || '').trim().toLowerCase();
    var shown = 0;
    rows.forEach(function (tr) {
      var hit = term === '' || tr.textContent.toLowerCase().indexOf(term) !== -1;
      tr.hidden = !hit;
      if (hit) shown++;
    });
    if (emptyEl) emptyEl.hidden = shown !== 0;
    if (counter) counter.textContent = shown + ' / ' + rows.length + ' baris';
  }

  input.addEventListener('input', applyFilter);

  /* Shortcut "/" fokus ke kotak saring — jangan aktif saat sedang mengetik di form lain. */
  document.addEventListener('keydown', function (e) {
    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
    var t = e.target;
    if (t && /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)) return;
    e.preventDefault();
    input.focus();
    input.select();
  });

  /* Reveal nilai rahasia (telegram chat id) on click. */
  table.addEventListener('click', function (e) {
    var b = e.target.closest('.reveal');
    if (!b) return;
    var v = b.getAttribute('data-value') || '';
    b.textContent = (b.dataset.shown === '1') ? '••••••••' : v;
    b.dataset.shown = (b.dataset.shown === '1') ? '0' : '1';
  });

  /* Konfirmasi aksi destruktif (dipakai juga oleh layout/global JS). */
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form');
    if (!f) return;
    var btn = f.querySelector('.js-confirm');
    if (btn && !confirm(btn.getAttribute('data-confirm') || 'Lanjutkan?')) {
      e.preventDefault();
    }
  }, true);

  applyFilter();
}());
</script>