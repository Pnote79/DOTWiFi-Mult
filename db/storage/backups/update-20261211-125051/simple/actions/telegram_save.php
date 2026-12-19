<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url(['t' => 'telegram']));
if (!csrf_ok()) { http_response_code(419); exit('Sesi kedaluwarsa.'); }

$pdo   = db();
$token = p_str('bot_token');

try {
    if ($token !== '') setting_set($pdo, 'tg_bot_token', $token);
    setting_set($pdo, 'tg_enabled',    isset($_POST['tg_enabled']) ? '1' : '0');
    setting_set($pdo, 'tg_admin_chat', p_str('admin_chat'));
    flash('ok', 'Pengaturan Telegram disimpan.');
} catch (Throwable $e) {
    error_log('[action.telegram] ' . $e->getMessage());
    flash('error', 'Gagal menyimpan pengaturan Telegram.');
}

redirect(url(['t' => 'telegram']));