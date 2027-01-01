<?php
declare(strict_types=1);

/* ---------- PROSES SEMUA AKSI POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($action === 'save_billing_settings') {
        $parentName   = trim((string) ($_POST['billing_parent'] ?? ''));
        $stripEnabled = ((string) ($_POST['strip_enabled'] ?? '1') === '0') ? '0' : '1';
        $stripNumbers = !empty($_POST['strip_numbers']) ? '1' : '0';
        $stripWords   = trim((string) ($_POST['strip_words'] ?? ''));
        $idLength     = (int) ($_POST['id_length'] ?? 3);

        try {
            $dbList = loadDbQueueParents($activeDefaultParent);
            $pRow   = $parentName !== '' ? ($dbList[$parentName] ?? null) : null;
            saveDefaultQueueParent(
                $parentName,
                (string) ($pRow['target'] ?? '0.0.0.0/0'),
                (string) ($pRow['max_raw'] ?? '0/0'),
                (string) ($pRow['comment'] ?? '')
            );
            $activeDefaultParent = $parentName;
            $selectedParent      = $parentName !== '' ? $parentName : '__ALL__';

            $billingSettings = billingSaveSettings([
                'strip_enabled' => $stripEnabled,
                'strip_words'   => $stripWords,
                'strip_numbers' => $stripNumbers,
                'id_length'     => $idLength,
            ]);

            $successMessage = 'Pengaturan Tagihan berhasil disimpan ke database ('
                . 'Parent: ' . ($parentName !== '' ? $parentName : 'Semua')
                . ' · Panjang ID: ' . ($billingSettings['id_length'] > 0 ? ($billingSettings['id_length'] . ' digit') : 'Asli')
                . ').';
        } catch (Throwable $e) {
            error_log('save_billing_settings error: ' . $e->getMessage());
            $errorMessage = 'Gagal menyimpan pengaturan tagihan: ' . $e->getMessage();
        }
    } elseif ($action === 'set_default_parent') {
        $parentName   = trim((string) ($_POST['parent_name'] ?? ''));
        $parentTarget = trim((string) ($_POST['parent_target'] ?? '0.0.0.0/0'));
        $parentLimit  = normalizeMaxLimitInput((string) ($_POST['parent_max_limit'] ?? '0/0'));
        $parentCmt    = sanitizeCommentPart((string) ($_POST['parent_comment'] ?? ''));
        try {
            saveDefaultQueueParent($parentName, $parentTarget, $parentLimit, $parentCmt);
            $activeDefaultParent = $parentName;
            $selectedParent      = $parentName !== '' ? $parentName : '__ALL__';
            $successMessage      = $parentName !== ''
                ? "Parent \"{$parentName}\" berhasil disimpan ke database sebagai Default Sistem (QUEUE_PARENT)."
                : 'Parent default sistem dikosongkan.';
        } catch (Throwable $e) {
            error_log('Set default parent error: ' . $e->getMessage());
            $errorMessage = 'Gagal menyimpan Parent default ke database: ' . $e->getMessage();
        }
    } elseif ($action === 'save_parent_to_db') {
        $parentName   = trim((string) ($_POST['parent_name'] ?? ''));
        $parentTarget = trim((string) ($_POST['parent_target'] ?? '0.0.0.0/0'));
        $parentLimit  = normalizeMaxLimitInput((string) ($_POST['parent_max_limit'] ?? '0/0'));
        $parentCmt    = sanitizeCommentPart((string) ($_POST['parent_comment'] ?? ''));
        try {
            if ($parentName === '') {
                throw new RuntimeException('Nama Parent tidak valid.');
            }
            upsertDbQueueParent($parentName, $parentTarget, $parentLimit, $parentCmt, false);
            $successMessage = "Parent Queue \"{$parentName}\" berhasil disimpan ke database.";
        } catch (Throwable $e) {
            error_log('Save parent to DB error: ' . $e->getMessage());
            $errorMessage = 'Gagal menyimpan Parent ke database: ' . $e->getMessage();
        }
    } elseif ($action === 'sync_all_parents_to_db') {
        try {
            $routerApi = $connectRouter();
            $allQueues = $routerApi->comm('/queue/simple/print', [
                '.proplist' => '.id,name,parent,target,max-limit,comment',
            ]);
            if (!is_array($allQueues)) {
                throw new RuntimeException('Gagal membaca Simple Queue dari MikroTik.');
            }

            $ref = [];
            foreach ($allQueues as $q) {
                $p = getQueryValue($q, 'parent');
                if ($p !== '' && strtolower($p) !== 'none') {
                    $ref[$p] = true;
                }
            }

            $synced = 0;
            foreach ($allQueues as $q) {
                $qName   = getQueryValue($q, 'name');
                $qParent = getQueryValue($q, 'parent');
                $qCmt    = getQueryValue($q, 'comment');
                $parsed  = parseQueueComment($qCmt);
                $isRoot  = ($qParent === '' || strtolower($qParent) === 'none') || isset($ref[$qName]) || ($activeDefaultParent !== '' && $qName === $activeDefaultParent);

                if ($qName !== '' && $isRoot && ($parsed === null || isset($ref[$qName]) || $qName === $activeDefaultParent)) {
                    upsertDbQueueParent(
                        $qName,
                        getQueryValue($q, 'target') ?: '0.0.0.0/0',
                        normalizeMaxLimitInput(formatMaxLimit(getQueryValue($q, 'max-limit'))),
                        sanitizeCommentPart($qCmt),
                        ($activeDefaultParent !== '' && $qName === $activeDefaultParent)
                    );
                    $synced++;
                }
            }
            $successMessage = "Sinkronisasi berhasil: {$synced} Parent Queue dari MikroTik tersimpan ke database.";
        } catch (Throwable $e) {
            error_log('Sync all parents error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($routerApi instanceof RouterosAPI) {
                $routerApi->disconnect();
                $routerApi = null;
            }
        }
    } elseif ($action === 'add_parent' || $action === 'edit_parent') {
        $parentMtId    = trim((string) ($_POST['parent_mt_id'] ?? ''));
        $parentDbId    = (int) ($_POST['parent_db_id'] ?? 0);
        $oldName       = trim((string) ($_POST['old_parent_name'] ?? ''));
        $parentName    = trim((string) ($_POST['parent_name'] ?? ''));
        $parentTarget  = trim((string) ($_POST['parent_target'] ?? '0.0.0.0/0'));
        $parentLimit   = normalizeMaxLimitInput((string) ($_POST['parent_max_limit'] ?? ''));
        $parentComment = sanitizeCommentPart((string) ($_POST['parent_comment'] ?? ''));
        $makeDefault   = !empty($_POST['make_default']);
        $syncMt        = !empty($_POST['sync_mt']);

        try {
            if ($parentName === '') {
                throw new RuntimeException('Nama Parent Queue wajib diisi.');
            }
            if ($parentTarget === '') {
                $parentTarget = '0.0.0.0/0';
            }
            $parentTargetNorm = normalizeTargetInput($parentTarget);

            // 1. Simpan / perbarui di Database SQLite terlebih dahulu
            $isRenamingDefault = ($oldName !== '' && $oldName === $activeDefaultParent && $oldName !== $parentName);
            upsertDbQueueParent(
                $parentName,
                $parentTargetNorm,
                $parentLimit,
                $parentComment,
                $makeDefault || $isRenamingDefault,
                $parentDbId,
                $oldName
            );

            if ($makeDefault || $isRenamingDefault) {
                $activeDefaultParent = $parentName;
            }
            if ($selectedParent === $oldName || $makeDefault || $action === 'add_parent') {
                $selectedParent = $parentName;
            }

            // 2. Sinkronkan ke MikroTik jika dicentang
            $mtNote = 'tersimpan di database';
            if ($syncMt) {
                $routerApi = $connectRouter();
                $targetMtId = $parentMtId;
                if ($targetMtId === '') {
                    $lookupName = ($action === 'edit_parent' && $oldName !== '') ? $oldName : $parentName;
                    $found = $routerApi->comm('/queue/simple/print', [
                        '?name'     => $lookupName,
                        '.proplist' => '.id,name',
                    ]);
                    if (is_array($found) && !empty($found[0]['.id'])) {
                        $targetMtId = (string) $found[0]['.id'];
                    }
                }

                if ($targetMtId !== '') {
                    $res = $routerApi->comm('/queue/simple/set', [
                        '.id'       => $targetMtId,
                        'name'      => $parentName,
                        'target'    => $parentTargetNorm,
                        'max-limit' => $parentLimit,
                        'comment'   => $parentComment,
                    ]);
                    assertMikrotikOk($res, 'Parent tersimpan di DB, namun gagal update di MikroTik.');
                    $mtNote = 'tersimpan di database & diperbarui di MikroTik';
                } else {
                    $res = $routerApi->comm('/queue/simple/add', [
                        'name'      => $parentName,
                        'target'    => $parentTargetNorm,
                        'parent'    => 'none',
                        'max-limit' => $parentLimit,
                        'comment'   => $parentComment,
                    ]);
                    assertMikrotikOk($res, 'Parent tersimpan di DB, namun gagal ditambahkan ke MikroTik.');
                    $mtNote = 'tersimpan di database & dibuat di MikroTik';
                }
            }

            $successMessage = "Parent Queue \"{$parentName}\" ({$parentTargetNorm}) berhasil {$mtNote}"
                . ($makeDefault ? ' + diset sebagai Default Sistem.' : '.');
        } catch (Throwable $e) {
            error_log('Parent save error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($routerApi instanceof RouterosAPI) {
                $routerApi->disconnect();
                $routerApi = null;
            }
        }
    } elseif ($action === 'push_parent_to_mt') {
        $parentName   = trim((string) ($_POST['parent_name'] ?? ''));
        $parentTarget = normalizeTargetInput(trim((string) ($_POST['parent_target'] ?? '0.0.0.0/0')) ?: '0.0.0.0/0');
        $parentLimit  = normalizeMaxLimitInput((string) ($_POST['parent_max_limit'] ?? '0/0'));
        $parentCmt    = sanitizeCommentPart((string) ($_POST['parent_comment'] ?? ''));
        try {
            if ($parentName === '') {
                throw new RuntimeException('Nama Parent tidak valid.');
            }
            $routerApi = $connectRouter();
            $found = $routerApi->comm('/queue/simple/print', [
                '?name'     => $parentName,
                '.proplist' => '.id,name',
            ]);
            if (is_array($found) && !empty($found[0]['.id'])) {
                $res = $routerApi->comm('/queue/simple/set', [
                    '.id'       => (string) $found[0]['.id'],
                    'target'    => $parentTarget,
                    'max-limit' => $parentLimit,
                    'comment'   => $parentCmt,
                ]);
                assertMikrotikOk($res, 'Gagal memperbarui Parent di MikroTik.');
                $successMessage = "Parent \"{$parentName}\" berhasil disinkronkan ke MikroTik.";
            } else {
                $res = $routerApi->comm('/queue/simple/add', [
                    'name'      => $parentName,
                    'target'    => $parentTarget,
                    'parent'    => 'none',
                    'max-limit' => $parentLimit,
                    'comment'   => $parentCmt,
                ]);
                assertMikrotikOk($res, 'Gagal membuat Parent di MikroTik.');
                $successMessage = "Parent \"{$parentName}\" berhasil dikirim & dibuat di MikroTik.";
            }
        } catch (Throwable $e) {
            error_log('Push parent to MT error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($routerApi instanceof RouterosAPI) {
                $routerApi->disconnect();
                $routerApi = null;
            }
        }
    } elseif ($action === 'delete_parent') {
        $parentMtId = trim((string) ($_POST['parent_mt_id'] ?? ''));
        $parentDbId = (int) ($_POST['parent_db_id'] ?? 0);
        $parentName = trim((string) ($_POST['parent_name'] ?? ''));
        $alsoMt     = !empty($_POST['delete_from_mt']);

        try {
            if ($alsoMt && $parentMtId !== '') {
                $routerApi = $connectRouter();
                $oldParent = $findQueueById($routerApi, $parentMtId);
                if ($oldParent !== null) {
                    $mtName   = getQueryValue($oldParent, 'name');
                    $children = $routerApi->comm('/queue/simple/print', [
                        '?parent'   => $mtName,
                        '.proplist' => '.id,name',
                    ]);
                    if (is_array($children) && count($children) > 0) {
                        throw new RuntimeException(sprintf(
                            'Parent "%s" masih memiliki %d pelanggan di MikroTik. Pindahkan atau hapus pelanggannya terlebih dahulu.',
                            $mtName,
                            count($children)
                        ));
                    }
                    $res = $routerApi->comm('/queue/simple/remove', ['.id' => $parentMtId]);
                    assertMikrotikOk($res, 'Gagal menghapus Parent Queue dari MikroTik.');
                    if ($parentName === '') {
                        $parentName = $mtName;
                    }
                }
            }

            deleteDbQueueParent($parentDbId, $parentName);

            if ($parentName !== '' && $parentName === $activeDefaultParent) {
                saveDefaultQueueParent('');
                $activeDefaultParent = '';
                $selectedParent      = '__ALL__';
            } elseif ($selectedParent === $parentName) {
                $selectedParent = $activeDefaultParent !== '' ? $activeDefaultParent : '__ALL__';
            }

            $successMessage = $alsoMt && $parentMtId !== ''
                ? "Parent Queue \"{$parentName}\" berhasil dihapus dari database & MikroTik."
                : "Parent Queue \"{$parentName}\" berhasil dihapus dari database.";
        } catch (Throwable $e) {
            error_log('Delete parent error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($routerApi instanceof RouterosAPI) {
                $routerApi->disconnect();
                $routerApi = null;
            }
        }
    } elseif (in_array($action, ['bayar', 'add_customer', 'edit_customer', 'delete_customer'], true)) {
        try {
            $routerApi = $connectRouter();

            if ($action === 'bayar') {
                $queueId = trim((string) ($_POST['queue_id'] ?? ''));
                if ($queueId === '') {
                    throw new RuntimeException('Queue yang dipilih tidak valid.');
                }
                $queue = $findQueueById($routerApi, $queueId);
                if ($queue === null) {
                    throw new RuntimeException('Queue pelanggan tidak ditemukan di router.');
                }

                $comment = getQueryValue($queue, 'comment');
                $parsed  = parseQueueComment($comment);
                if ($parsed === null) {
                    throw new RuntimeException('Format comment queue tidak sesuai.');
                }
                if ($parsed['status'] === 'l') {
                    throw new RuntimeException('Pelanggan ini sudah berstatus lunas.');
                }

                $queueName = getQueryValue($queue, 'name');
                $target    = getQueryValue($queue, 'target');
                $host      = getQueueHost($target);
                $amount    = queueIncomeAmount($parsed);

                if ($queueName === '' || $host === '') {
                    throw new RuntimeException('Nama atau target queue kosong.');
                }

                $today         = date('Y-m-d');
                $nextDueDate   = date('Y-m-d', strtotime('+30 days'));
                $scriptName    = 'PPPoE|' . $queueName . '|' . $amount . '|' . $today;
                $scriptComment = 'DoITWifi source=paid jam paid own=' . $today;

                require_once __DIR__ . '/../../../../db/income_logs.php';
                $saveMode = incomeStorageMode();
                $savedTo  = [];

                if ($saveMode === 'script' || $saveMode === 'both') {
                    $resScript = $routerApi->comm('/system/script/add', [
                        'name'    => $scriptName,
                        'comment' => $scriptComment,
                        'source'  => ':log info "Queue paid";',
                    ]);
                    assertMikrotikOk($resScript, 'Gagal membuat script transaksi pembayaran.');
                    $savedTo[] = 'Script';
                }

                if ($saveMode === 'db' || $saveMode === 'both') {
                    $activeRid = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;
                    incomeLogUpsert([
                        'router_id' => $activeRid,
                        'type'      => 'bulanan',
                        'sale_date' => $today,
                        'sale_time' => date('H:i:s'),
                        'username'  => $queueName,
                        'amount'    => $amount,
                        'retail'    => $amount,
                        'seller'    => (string) ($_SESSION['username'] ?? 'Admin'),
                        'profile'   => 'PPPoE',
                    ]);
                    $savedTo[] = 'DB';
                }

                $addressLists = $routerApi->comm('/ip/firewall/address-list/print', [
                    '.proplist' => '.id,list,address,comment',
                ]);
                $removedCount = 0;

                if (is_array($addressLists)) {
                    foreach ($addressLists as $addressItem) {
                        $addressComment = getQueryValue($addressItem, 'comment');
                        $address        = getQueryValue($addressItem, 'address');
                        if ($addressComment !== $queueName && $address !== $host && $address !== $target) {
                            continue;
                        }
                        $addressId = getQueryValue($addressItem, '.id');
                        if ($addressId !== '') {
                            $routerApi->comm('/ip/firewall/address-list/remove', ['.id' => $addressId]);
                            $removedCount++;
                        }
                    }
                }

                $commentFields = array_map('trim', explode('|', $comment));
                if (count($commentFields) >= 4) {
                    $commentFields[1] = (string) $parsed['field1'];
                    $commentFields[2] = $nextDueDate;
                    $commentFields[3] = 'l';
                    $resSet = $routerApi->comm('/queue/simple/set', [
                        '.id'     => (string) $queue['.id'],
                        'comment' => implode(' | ', $commentFields),
                    ]);
                    assertMikrotikOk($resSet, 'Gagal memperbarui status lunas pada queue.');
                }

                $successMessage = sprintf(
                    'Pembayaran %s (Rp %s) berhasil dicatat [%s]. Jatuh tempo baru: %s. Isolir dihapus: %d.',
                    $queueName,
                    number_format($amount, 0, ',', '.'),
                    implode(' + ', $savedTo) ?: 'DB',
                    $nextDueDate,
                    $removedCount
                );
            } elseif ($action === 'add_customer' || $action === 'edit_customer') {
                $queueId   = trim((string) ($_POST['queue_id'] ?? ''));
                $name      = trim((string) ($_POST['name'] ?? ''));
                $targetRaw = trim((string) ($_POST['target'] ?? ''));
                $parent    = trim((string) ($_POST['parent'] ?? ''));
                $maxLimit  = normalizeMaxLimitInput((string) ($_POST['max_limit'] ?? ''));
                $amountK   = parseRupiahToThousands((string) ($_POST['amount_rp'] ?? ''));
                $field2Raw = trim((string) ($_POST['field2_rp'] ?? ''));
                $field2K   = $field2Raw !== '' ? parseRupiahToThousands($field2Raw) : $amountK;
                $dueDate   = trim((string) ($_POST['due_date'] ?? $defaultDueYmd));
                $status    = strtolower(trim((string) ($_POST['status'] ?? 'b')));
                $note      = sanitizeCommentPart((string) ($_POST['note'] ?? '0'));
                $phone     = sanitizeCommentPart((string) ($_POST['phone'] ?? ''));

                if ($name === '') {
                    throw new RuntimeException('Nama pelanggan wajib diisi.');
                }
                if ($targetRaw === '') {
                    throw new RuntimeException('Target IP pelanggan wajib diisi (misal: 10.17.18.155).');
                }
                if ($amountK <= 0) {
                    throw new RuntimeException('Nominal tagihan bulanan harus lebih dari 0.');
                }
                if (!in_array($status, ['l', 'b', 'i'], true)) {
                    $status = 'b';
                }
                if ($dueDate === '') {
                    $dueDate = $defaultDueYmd;
                }
                if ($note === '') {
                    $note = '0';
                }
                if ($field2K <= 0) {
                    $field2K = $amountK;
                }

                $target  = normalizeTargetInput($targetRaw);
                $comment = implode(' | ', [
                    (string) $amountK,
                    (string) $field2K,
                    sanitizeCommentPart($dueDate),
                    $status,
                    $note,
                    $phone,
                ]);

                $payload = [
                    'name'      => $name,
                    'target'    => $target,
                    'parent'    => ($parent !== '' ? $parent : 'none'),
                    'max-limit' => $maxLimit,
                    'comment'   => $comment,
                ];

                if ($action === 'add_customer') {
                    $existing = $routerApi->comm('/queue/simple/print', [
                        '?name'     => $name,
                        '.proplist' => '.id,name',
                    ]);
                    if (is_array($existing) && count($existing) > 0) {
                        throw new RuntimeException("Nama pelanggan \"{$name}\" sudah ada di Simple Queue MikroTik.");
                    }

                    $res = $routerApi->comm('/queue/simple/add', $payload);
                    assertMikrotikOk($res, 'Gagal menambahkan pelanggan ke Simple Queue MikroTik.');

                    if ($parent !== '' && $parent !== 'none' && $selectedParent !== '__ALL__') {
                        $selectedParent = $parent;
                    }

                    $successMessage = sprintf(
                        'Pelanggan "%s" (%s · Rp %s) berhasil ditambahkan ke parent "%s".',
                        $name,
                        $target,
                        number_format($amountK * 1000, 0, ',', '.'),
                        $payload['parent']
                    );
                } else {
                    if ($queueId === '') {
                        throw new RuntimeException('ID Queue pelanggan tidak valid.');
                    }
                    $oldQueue = $findQueueById($routerApi, $queueId);
                    if ($oldQueue === null) {
                        throw new RuntimeException('Pelanggan tidak ditemukan di Simple Queue MikroTik.');
                    }

                    $payload['.id'] = $queueId;
                    $res = $routerApi->comm('/queue/simple/set', $payload);
                    assertMikrotikOk($res, 'Gagal memperbarui data pelanggan di MikroTik.');

                    $successMessage = sprintf(
                        'Data pelanggan "%s" (%s · Rp %s) berhasil diperbarui.',
                        $name,
                        $target,
                        number_format($amountK * 1000, 0, ',', '.')
                    );
                }

                $syncIsolir = !empty($_POST['sync_isolir']);
                $hostIp     = getQueueHost($target);
                if ($syncIsolir && $hostIp !== '' && filter_var($hostIp, FILTER_VALIDATE_IP)) {
                    if ($status === 'i') {
                        $exIso = $routerApi->comm('/ip/firewall/address-list/print', [
                            '?list'    => $isolationList,
                            '?address' => $hostIp,
                        ]);
                        if (!is_array($exIso) || count($exIso) === 0) {
                            $routerApi->comm('/ip/firewall/address-list/add', [
                                'list'    => $isolationList,
                                'address' => $hostIp,
                                'comment' => $name,
                            ]);
                        }
                    } elseif ($status === 'l') {
                        $allIso = $routerApi->comm('/ip/firewall/address-list/print', [
                            '.proplist' => '.id,list,address',
                        ]);
                        if (is_array($allIso)) {
                            foreach ($allIso as $iso) {
                                $addr = getQueryValue($iso, 'address');
                                $lst  = strtolower(getQueryValue($iso, 'list'));
                                if ($addr === $hostIp && ($lst === strtolower($isolationList) || str_contains($lst, 'isolir'))) {
                                    $isoId = getQueryValue($iso, '.id');
                                    if ($isoId !== '') {
                                        $routerApi->comm('/ip/firewall/address-list/remove', ['.id' => $isoId]);
                                    }
                                }
                            }
                        }
                    }
                }
            } elseif ($action === 'delete_customer') {
                $queueId = trim((string) ($_POST['queue_id'] ?? ''));
                if ($queueId === '') {
                    throw new RuntimeException('ID Queue pelanggan tidak valid.');
                }
                $oldQueue = $findQueueById($routerApi, $queueId);
                if ($oldQueue === null) {
                    throw new RuntimeException('Pelanggan sudah tidak ditemukan di router.');
                }
                $qName = getQueryValue($oldQueue, 'name');
                $res   = $routerApi->comm('/queue/simple/remove', ['.id' => $queueId]);
                assertMikrotikOk($res, 'Gagal menghapus pelanggan dari Simple Queue.');
                $successMessage = "Pelanggan \"{$qName}\" berhasil dihapus dari Simple Queue MikroTik.";
            }
        } catch (Throwable $exception) {
            error_log('Income action (' . $action . ') error: ' . $exception->getMessage());
            $errorMessage = $exception->getMessage();
        } finally {
            if ($routerApi instanceof RouterosAPI) {
                $routerApi->disconnect();
                $routerApi = null;
            }
        }
    }
}
