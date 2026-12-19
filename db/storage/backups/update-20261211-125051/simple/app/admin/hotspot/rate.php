<?php
/**
 * ==========================================================================
 * rate.php — Redirect ke manajemen Profil & Tarif Paket Hotspot (profile.php)
 * Path    : simple/app/admin/hotspot/rate.php
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

header('Location: ' . URL_HOTSPOT_PROFILE);
exit;
