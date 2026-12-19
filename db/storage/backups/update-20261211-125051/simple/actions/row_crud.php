<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url([]));
if (!csrf_ok()) { http_response_code(419); exit('Sesi kedaluwarsa.'); }

$pdo    = db();
$action = p_str('action');
$table  = safe_ident($pdo, p_str('table')) ?? '';
$id     = p_str('id');

if ($table === '' || !is_generic_table($table)) {
    http_response_code(400);
    exit('Tabel tidak diizinkan.');
}

try {
    switch ($action) {
        case 'row_delete':
            delete_row($pdo, $table, $id);
            flash('ok', "Baris #{$id} dihapus dari {$table}.");
            break;

        case 'row_save':
            $payload = build_payload($pdo, $table, $_POST);
            if (!$payload) throw new RuntimeException('Tidak ada kolom valid.');
            insert_row($pdo, $table, $payload);
            flash('ok', "Baris baru ditambahkan ke {$table}.");
            break;

        case 'row_update':
            $payload = build_payload($pdo, $table, $_POST);
            update_row($pdo, $table, 'id', $id, $payload);
            flash('ok', "Baris #{$id} pada {$table} diperbarui.");   // ✅
            break;

        default:
            http_response_code(400);
            exit('Aksi tidak dikenali.');
    }
} catch (Throwable $e) {
    error_log('[action.row_crud] ' . $e->getMessage());
    flash('error', 'Gagal: ' . $e->getMessage());
}

redirect(url(['t' => $table]));