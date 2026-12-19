<?php /* expects: $row, $pwOnly */ 
$isEdit = !empty($row['id']); ?>

<form method="post" action="admin.php" class="card-form" novalidate>
  <input type="hidden" name="csrf"  value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="table" value="<?= h(SELLER_TABLE) ?>">
  <input type="hidden" name="action" value="<?= $pwOnly ? 'seller_resetpw' : ($isEdit ? 'seller_update' : 'seller_save') ?>">
  <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= h((string) $row['id']) ?>"><?php endif; ?>

  <h3><?= $pwOnly ? 'Reset password' : ($isEdit ? 'Ubah seller #' . h((string) $row['id']) : 'Seller baru') ?></h3>

  <?php if ($pwOnly): ?>
    <p>
      <label>Password baru</label>
      <input type="password" name="new_password" minlength="8" autocomplete="new-password" required>
      <small class="hint">Minimal 8 karakter. Kirim password baru ke seller lewat saluran resmi.</small>
    </p>
  <?php else: ?>
    <p>
      <label for="f-username">Username</label>
      <input id="f-username" type="text" name="username" minlength="3" required
             value="<?= h((string) ($row['username'] ?? '')) ?>">
    </p>
    <p>
      <label for="f-password">Password</label>
      <input id="f-password" type="password" name="password" minlength="8" autocomplete="new-password"
             <?= $isEdit ? 'placeholder="dikosongkan = tidak diubah"' : 'required' ?>>
      <small class="hint">Disimpan sebagai hash bcrypt, tidak pernah teks polos.</small>
    </p>

    <?php foreach (['full_name' => 'Nama lengkap', 'email' => 'Email', 'phone' => 'Telepon',
                    'telegram_chat_id' => 'Telegram Chat ID'] as $col => $lbl): ?>
      <p>
        <label for="f-<?= h($col) ?>"><?= h($lbl) ?></label>
        <input id="f-<?= h($col) ?>" type="text" name="<?= h($col) ?>"
               value="<?= h((string) ($row[$col] ?? '')) ?>">
      </p>
    <?php endforeach; ?>

    <p>
      <label for="f-balance">Saldo</label>
      <input id="f-balance" type="number" step="0.01" name="balance"
             value="<?= h((string) ($row['balance'] ?? '0')) ?>">
    </p>

    <p class="check-row">
      <label>
        <input type="checkbox" name="is_active" value="1"
               <?= (!$isEdit || (int) ($row['is_active'] ?? 0) === 1) ? 'checked' : '' ?>> Aktif
      </label>
    </p>
  <?php endif; ?>

  <div class="toolbar">
    <button class="btn btn-primary" type="submit"><?= $pwOnly ? 'Ganti password' : 'Simpan' ?></button>
    <a class="btn btn-ghost" href="<?= h(url(['t' => SELLER_VIEW, 'edit' => null, 'add' => null, 'pw' => null, 'q' => null])) ?>">Batal</a>
  </div>
</form>