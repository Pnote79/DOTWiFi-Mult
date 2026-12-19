<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(url(['t' => SELLER_VIEW]));
if (!csrf_ok()) { http_response_code(419); exit('Sesi kedaluwarsa.'); }

$pdo = db();
$id  = p_str('id');
$row = db_find($pdo, SELLER_TABLE, SELLER_ID_COL, $id);

if (!$row) {
    flash('error', 'Seller tidak ditemukan.');
} else {
    $new = empty($row['is_active']) ? 1 : 0;
    $pdo->prepare("UPDATE " . SELLER_TABLE . " SET is_active = ? WHERE " . SELLER_ID_COL . " = ?")
        ->execute([$new, $id]);
    flash('ok', 'Status seller #' . $id . ' ? ' . ($new ? 'Aktif' : 'Nonaktif') . '.');
}

redirect(url(['t' => SELLER_VIEW]));