<!-- ==================== MODAL DETAIL TRAFIK PELANGGAN ==================== -->
<div class="inc-modal-backdrop" id="trafficModal" role="dialog" aria-modal="true" aria-labelledby="trafficModalTitle">
    <div class="inc-modal traffic-modal">
        <div class="inc-modal-head">
            <h2 id="trafficModalTitle">📡 Detail Trafik Pelanggan</h2>
            <button type="button" class="inc-modal-close" onclick="closeTrafficDetail()" aria-label="Tutup">✕</button>
        </div>
        <div class="inc-modal-body">
            <div class="traffic-client-head">
                <div>
                    <strong id="trafficClientName">-</strong>
                    <span id="trafficQueueMeta">Menunggu data Simple Queue...</span>
                </div>
                <span class="traffic-live-badge"><i></i> Live</span>
            </div>
            <div class="traffic-status" id="trafficStatus">Memuat trafik dari MikroTik...</div>
            <div class="traffic-grid">
                <div class="traffic-card upload">
                    <span class="traffic-label">▲ Upload Live</span>
                    <strong id="trafficRateUpload">-</strong>
                </div>
                <div class="traffic-card download">
                    <span class="traffic-label">▼ Download Live</span>
                    <strong id="trafficRateDownload">-</strong>
                </div>
                <div class="traffic-card upload total">
                    <span class="traffic-label">Total Upload</span>
                    <strong id="trafficTotalUpload">-</strong>
                </div>
                <div class="traffic-card download total">
                    <span class="traffic-label">Total Download</span>
                    <strong id="trafficTotalDownload">-</strong>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ==================== MODAL TAMBAH / EDIT PELANGGAN ==================== -->
