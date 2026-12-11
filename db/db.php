<?php
declare(strict_types=1);

if (date_default_timezone_get() !== 'Asia/Jakarta') {
    date_default_timezone_set('Asia/Jakarta');
}

if (!function_exists('wibNow')) {
    function wibNow(?int $timestamp = null): string
    {
        return date('Y-m-d H:i:s', $timestamp ?? time());
    }
}

if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = makeSqlitePdo(__DIR__ . '/../storage/app.sqlite');
        }
        return $pdo;
    }
}

if (!function_exists('ordersDb')) {
    function ordersDb(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = makeSqlitePdo(__DIR__ . '/../storage/order.sqlite');
        }
        return $pdo;
    }
}

if (!function_exists('mikrotikBackupDb')) {
    function mikrotikBackupDb(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = makeSqlitePdo(__DIR__ . '/../storage/mikrotik.sqlite');
        }
        return $pdo;
    }
}

if (!function_exists('makeSqlitePdo')) {
    function makeSqlitePdo(string $file): PDO
    {
        $pdo = new PDO(
            'sqlite:' . $file,
            null,
            null,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }
}