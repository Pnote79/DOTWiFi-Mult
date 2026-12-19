/* ============================================================
   Admin editor — vanilla JS, tanpa dependensi
   ============================================================ */
(function () {
  'use strict';

  var $  = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---------- 1. Tema ---------- */
  (function () {
    var btn = $('#themeToggle');
    if (!btn) return;

    function apply(t) {
      document.documentElement.setAttribute('data-theme', t);
      document.cookie = 'theme=' + t + ';path=/;max-age=31536000;samesite=Lax';
      var ic = $('.theme-icon', btn), lb = $('.theme-label', btn);
      if (ic) ic.textContent = t === 'dark' ? '??' : '??';
      if (lb) lb.textContent = t === 'dark' ? 'Mode terang' : 'Mode gelap';
      btn.setAttribute('aria-pressed', String(t === 'dark'));
    }

    // sinkronkan label dengan atribut data-theme awal
    apply(document.documentElement.getAttribute('data-theme') || 'light');

    btn.addEventListener('click', function () {
      apply(document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
    });
  })();

  /* ---------- 2. Sidebar mobile ---------- */
  (function () {
    var btn = $('#menuBtn'), scrim = $('#scrim');
    if (!btn) return;

    function open(is) {
      document.body.classList.toggle('nav-open', is);
      btn.setAttribute('aria-expanded', String(is));
      if (!scrim) return;
      scrim.hidden = false;
      requestAnimationFrame(function () { scrim.classList.toggle('show', is); });
      if (!is) setTimeout(function () {
        if (!document.body.classList.contains('nav-open')) scrim.hidden = true;
      }, 200);
    }

    btn.addEventListener('click', function () {
      open(!document.body.classList.contains('nav-open'));
    });
    if (scrim) scrim.addEventListener('click', function () { open(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') open(false); });
  })();

  /* ---------- 3. Toast ---------- */
  function toast(msg, kind) {
    var host = $('#toasts');
    if (!host) return;
    var el = document.createElement('div');
    el.className = 'toast ' + (kind ? 'toast-' + kind : '');
    el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    el.textContent = msg;
    host.appendChild(el);
    setTimeout(function () {
      el.classList.add('hide');
      setTimeout(function () { el.remove(); }, 220);
    }, 3600);
  }

  /* ---------- 4. Konfirmasi via dialog ---------- */
  (function () {
    var dlg = $('#confirmDlg');
    if (!dlg || typeof dlg.showModal !== 'function') return;

    var pending = null;
    var t = $('#confirmTitle'), x = $('#confirmText'), ok = $('#confirmOk');

    document.addEventListener('click', function (e) {
      var el = e.target.closest && e.target.closest('.js-confirm');
      if (!el) return;
      e.preventDefault();
      pending = el;
      var danger = el.classList.contains('btn-danger');
      if (x) x.textContent = el.getAttribute('data-confirm') || 'Lanjutkan aksi ini?';
      if (t) t.textContent = danger ? 'Hapus data?' : 'Konfirmasi';
      if (ok) ok.textContent = danger ? 'Ya, hapus' : 'Ya, lanjutkan';
      dlg.showModal();
    }, true);

    dlg.addEventListener('close', function () {
      if (dlg.returnValue !== 'ok' || !pending) { pending = null; return; }
      pending.classList.add('is-loading');
      if (pending.tagName === 'A') window.location.href = pending.href;
      else setTimeout(function () { pending.form.submit(); }, 80);
      pending = null;
    });
  })();

  /* ---------- 5. Saring baris ---------- */
  (function () {
    var quick = $('#quickFilter');
    if (!quick) return;

    quick.addEventListener('input', debounce(function () {
      var term = (quick.value || '').trim().toLowerCase();
      $$('table.grid[data-filterable] tbody tr').forEach(function (tr) {
        if (tr.hasAttribute('data-empty')) return;
        tr.hidden = !!term && tr.textContent.toLowerCase().indexOf(term) === -1;
      });
    }, 180));

    quick.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { quick.value = ''; quick.dispatchEvent(new Event('input')); }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) {
        e.preventDefault();
        quick.focus();
      }
    });
  })();

  /* ---------- 6. Urutkan kolom ---------- */
  $$('table.grid[data-filterable]').forEach(function (tbl) {
    $$('thead th', tbl).forEach(function (th, idx) {
      th.addEventListener('click', function () {
        var dir = th.getAttribute('data-sort-dir') === 'asc' ? 'desc' : 'asc';
        $$('thead th', tbl).forEach(function (o) { o.removeAttribute('data-sort-dir'); });
        th.setAttribute('data-sort-dir', dir);

        var body = $('tbody', tbl);
        if (!body) return;
        var rows = $$('tr', body).filter(function (r) { return !r.hasAttribute('data-empty'); });

        rows.sort(function (a, b) {
          var A = cell(a, idx), B = cell(b, idx);
          var nA = num(A), nB = num(B);
          var cmp = (!isNaN(nA) && !isNaN(nB)) ? nA - nB : A.localeCompare(B, 'id', { numeric: true });
          return dir === 'asc' ? cmp : -cmp;
        });
        rows.forEach(function (r) { body.appendChild(r); });
      });
    });
  });

  function cell(r, i) { var c = r.children[i]; return c ? c.textContent.trim() : ''; }
  function num(s) {
    var c = s.replace(/[^\d.,-]/g, '').replace(/\./g, '').replace(',', '.');
    var n = parseFloat(c);
    return isNaN(n) ? NaN : n;
  }

  /* ---------- 7. Salin nilai sensitif ---------- */
  document.addEventListener('click', function (e) {
    var el = e.target.closest && e.target.closest('.secret');
    if (!el) return;
    copy(el.getAttribute('data-value') || el.textContent).then(
      function () { toast('Disalin ke clipboard', 'ok'); },
      function () { toast('Gagal menyalin', 'error'); }
    );
  });

  function copy(t) {
    if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(t);
    return new Promise(function (res, rej) {
      var a = document.createElement('textarea');
      a.value = t; a.style.position = 'fixed'; a.style.opacity = '0';
      document.body.appendChild(a); a.select();
      try { document.execCommand('copy') ? res() : rej(); } catch (err) { rej(err); }
      a.remove();
    });
  }

  /* ---------- 8. Double-submit guard ---------- */
  $$('form[method=post]').forEach(function (f) {
    f.addEventListener('submit', function () {
      var b = $('button[type=submit]', f);
      if (b) setTimeout(function () { b.classList.add('is-loading'); }, 0);
      f.dataset.submitted = '1';
    });
  });

  /* ---------- 9. Kekuatan password ---------- */
  $$('input[type=password][name*=password]').forEach(function (inp) {
    var min = parseInt(inp.getAttribute('minlength') || '8', 10);
    var hint = document.createElement('small');
    hint.className = 'hint';
    inp.parentNode.insertBefore(hint, inp.nextSibling);
    hint.textContent = 'Minimal ' + min + ' karakter.';

    inp.addEventListener('input', function () {
      var v = inp.value;
      if (!v) { hint.textContent = 'Minimal ' + min + ' karakter.'; hint.style.color = ''; inp.setCustomValidity(''); return; }

      var pool = 0;
      if (/[a-z]/.test(v)) pool += 26;
      if (/[A-Z]/.test(v)) pool += 26;
      if (/[0-9]/.test(v)) pool += 10;
      if (/[^A-Za-z0-9]/.test(v)) pool += 33;
      var ent = v.length * (Math.log(pool || 26) / Math.LN2);

      var label, tone;
      if (v.length < min || ent < 40) { label = 'Lemah'; tone = 'danger'; }
      else if (ent < 60) { label = 'Cukup — ' + Math.round(ent) + ' bit entropi'; tone = 'warn'; }
      else { label = 'Kuat — ' + Math.round(ent) + ' bit entropi'; tone = 'ok'; }

      hint.textContent = label;
      hint.style.color = 'var(--' + tone + ')';
      inp.setCustomValidity(v.length < min ? 'Minimal ' + min + ' karakter.' : '');
    });
  });

  /* ---------- 10. Sorot baris yang diedit ---------- */
  (function () {
    var m = /[?&]edit=([^&]+)/.exec(location.search);
    if (!m) return;
    var id = decodeURIComponent(m[1]);
    $$('table.grid tbody tr').forEach(function (tr) {
      var c = tr.children[0];
      if (c && c.textContent.trim() === id) {
        tr.style.background = 'color-mix(in srgb,var(--brand) 20%,var(--surface))';
        tr.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
    });
  })();

  /* ---------- 11. Jam footer ---------- */
  (function () {
    var el = $('#clock');
    if (!el) return;
    var tick = function () {
      el.textContent = new Date().toLocaleString('id-ID', {
        weekday: 'short', day: '2-digit', month: 'short',
        hour: '2-digit', minute: '2-digit', second: '2-digit'
      });
    };
    tick();
    setInterval(tick, 1000);
  })();

  function debounce(fn, ms) {
    var t;
    return function () {
      var a = arguments, c = this;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(c, a); }, ms);
    };
  }
})();