<div class="inc-modal-backdrop" id="customerModal" role="dialog" aria-modal="true" aria-labelledby="custModalTitle">
    <div class="inc-modal">
        <div class="inc-modal-head">
            <h2 id="custModalTitle">➕ Tambah Pelanggan Bulanan</h2>
            <button type="button" class="inc-modal-close" onclick="closeModal('customerModal')" aria-label="Tutup">✕</button>
        </div>
        <div class="inc-modal-body">
            <form method="post" id="customerForm">
                <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                <input type="hidden" name="action" id="custAction" value="add_customer">
                <input type="hidden" name="queue_id" id="custQueueId" value="">
                <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">

                <?php if (!empty($memberProfiles)): ?>
                    <div class="fm-group full" style="margin-bottom:12px;">
                        <label>⚡ Pilih Cepat Paket Member (dari Database):</label>
                        <div class="preset-row">
                            <?php foreach ($memberProfiles as $mp): ?>
                                <button type="button" class="preset-chip"
                                        onclick="applyMemberProfile(<?= (int) ($mp['amount'] ?? 0) ?>, '<?= incEsc((string) ($mp['p_simple'] ?? '')) ?>')">
                                    <?= incEsc((string) ($mp['name'] ?? 'Paket')) ?> · Rp <?= number_format((int) ($mp['amount'] ?? 0), 0, ',', '.') ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="fm-grid">
                    <div class="fm-group">
                        <label for="custName">Nama Pelanggan *</label>
                        <input type="text" class="fm-input" id="custName" name="name" required
                               placeholder="Contoh: 38.budi@kwmedia.id">
                    </div>

                    <div class="fm-group">
                        <label for="custTarget">IP Target / Subnet *</label>
                        <input type="text" class="fm-input" id="custTarget" name="target" required
                               placeholder="Contoh: 10.17.18.155">
                        <span class="fm-hint">IPv4 polos otomatis menjadi /32 di MikroTik</span>
                    </div>

                    <div class="fm-group">
                        <label for="custParent">Parent Queue (dari DB &amp; MikroTik) *</label>
                        <select class="fm-select" id="custParent" name="parent">
                            <option value="none">(Tanpa Parent / none)</option>
                            <?php foreach ($parentQueues as $pq): ?>
                                <option value="<?= incEsc($pq['name']) ?>">
                                    <?= incEsc($pq['name']) ?><?= $pq['is_default'] ? ' ★ Default' : '' ?><?= $pq['in_db'] ? ' [DB]' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="fm-group">
                        <label for="custMaxLimit">Max Limit (Upload/Download)</label>
                        <input type="text" class="fm-input" id="custMaxLimit" name="max_limit"
                               placeholder="Contoh: 5M/10M (kosong = unlimited)">
                        <div class="preset-row">
                            <button type="button" class="preset-chip" onclick="setVal('custMaxLimit','3M/5M')">3M/5M</button>
                            <button type="button" class="preset-chip" onclick="setVal('custMaxLimit','5M/10M')">5M/10M</button>
                            <button type="button" class="preset-chip" onclick="setVal('custMaxLimit','10M/20M')">10M/20M</button>
                            <button type="button" class="preset-chip" onclick="setVal('custMaxLimit','20M/30M')">20M/30M</button>
                            <button type="button" class="preset-chip" onclick="setVal('custMaxLimit','0/0')">Unlimited</button>
                        </div>
                    </div>

                    <div class="fm-group">
                        <label for="custAmount">Tagihan Bulanan (Rp) *</label>
                        <input type="number" class="fm-input" id="custAmount" name="amount_rp" min="1000" step="1000" required
                               placeholder="100000" oninput="syncField2AndPreview()">
                        <div class="preset-row">
                            <button type="button" class="preset-chip" onclick="setAmountPreset(50000)">50rb</button>
                            <button type="button" class="preset-chip" onclick="setAmountPreset(75000)">75rb</button>
                            <button type="button" class="preset-chip" onclick="setAmountPreset(100000)">100rb</button>
                            <button type="button" class="preset-chip" onclick="setAmountPreset(150000)">150rb</button>
                            <button type="button" class="preset-chip" onclick="setAmountPreset(200000)">200rb</button>
                        </div>
                    </div>

                    <div class="fm-group">
                        <label for="custField2">Total Tagihan / Tunggakan (Rp)</label>
                        <input type="number" class="fm-input" id="custField2" name="field2_rp" min="0" step="1000"
                               placeholder="Otomatis sama dgn bulanan" oninput="updateCommentPreview()">
                        <span class="fm-hint">Biarkan sama kecuali ada tunggakan</span>
                    </div>

                    <div class="fm-group">
                        <label for="custDate">Tanggal Jatuh Tempo</label>
                        <input type="date" class="fm-input" id="custDate" name="due_date"
                               value="<?= incEsc($defaultDueYmd) ?>" oninput="updateCommentPreview()">
                    </div>

                    <div class="fm-group">
                        <label for="custStatus">Status Pembayaran</label>
                        <select class="fm-select" id="custStatus" name="status" onchange="updateCommentPreview()">
                            <option value="b">⏳ Belum Bayar (b)</option>
                            <option value="l">✔ Lunas (l)</option>
                            <option value="i">🚫 Isolir / Menunggak (i)</option>
                        </select>
                    </div>

                    <div class="fm-group">
                        <label for="custPhone">No. WhatsApp</label>
                        <input type="tel" class="fm-input" id="custPhone" name="phone"
                               placeholder="081234567890" oninput="updateCommentPreview()">
                    </div>

                    <div class="fm-group">
                        <label for="custNote">Catatan / Kode (Field 5)</label>
                        <input type="text" class="fm-input" id="custNote" name="note" value="0"
                               placeholder="0" oninput="updateCommentPreview()">
                    </div>
                </div>

                <label class="fm-check">
                    <input type="checkbox" name="sync_isolir" value="1" checked>
                    <span>Sinkronkan Firewall Isolir [<?= incEsc($isolationList) ?>] otomatis jika status diubah ke Isolir (i) / Lunas (l)</span>
                </label>

                <div class="comment-preview">
                    Comment MikroTik: <b id="commentPreviewText">100 | 100 | <?= incEsc($defaultDueYmd) ?> | b | 0 | </b>
                </div>

                <div class="inc-modal-foot">
                    <button type="button" class="fm-btn danger" id="btnDeleteCust" style="display:none;" onclick="confirmDeleteCustomer()">
                        🗑️ Hapus Pelanggan
                    </button>
                    <div class="fm-btn-group">
                        <button type="button" class="fm-btn" onclick="closeModal('customerModal')">Batal</button>
                        <button type="submit" class="fm-btn success" id="btnSaveCust">💾 Simpan Pelanggan</button>
                    </div>
                </div>
            </form>

            <form method="post" id="deleteCustomerForm" style="display:none;">
                <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_customer">
                <input type="hidden" name="queue_id" id="delCustQueueId" value="">
                <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
            </form>
        </div>
    </div>
