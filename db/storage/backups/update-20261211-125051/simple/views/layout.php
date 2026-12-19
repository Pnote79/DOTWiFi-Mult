<?php /* expects: $content, $pageTitle, $active, $flashes */ ?>
<!doctype html>
<html lang="id" data-theme="<?= h($_COOKIE['theme'] ?? 'light') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($pageTitle ?? 'Admin') ?> · DB Editor</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><text y='14'>???</text></svg>">
<link rel="stylesheet" href="assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin.css') ?>">
<script>(function(){document.documentElement.setAttribute('data-theme',document.cookie.match(/theme=dark/)?'dark':'light')})();</script>
</head>
<body>

<a class="skip" href="#main">Lewati ke konten</a>

<div class="layout">
  <?php include __DIR__ . '/../partials/sidebar.php'; ?>

  <div class="content">
    <?php include __DIR__ . '/../partials/topbar.php'; ?>

    <main class="main" id="main">

      <?php foreach (($flashes ?? []) as $f): ?>
        <div class="alert alert-<?= $f['kind'] === 'ok' ? 'ok' : 'error' ?>" role="<?= $f['kind'] === 'ok' ? 'status' : 'alert' ?>">
          <span class="alert-icon" aria-hidden="true"><?= $f['kind'] === 'ok' ? '?' : '??' ?></span>
          <div><?= h($f['msg']) ?></div>
        </div>
      <?php endforeach; ?>

      <section class="card">
        <?= $content /* sudah dirender di buffer; seluruh output view memakai h() per-field */ ?>
      </section>

      <?php include __DIR__ . '/../partials/footer.php'; ?>
    </main>
  </div>

  <div class="scrim" id="scrim" hidden></div>
</div>

<dialog id="confirmDlg" class="dlg">
  <form method="dialog" class="dlg-body">
    <h2 id="confirmTitle" class="dlg-title">Konfirmasi</h2>
    <p id="confirmText" class="dlg-text"></p>
    <div class="dlg-actions">
      <button class="btn btn-ghost" value="cancel">Batal</button>
      <button class="btn btn-danger" value="ok" id="confirmOk">Ya, lanjutkan</button>
    </div>
  </form>
</dialog>

<div class="toast-wrap" id="toasts" aria-live="polite"></div>

<input type="hidden" id="csrfToken" value="<?= h($_SESSION['csrf']) ?>">
<script src="assets/js/admin.js?v=<?= @filemtime(__DIR__ . '/../assets/js/admin.js') ?>"></script>
</body>
</html>