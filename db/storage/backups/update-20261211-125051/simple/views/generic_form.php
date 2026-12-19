<?php /* expects: $table, $columns, $row */ 
$isEdit = !empty($row['id']); ?>

<form method="post" action="admin.php" class="card-form" novalidate>
  <input type="hidden" name="csrf"  value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="table" value="<?= h($table) ?>">
  <input type="hidden" name="action" value="<?= $isEdit ? 'row_update' : 'row_save' ?>">
  <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= h((string) $row['id']) ?>"><?php endif; ?>

  <h3><?= $isEdit ? 'Ubah baris #' . h((string) $row['id']) : 'Tambah baris baru' ?> · <?= h($table) ?></h3>

  <?php $pdo = db();
  foreach ($columns as $col):
      if (in_array($col, PROTECTED_COLS, true)) continue;
      $type = db_column_type($pdo, $table, $col);
      $val  = $isEdit ? ($row[$col] ?? null) : null;
      $id   = 'f-' . h($col); ?>
    <p>
      <label for="<?= $id ?>"><?= h($col) ?></label>

      <?php if (in_array(strtolower($col), PASSWORD_COLS, true)): ?>
        <input id="<?= $id ?>" type="password" name="<?= h($col) ?>" value=""
               autocomplete="new-password" minlength="8" placeholder="dikosongkan = tidak diubah">
        <small class="hint">Disimpan sebagai hash bcrypt.</small>

      <?php elseif (stripos($type, 'INT') !== false || stripos($type, 'REAL') !== false): ?>
        <input id="<?= $id ?>" type="number" step="any" name="<?= h($col) ?>" value="<?= h((string) $val) ?>">

      <?php elseif (mb_strlen((string) $val) > 80): ?>
        <textarea id="<?= $id ?>" name="<?= h($col) ?>" rows="4"><?= h((string) $val) ?></textarea>

      <?php else: ?>
        <input id="<?= $id ?>" type="text" name="<?= h($col) ?>" value="<?= h((string) $val) ?>">
      <?php endif; ?>
    </p>
  <?php endforeach; ?>

  <div class="toolbar">
    <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan perubahan' : 'Tambah' ?></button>
    <a class="btn btn-ghost" href="<?= h(url(['t' => $table, 'edit' => null, 'add' => null])) ?>">Batal</a>
  </div>
</form>