</div>

<!-- ==================== MODAL KELOLA PARENT QUEUE (DB + MIKROTIK) ==================== -->
<div class="inc-modal-backdrop" id="parentModal" role="dialog" aria-modal="true" aria-labelledby="parentModalTitle">
    <div class="inc-modal wide">
        <div class="inc-modal-head">
            <h2 id="parentModalTitle">🗂️ Kelola Parent Queue (Database &amp; MikroTik)</h2>
            <div style="display:flex;align-items:center;gap:8px;">
                <form method="post" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="sync_all_parents_to_db">
                    <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
                    <button type="submit" class="btn-inv" title="Impor semua Parent Queue dari MikroTik ke tabel queue_parents SQLite">
                        🔄 Impor MikroTik → DB
                    </button>
                </form>
                <button type="button" class="inc-modal-close" onclick="closeModal('parentModal')" aria-label="Tutup">✕</button>
            </div>
        </div>
        <div class="inc-modal-body">
            <!-- Daftar Parent Queue (Gabungan Database + MikroTik) -->
            <div style="overflow-x:auto;">
                <table class="parent-table">
                    <thead>
                        <tr>
                            <th>Nama Parent &amp; Sumber</th>
                            <th>Target Subnet</th>
                            <th>Max Limit</th>
                            <th>Pelanggan</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($parentQueues)): ?>
                            <tr>
                                <td colspan="5" style="text-align:center;color:var(--inc-muted);padding:18px;">
                                    Belum ada Parent Queue di database maupun MikroTik. Tambahkan lewat form di bawah.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($parentQueues as $pq): ?>
                                <tr>
                                    <td>
                                        <div>
                                            <b><?= incEsc($pq['name']) ?></b>
                                            <?php if ($pq['is_default']): ?>
                                                <span class="default-tag">★ DEFAULT DB</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="status-pills-mini">
                                            <?php if ($pq['in_db']): ?>
                                                <span class="db-badge">💾 DB</span>
                                            <?php else: ?>
                                                <span class="warn-badge">Belum di DB</span>
                                            <?php endif; ?>
                                            <?php if ($pq['in_mt']): ?>
                                                <span class="mt-badge">📡 MikroTik</span>
                                            <?php else: ?>
                                                <span class="warn-badge">Belum di MT</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($pq['comment'] !== ''): ?>
                                            <div style="font-size:.72rem;color:var(--inc-muted);margin-top:2px;"><?= incEsc($pq['comment']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-family:monospace;font-size:.78rem;"><?= incEsc($pq['target'] ?: '-') ?></td>
                                    <td>
                                        <span class="meta-chip rate"><?= incEsc($pq['max_limit'] !== '' ? $pq['max_limit'] : 'Unlimited') ?></span>
                                    </td>
                                    <td><b><?= (int) $pq['child_count'] ?></b> client</td>
                                    <td>
                                        <div class="act-group">
                                            <?php if (!$pq['is_default']): ?>
                                                <form method="post" style="display:inline;">
                                                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="set_default_parent">
                                                    <input type="hidden" name="parent_name" value="<?= incEsc($pq['name']) ?>">
                                                    <input type="hidden" name="parent_target" value="<?= incEsc($pq['target']) ?>">
                                                    <input type="hidden" name="parent_max_limit" value="<?= incEsc($pq['max_limit'] ?: '0/0') ?>">
                                                    <input type="hidden" name="parent_comment" value="<?= incEsc($pq['comment']) ?>">
                                                    <button type="submit" class="btn-inv" title="Simpan ke database & jadikan Parent Default Sistem">⭐ Default</button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if (!$pq['in_db']): ?>
                                                <form method="post" style="display:inline;">
                                                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="save_parent_to_db">
                                                    <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
                                                    <input type="hidden" name="parent_name" value="<?= incEsc($pq['name']) ?>">
                                                    <input type="hidden" name="parent_target" value="<?= incEsc($pq['target']) ?>">
                                                    <input type="hidden" name="parent_max_limit" value="<?= incEsc($pq['max_limit'] ?: '0/0') ?>">
                                                    <input type="hidden" name="parent_comment" value="<?= incEsc($pq['comment']) ?>">
                                                    <button type="submit" class="btn-wa-mini" title="Simpan parent ini ke database SQLite">💾 Simpan DB</button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if (!$pq['in_mt']): ?>
                                                <form method="post" style="display:inline;">
                                                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="push_parent_to_mt">
                                                    <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
                                                    <input type="hidden" name="parent_name" value="<?= incEsc($pq['name']) ?>">
                                                    <input type="hidden" name="parent_target" value="<?= incEsc($pq['target']) ?>">
                                                    <input type="hidden" name="parent_max_limit" value="<?= incEsc($pq['max_limit'] ?: '0/0') ?>">
                                                    <input type="hidden" name="parent_comment" value="<?= incEsc($pq['comment']) ?>">
                                                    <button type="submit" class="btn-wa-mini" title="Buat Parent ini di MikroTik">📤 Kirim MT</button>
                                                </form>
                                            <?php endif; ?>

                                            <button type="button" class="btn-edit"
                                                    onclick="fillEditParent(this)"
                                                    data-db-id="<?= (int) $pq['db_id'] ?>"
                                                    data-mt-id="<?= incEsc($pq['mt_id']) ?>"
                                                    data-name="<?= incEsc($pq['name']) ?>"
                                                    data-target="<?= incEsc($pq['target']) ?>"
                                                    data-max-limit="<?= incEsc($pq['max_limit']) ?>"
                                                    data-comment="<?= incEsc($pq['comment']) ?>"
                                                    data-default="<?= $pq['is_default'] ? '1' : '0' ?>">
                                                ✏️ Edit
                                            </button>

                                            <button type="button" class="btn-del-mini"
                                                    onclick="confirmDeleteParent(<?= (int) $pq['db_id'] ?>, '<?= incEsc($pq['mt_id']) ?>', '<?= incEsc($pq['name']) ?>', <?= (int) $pq['child_count'] ?>)"
                                                    title="Hapus Parent Queue">
                                                🗑️
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Form Tambah / Edit Parent Queue -->
            <div class="parent-form-box">
                <h3>
                    <span id="parentFormTitle">➕ Tambah Parent Queue Baru (Simpan ke DB &amp; MikroTik)</span>
                    <button type="button" class="preset-chip" id="btnResetParentForm" style="display:none;" onclick="resetParentForm()">
                        ↩ Kembali ke Mode Tambah
                    </button>
                </h3>
                <form method="post" id="parentForm">
                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                    <input type="hidden" name="action" id="parentAction" value="add_parent">
                    <input type="hidden" name="parent_db_id" id="parentDbId" value="0">
                    <input type="hidden" name="parent_mt_id" id="parentMtId" value="">
                    <input type="hidden" name="old_parent_name" id="oldParentName" value="">
                    <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">

                    <div class="fm-grid">
                        <div class="fm-group">
                            <label for="parentName">Nama Parent Queue *</label>
                            <input type="text" class="fm-input" id="parentName" name="parent_name" required
                                   placeholder="Contoh: CLIENT-BULANAN">
                        </div>

                        <div class="fm-group">
                            <label for="parentTarget">Target Subnet / IP *</label>
                            <input type="text" class="fm-input" id="parentTarget" name="parent_target" required
                                   value="0.0.0.0/0" placeholder="Contoh: 10.17.18.0/24 atau 0.0.0.0/0">
                            <div class="preset-row">
                                <button type="button" class="preset-chip" onclick="setVal('parentTarget','0.0.0.0/0')">0.0.0.0/0</button>
                                <button type="button" class="preset-chip" onclick="setVal('parentTarget','10.17.18.0/24')">10.17.18.0/24</button>
                                <button type="button" class="preset-chip" onclick="setVal('parentTarget','192.168.0.0/16')">192.168.0.0/16</button>
                            </div>
                        </div>

                        <div class="fm-group">
                            <label for="parentMaxLimit">Max Limit Total (Up/Down)</label>
                            <input type="text" class="fm-input" id="parentMaxLimit" name="parent_max_limit"
                                   placeholder="Contoh: 100M/100M (kosong = unlimited)">
                            <div class="preset-row">
                                <button type="button" class="preset-chip" onclick="setVal('parentMaxLimit','50M/50M')">50M/50M</button>
                                <button type="button" class="preset-chip" onclick="setVal('parentMaxLimit','100M/100M')">100M/100M</button>
                                <button type="button" class="preset-chip" onclick="setVal('parentMaxLimit','200M/200M')">200M/200M</button>
                                <button type="button" class="preset-chip" onclick="setVal('parentMaxLimit','0/0')">Unlimited</button>
                            </div>
                        </div>

                        <div class="fm-group">
                            <label for="parentComment">Keterangan / Comment</label>
                            <input type="text" class="fm-input" id="parentComment" name="parent_comment"
                                   placeholder="Opsional (mis. Parent Client Bulanan)">
                        </div>
                    </div>

                    <label class="fm-check">
                        <input type="checkbox" id="parentSyncMt" name="sync_mt" value="1" checked>
                        <span>Juga buat / perbarui langsung di Simple Queue MikroTik (hapus centang jika hanya simpan ke database)</span>
                    </label>

                    <label class="fm-check">
                        <input type="checkbox" id="parentMakeDefault" name="make_default" value="1">
                        <span>Jadikan sebagai Parent Default Sistem (tersimpan ke <code>mikrotik_devices.queue_parent</code> &amp; <code>queue_parents</code>)</span>
                    </label>

                    <div class="inc-modal-foot" style="margin-top:14px;padding-top:12px;">
                        <div class="fm-btn-group">
                            <button type="button" class="fm-btn" onclick="closeModal('parentModal')">Tutup</button>
                            <button type="submit" class="fm-btn primary" id="btnSaveParent">💾 Simpan Parent Queue</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Hidden form hapus parent -->
            <form method="post" id="deleteParentForm" style="display:none;">
                <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_parent">
                <input type="hidden" name="parent_db_id" id="delParentDbId" value="0">
                <input type="hidden" name="parent_mt_id" id="delParentMtId" value="">
                <input type="hidden" name="parent_name" id="delParentName" value="">
                <input type="hidden" name="delete_from_mt" id="delParentAlsoMt" value="1">
                <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
            </form>
        </div>
    </div>
</div>

<!-- ==================== MODAL PENGATURAN TAGIHAN (PARENT, FILTER NAMA, PANJANG ID) ==================== -->
<div class="inc-modal-backdrop" id="billingSettingsModal" role="dialog" aria-modal="true" aria-labelledby="billingSettingsTitle">
    <div class="inc-modal">
        <div class="inc-modal-head">
            <h2 id="billingSettingsTitle">⚙️ Pengaturan Tagihan Pelanggan</h2>
            <button type="button" class="inc-modal-close" onclick="closeModal('billingSettingsModal')" aria-label="Tutup">✕</button>
        </div>
        <form method="post">
            <div class="inc-modal-body">
                <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="save_billing_settings">

                <div class="fm-group">
                    <label for="bsParent">🗂️ Parent Tempat Pelanggan (MikroTik &amp; Database)</label>
                    <select id="bsParent" name="billing_parent" class="fm-input">
                        <option value="" <?= $activeDefaultParent === '' ? 'selected' : '' ?>>-- Semua / Tidak Dibatasi --</option>
                        <?php foreach ($parentQueues as $pq): ?>
                            <option value="<?= incEsc($pq['name']) ?>" <?= $activeDefaultParent === $pq['name'] ? 'selected' : '' ?>>
                                <?= incEsc($pq['name']) ?> (<?= (int) $pq['child_count'] ?> pelanggan<?= $pq['in_mt'] ? ' · MT' : '' ?><?= $pq['in_db'] ? ' · DB' : '' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color:var(--inc-muted);display:block;margin-top:4px;">
                        Menentukan Parent Queue default yang dipakai di Portal Tagihan, Panel Seller, Bot Telegram, dan halaman ini.
                    </small>
                </div>

                <div class="fm-grid" style="margin-top:12px;">
                    <div class="fm-group">
                        <label for="bsStripEnabled">✂️ Buang Kata pada Nama Pelanggan?</label>
                        <select id="bsStripEnabled" name="strip_enabled" class="fm-input" onchange="toggleBillingStripWrap()">
                            <option value="1" <?= ($billingSettings['strip_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Ya, buang kata tertentu</option>
                            <option value="0" <?= ($billingSettings['strip_enabled'] ?? '1') === '0' ? 'selected' : '' ?>>Tidak, tampilkan nama asli MikroTik</option>
                        </select>
                    </div>

                    <div class="fm-group">
                        <label for="bsIdLength">🔢 Panjang ID Pelanggan (Oktet Akhir IP)</label>
                        <select id="bsIdLength" name="id_length" class="fm-input">
                            <?php $curIdLen = (int) ($billingSettings['id_length'] ?? 3); ?>
                            <option value="0" <?= $curIdLen === 0 ? 'selected' : '' ?>>Asli tanpa 0 di depan (mis. 15)</option>
                            <option value="2" <?= $curIdLen === 2 ? 'selected' : '' ?>>2 Digit (mis. 15 / 05)</option>
                            <option value="3" <?= $curIdLen === 3 ? 'selected' : '' ?>>3 Digit (mis. 015)</option>
                            <option value="4" <?= $curIdLen === 4 ? 'selected' : '' ?>>4 Digit (mis. 0015)</option>
                            <option value="5" <?= $curIdLen === 5 ? 'selected' : '' ?>>5 Digit (mis. 00015)</option>
                            <option value="6" <?= $curIdLen === 6 ? 'selected' : '' ?>>6 Digit (mis. 000015)</option>
                        </select>
                    </div>
                </div>

                <div id="bsStripWrap" style="<?= ($billingSettings['strip_enabled'] ?? '1') === '0' ? 'display:none;' : '' ?>">
                    <div class="fm-group">
                        <label for="bsStripWords">📝 Kata / Simbol yang Dibuang (pisahkan dengan koma)</label>
                        <input type="text" id="bsStripWords" name="strip_words" class="fm-input"
                               value="<?= incEsc($billingSettings['strip_words'] ?? '@,KWHotspot,kwhotspot.net,kwmedia,kwmedia.id') ?>"
                               placeholder="Contoh: @,KWHotspot,kwhotspot.net,kwmedia,kwmedia.id">
                        <div class="preset-row">
                            <button type="button" class="preset-chip" onclick="setVal('bsStripWords','@,KWHotspot,kwhotspot.net,kwmedia,kwmedia.id')">Default (@, KWHotspot, kwmedia)</button>
                            <button type="button" class="preset-chip" onclick="setVal('bsStripWords','@')">Hanya @</button>
                        </div>
                    </div>

                    <label class="fm-check">
                        <input type="checkbox" id="bsStripNumbers" name="strip_numbers" value="1" <?= ($billingSettings['strip_numbers'] ?? '1') === '1' ? 'checked' : '' ?>>
                        <span>Buang angka &amp; titik pada nama (mis. <code>38.budi@kwmedia.id</code> menjadi <code>budi</code>)</span>
                    </label>
                </div>
            </div>

            <div class="inc-modal-foot">
                <div class="fm-btn-group">
                    <button type="button" class="fm-btn" onclick="closeModal('billingSettingsModal')">Batal</button>
                    <button type="submit" class="fm-btn primary">💾 Simpan Pengaturan</button>
                </div>
            </div>
        </form>
    </div>
</div>
