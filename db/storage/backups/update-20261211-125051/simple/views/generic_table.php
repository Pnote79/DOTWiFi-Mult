<?php /* expects: $table, $rows, $columns, $q, $missing */ ?>
<?php if (!empty($missing)): ?>
  <div class="alert alert-error">
    <span class="alert-icon" aria-hidden="true">?</span>
    <div>Tabel <code><?= h($table ?? '') ?></code> belum ada di database.</div>
  </div>
<?php else: ?>
  <div class="toolbar">
    <a class="btn btn-primary btn-sm" href="<?= h(url(['t' => $table, 'add' => '1', 'q' => null])) ?>">+ Tambah baru</a>
    <input type="search" id="quickFilter" class="input" placeholder="Saring tampilan… ( / )" aria-label="Saring baris">
  </div>

  <div class="table-wrap">
    <table class="grid" data-filterable>
      <thead>
        <tr>
          <?php foreach ($columns as $col): ?><th><?= h($col) ?></th><?php endforeach; ?>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr data-empty="1"><td colspan="<?= count($columns) + 1 ?>" class="empty-row">Tidak ada data.</td></tr>
        <?php endif; ?>

        <?php foreach ($rows as $r): $rid = (string) ($r['id'] ?? ''); ?>
          <tr>
            <?php foreach ($columns as $col):
              $val = (string) ($r[$col] ?? '');
              if (in_array(strtolower($col), PASSWORD_COLS, true)): ?>
                <td><span class="mono muted"><?= str_repeat('•', 12) ?></span></td>
            <?php elseif (strtolower($col) === 'is_active'): ?>
                <td><span class="badge <?= (int) $val === 1 ? 'badge-on' : 'badge-off' ?>"><?= (int) $val === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
            <?php elseif (strlen($val) > 60): ?>
                <td><span class="secret" data-value="<?= h($val) ?>" title="Klik untuk menyalin"><?= h(substr($val, 0, 18)) ?>…</span></td>
            <?php else: ?>
                <td class="<?= ctype_digit($val) ? 'num' : '' ?>"><?= h($val) ?></td>
            <?php endif; ?>
          <?php endforeach; ?>

            <td class="row-actions">
              <a class="btn btn-xs" href="<?= h(url(['t' => $table, 'edit' => $rid, 'q' => null])) ?>">Edit</a>
              <form method="post" action="admin.php" class="inline">
                <input type="hidden" name="csrf"  value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="table" value="<?= h($table) ?>">
                <input type="hidden" name="action" value="row_delete">
                <input type="hidden" name="id"    value="<?= h($rid) ?>">
                <button class="btn btn-xs btn-danger js-confirm" type="submit"
                        data-confirm="Hapus baris #<?= h($rid) ?> dari <?= h($table) ?>?">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>