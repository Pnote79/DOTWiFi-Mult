<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url(['t' => SELLER_VIEW]));
if (!csrf_ok()) { http_response_code(419); exit('Sesi kedaluwarsa.'); }

$pdo      = db();
$id       = p_str('id');
$username = p_str('username');
$password = p_str('password');
$isEdit   = $id !== '';

if ($username === '' || mb_strlen($username) < 3) {
    flash('error', 'Username minimal 3 karakter.');
    redirect(url(['t' => SELLER_VIEW, 'edit' => $isEdit ? $id : null, 'add' => $isEdit ? null : '1']));
}

try {
    $payload = build_payload($pdo, SELLER_TABLE, $_POST);

    if (in_array('is_active', db_table_columns($pdo, SELLER_TABLE) ?? [], true)) {
        $payload['is_active'] = isset($_POST['is_active']) ? 1 : 0;
    }

    if ($isEdit) {
        if ($password !== '') {
            if (strlen($password) < 8) {
                flash('error', 'Password baru minimal 8 karakter.');
                redirect(url(['t' => SELLER_VIEW, 'edit' => $id]));
            }
            $payload['password'] = hash_password($password);
        } else {
            unset($payload['password']);
        }
        update_row($pdo, SELLER_TABLE, SELLER_ID_COL, $id, $payload)
            ? flash('ok', 'Data seller diperbarui.')
            : flash('error', 'Perubahan tidak tersimpan.');
    } else {
        if (strlen($password) < 8) {
            flash('error', 'Password minimal 8 karakter.');
            redirect(url(['t' => SELLER_VIEW, 'add' => 1]));
        }
        $payload['password'] = hash_password($password);

        $dup = $pdo->prepare("SELECT 1 FROM " . SELLER_TABLE . " WHERE username = ? LIMIT 1");
        $dup->execute([$username]);

        if ($dup->fetchColumn()) {
            flash('error', 'Username "' . $username . '" sudah dipakai.');
        } else {
            insert_row($pdo, SELLER_TABLE, $payload);
            flash('ok', 'Seller baru berhasil dibuat.');
        }
    }
} catch (Throwable $e) {
    error_log('[action.seller_save] ' . $e->getMessage());
    flash('error', 'Terjadi kesalahan saat menyimpan.');
}

redirect(url(['t' => SELLER_VIEW]));
