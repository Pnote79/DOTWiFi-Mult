<?php
declare(strict_types=1);

/**
 * queue-comment.php — Helper format comment pada queue MikroTik (simple queue).
 *
 * Format:
 *   price | total | due_date (Y-m-d H:i) | status | voucher | nowa
 *   contoh: 150 | 150 | 2026-11-04 17:33 | l | ABCD | 085755081668
 *
 * Status:
 *   QC_STATUS_UNPAID ('u') ? belum dibayar
 *   QC_STATUS_PAID   ('l') ? sudah dibayar / lunas
 */

if (!defined('QC_SEPARATOR'))     define('QC_SEPARATOR', ' | ');
if (!defined('QC_STATUS_UNPAID')) define('QC_STATUS_UNPAID', 'u');
if (!defined('QC_STATUS_PAID'))   define('QC_STATUS_PAID', 'l');

/**
 * Parse comment queue menjadi array terstruktur.
 * Field yang tidak ada akan diisi nilai default.
 *
 * @return array{price:string,total:string,due_date:string,status:string,voucher:string,nowa:string}
 */
function qcParse(string $comment): array
{
    $parts = array_map('trim', explode('|', $comment));

    return [
        'price'    => $parts[0] ?? '0',
        'total'    => $parts[1] ?? '0',
        'due_date' => $parts[2] ?? date('Y-m-d H:i'),
        'status'   => $parts[3] ?? QC_STATUS_UNPAID,
        'voucher'  => $parts[4] ?? '',
        'nowa'     => $parts[5] ?? '',
    ];
}

/**
 * Bangun string comment queue dari array terstruktur.
 * Urutan field harus sama dengan qcParse().
 */
function qcBuild(array $f): string
{
    return implode(QC_SEPARATOR, [
        (string) ($f['price']    ?? '0'),
        (string) ($f['total']    ?? '0'),
        (string) ($f['due_date'] ?? date('Y-m-d H:i')),
        (string) ($f['status']   ?? QC_STATUS_UNPAID),
        (string) ($f['voucher']  ?? ''),
        (string) ($f['nowa']     ?? ''),
    ]);
}

/**
 * Buat comment queue baru (status belum dibayar).
 */
function qcNew(string $price, string $dueDate, string $nowa = '', string $voucher = ''): string
{
    return qcBuild([
        'price'    => $price,
        'total'    => $price,
        'due_date' => $dueDate,
        'status'   => QC_STATUS_UNPAID,
        'voucher'  => $voucher,
        'nowa'     => $nowa,
    ]);
}

/**
 * Cek apakah queue sudah lunas.
 */
function qcIsPaid(string $comment): bool
{
    return qcParse($comment)['status'] === QC_STATUS_PAID;
}