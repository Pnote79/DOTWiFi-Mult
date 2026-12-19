<?php /* expects: $tg */ ?>
<form method="post" action="admin.php" class="card-form" novalidate>
  <input type="hidden" name="csrf"  value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="table" value="telegram">
  <input type="hidden" name="action" value="telegram_save">

  <h3>Pengaturan Bot Telegram</h3>

  <p>
    <label for="f-token">Bot Token</label>
    <input id="f-token" type="password" name="bot_token" value="" autocomplete="off"
           placeholder="<?= h($tg['bot_token'] !== '' ? substr($tg['bot_token'], 0, 6) . str_repeat('•', 14) : '123456:ABC-DEF…') ?>">
    <?php if ($tg['bot_token'] !== ''): ?>
      <small class="hint">Tersimpan. Kosongkan untuk mempertahankan token lama.</small>
    <?php endif; ?>
    <small class="hint">Ambil dari @BotFather. Jangan bagikan token ini.</small>
  </p>

  <p>
    <label for="f-chat">Admin Chat ID</label>
    <input id="f-chat" type="text" name="admin_chat" value="<?= h($tg['admin_chat']) ?>" placeholder="-100123456789">
  </p>

  <p class="check-row">
    <label><input type="checkbox" name="tg_enabled" value="1" <?= $tg['enabled'] ? 'checked' : '' ?>> Bot aktif</label>
  </p>

  <div class="toolbar">
    <button class="btn btn-primary" type="submit">Simpan</button>
  </div>
</form>