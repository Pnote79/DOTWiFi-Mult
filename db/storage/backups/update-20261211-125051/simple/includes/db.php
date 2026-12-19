<?php
declare(strict_types=1);

/**
 * Koneksi SQLite tunggal. Tidak menghasilkan output apa pun.
 */

$dbFile = __DIR__ . '/../../storage/app.sqlite';

if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) return $pdo;

        $dbFile = __DIR__ . '/../../storage/app.sqlite';

        try {
            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 4000');
        } catch (Throwable $e) {
            error_log('[db] koneksi gagal: ' . $e->getMessage());
            http_response_code(500);
            exit('Koneksi database gagal.');
        }

        return $pdo;
    }
}