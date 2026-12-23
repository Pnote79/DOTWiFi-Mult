package online.kwhotspot.info;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.view.WindowInsetsController;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import java.net.HttpURLConnection;
import java.net.URL;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicInteger;

public class MainActivity extends Activity {
    private static final String[] SERVER_URLS = new String[] {
        "https://info.kwhotspot.online",
        "http://192.168.45.254:8080",
        "http://172.17.0.252:8008"
    };
    private static final String ADMIN_PHONE = "081328969125";
    private static final String ADMIN_WA    = "6281328969125";
    private static final String CHANNEL_ID  = "kwhotspot_alerts";
    private static final int REQ_NOTIF      = 1001;
    private static final int REQ_FILE       = 1002;

    private WebView webView;
    private LinearLayout loadingView;
    private TextView loadingStatus;
    private LinearLayout errorView;
    private TextView errorDetail;

    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());
    private final AtomicInteger notifySeq = new AtomicInteger(100);

    private int currentServerIndex = 0;
    private boolean pageLoadedOnce = false;
    private long lastBackPressMs = 0L;
    private ValueCallback<Uri[]> filePathCallback;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            WindowManager.LayoutParams lpWin = getWindow().getAttributes();
            lpWin.layoutInDisplayCutoutMode = WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES;
            getWindow().setAttributes(lpWin);
        }
        createNotificationChannel();
        requestNotificationPermission();

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.parseColor("#0F172A"));

        webView = new WebView(this);
        setupWebView();
        root.addView(webView, new FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT
        ));

        loadingView = buildLoadingOverlay();
        root.addView(loadingView, new FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT
        ));

        errorView = buildErrorOverlay();
        errorView.setVisibility(View.GONE);
        root.addView(errorView, new FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT
        ));

        setContentView(root);
        applyFullScreen();

        String targetFromNotif = getIntent() != null ? getIntent().getStringExtra("notif_url") : null;
        if (targetFromNotif != null && !targetFromNotif.isEmpty()) {
            loadingView.setVisibility(View.GONE);
            webView.loadUrl(targetFromNotif);
        } else {
            startSequentialConnect(0);
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        String url = intent != null ? intent.getStringExtra("notif_url") : null;
        if (url != null && !url.isEmpty() && webView != null) {
            webView.loadUrl(url);
        }
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) {
            applyFullScreen();
        }
    }

    @SuppressWarnings("deprecation")
    private void applyFullScreen() {
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                getWindow().setDecorFitsSystemWindows(false);
                WindowInsetsController ctrl = getWindow().getInsetsController();
                if (ctrl != null) {
                    ctrl.hide(WindowInsets.Type.statusBars() | WindowInsets.Type.navigationBars());
                    ctrl.setSystemBarsBehavior(WindowInsetsController.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
                }
            } else {
                getWindow().getDecorView().setSystemUiVisibility(
                    View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                    | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                    | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                    | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                    | View.SYSTEM_UI_FLAG_FULLSCREEN
                    | View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
                );
            }
        } catch (Throwable ignored) {}
    }

    @SuppressLint("SetJavaScriptEnabled")
    @SuppressWarnings("deprecation")
    private void setupWebView() {
        webView.setBackgroundColor(Color.parseColor("#0F172A"));
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            webView.setImportantForAutofill(View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS);
        }

        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        cm.setAcceptThirdPartyCookies(webView, true);

        WebSettings s = webView.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setSaveFormData(false);
        s.setSavePassword(false);
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setSupportZoom(true);
        s.setBuiltInZoomControls(true);
        s.setDisplayZoomControls(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE);
        s.setCacheMode(WebSettings.LOAD_DEFAULT);

        webView.addJavascriptInterface(new NotificationBridge(), "AndroidNotify");

        webView.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            try {
                DownloadManager.Request req = new DownloadManager.Request(Uri.parse(url));
                String fileName = URLUtil.guessFileName(url, contentDisposition, mimeType);
                req.setMimeType(mimeType);
                String cookies = CookieManager.getInstance().getCookie(url);
                if (cookies != null) req.addRequestHeader("Cookie", cookies);
                req.addRequestHeader("User-Agent", userAgent);
                req.setTitle(fileName);
                req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, fileName);
                DownloadManager dm = (DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE);
                if (dm != null) {
                    dm.enqueue(req);
                    Toast.makeText(this, "Mengunduh " + fileName, Toast.LENGTH_SHORT).show();
                }
            } catch (Exception e) {
                Toast.makeText(this, "Gagal mengunduh file", Toast.LENGTH_SHORT).show();
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> filePathCb, FileChooserParams params) {
                if (filePathCallback != null) {
                    filePathCallback.onReceiveValue(null);
                }
                filePathCallback = filePathCb;
                try {
                    startActivityForResult(params.createIntent(), REQ_FILE);
                    return true;
                } catch (Exception e) {
                    filePathCallback = null;
                    return false;
                }
            }
        });

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                CookieManager.getInstance().flush();
                pageLoadedOnce = true;
                loadingView.setVisibility(View.GONE);
                errorView.setVisibility(View.GONE);
                injectNotificationPolyfill(view);
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                super.onReceivedError(view, request, error);
                if (request != null && request.isForMainFrame() && !pageLoadedOnce) {
                    startSequentialConnect(currentServerIndex + 1);
                }
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
                super.onReceivedHttpError(view, request, errorResponse);
                if (request != null && request.isForMainFrame() && !pageLoadedOnce
                        && errorResponse != null && errorResponse.getStatusCode() >= 500) {
                    startSequentialConnect(currentServerIndex + 1);
                }
            }
        });
    }

    private void injectNotificationPolyfill(WebView view) {
        String js = "(function(){"
            + "if(window.__kwNotifPatched)return;"
            + "window.__kwNotifPatched=true;"
            + "function NativeNotif(title,opts){"
            + "  opts=opts||{};"
            + "  try{AndroidNotify.show(String(title||'KWHotspot Info'),String(opts.body||''),String((opts.data&&opts.data.url)||window.location.href));}catch(e){}"
            + "}"
            + "NativeNotif.permission='granted';"
            + "NativeNotif.requestPermission=function(cb){if(cb)cb('granted');return Promise.resolve('granted');};"
            + "NativeNotif.prototype.close=function(){};"
            + "window.Notification=NativeNotif;"
            + "window.addEventListener('doit:agenda-live',function(ev){"
            + "  var d=ev&&ev.detail;if(!d||!Array.isArray(d.items))return;"
            + "  window.__kwSeenIds=window.__kwSeenIds||{};"
            + "  d.items.slice(0,3).forEach(function(it){"
            + "    var id=String(it.id||'');if(!id||window.__kwSeenIds[id])return;"
            + "    window.__kwSeenIds[id]=true;"
            + "    if(it.is_new){"
            + "      AndroidNotify.show((it.type_label||'Agenda Baru')+': '+(it.customer_name||'-'),String(it.title||it.notes||''),window.DOIT_AGENDA_URL||window.location.href);"
            + "    }"
            + "  });"
            + "});"
            + "})();";
        view.evaluateJavascript(js, null);
    }

    private void startSequentialConnect(int index) {
        if (index >= SERVER_URLS.length) {
            showAllFailedWarning();
            return;
        }
        currentServerIndex = index;
        pageLoadedOnce = false;
        final String target = SERVER_URLS[index];
        errorView.setVisibility(View.GONE);
        loadingView.setVisibility(View.VISIBLE);
        loadingStatus.setText("Menghubungkan ke server...");

        executor.execute(() -> {
            boolean reachable = probeUrl(target);
            mainHandler.post(() -> {
                if (isFinishing() || isDestroyed()) return;
                if (reachable) {
                    loadingStatus.setText("Memuat halaman...");
                    webView.loadUrl(target);
                } else {
                    startSequentialConnect(index + 1);
                }
            });
        });
    }

    private boolean probeUrl(String rawUrl) {
        HttpURLConnection conn = null;
        try {
            URL url = new URL(rawUrl);
            conn = (HttpURLConnection) url.openConnection();
            conn.setInstanceFollowRedirects(true);
            conn.setConnectTimeout(4500);
            conn.setReadTimeout(4500);
            conn.setRequestMethod("GET");
            int code = conn.getResponseCode();
            return code >= 200 && code < 500;
        } catch (Exception e) {
            return false;
        } finally {
            if (conn != null) conn.disconnect();
        }
    }

    private void showAllFailedWarning() {
        loadingView.setVisibility(View.GONE);
        errorDetail.setText(
            "Server tidak dapat diakses.\n\n"
            + "⚠️ Hubungi ADMIN " + ADMIN_PHONE
        );
        errorView.setVisibility(View.VISIBLE);
    }

    private LinearLayout buildLoadingOverlay() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(48, 48, 48, 48);
        box.setBackgroundColor(Color.parseColor("#0F172A"));

        ProgressBar pb = new ProgressBar(this);
        box.addView(pb);

        loadingStatus = new TextView(this);
        loadingStatus.setTextColor(Color.parseColor("#E2E8F0"));
        loadingStatus.setTextSize(15f);
        loadingStatus.setGravity(Gravity.CENTER);
        loadingStatus.setPadding(0, 28, 0, 0);
        box.addView(loadingStatus);
        return box;
    }

    private LinearLayout buildErrorOverlay() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(56, 56, 56, 56);
        box.setBackgroundColor(Color.parseColor("#0F172A"));

        TextView icon = new TextView(this);
        icon.setText("⚠️");
        icon.setTextSize(46f);
        icon.setGravity(Gravity.CENTER);
        box.addView(icon);

        TextView title = new TextView(this);
        title.setText("Koneksi Server Gagal");
        title.setTextColor(Color.WHITE);
        title.setTextSize(20f);
        title.setGravity(Gravity.CENTER);
        title.setPadding(0, 16, 0, 12);
        box.addView(title);

        errorDetail = new TextView(this);
        errorDetail.setTextColor(Color.parseColor("#FCA5A5"));
        errorDetail.setTextSize(14f);
        errorDetail.setGravity(Gravity.CENTER);
        errorDetail.setPadding(0, 0, 0, 32);
        box.addView(errorDetail);

        Button waBtn = makeButton("📞 Hubungi ADMIN " + ADMIN_PHONE, "#16A34A", () -> {
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse("https://wa.me/" + ADMIN_WA));
            try {
                startActivity(i);
            } catch (Exception e) {
                startActivity(new Intent(Intent.ACTION_DIAL, Uri.parse("tel:" + ADMIN_PHONE)));
            }
        });
        box.addView(waBtn);

        Button retryBtn = makeButton("🔄 Coba Lagi", "#2563EB", () -> startSequentialConnect(0));
        box.addView(retryBtn);

        return box;
    }

    private Button makeButton(String text, String hexColor, Runnable onClick) {
        Button btn = new Button(this);
        btn.setText(text);
        btn.setAllCaps(false);
        btn.setTextColor(Color.WHITE);
        btn.setTextSize(15f);
        btn.setPadding(36, 22, 36, 22);
        GradientDrawable bg = new GradientDrawable();
        bg.setColor(Color.parseColor(hexColor));
        bg.setCornerRadius(20f);
        btn.setBackground(bg);
        btn.setOnClickListener(v -> onClick.run());
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.WRAP_CONTENT
        );
        lp.bottomMargin = 18;
        btn.setLayoutParams(lp);
        return btn;
    }

    private void createNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel ch = new NotificationChannel(
                CHANNEL_ID,
                "Notifikasi KWHotspot",
                NotificationManager.IMPORTANCE_HIGH
            );
            ch.setDescription("Notifikasi PSB, Gangguan, Deposit, dan Info KWHotspot");
            ch.enableVibration(true);
            NotificationManager nm = getSystemService(NotificationManager.class);
            if (nm != null) nm.createNotificationChannel(ch);
        }
    }

    private void requestNotificationPermission() {
        if (Build.VERSION.SDK_INT >= 33) {
            if (checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                requestPermissions(new String[] { Manifest.permission.POST_NOTIFICATIONS }, REQ_NOTIF);
            }
        }
    }

    private void showNativeNotification(String title, String body, String url) {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;
        if (Build.VERSION.SDK_INT >= 33
                && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            return;
        }
        Intent openIntent = new Intent(this, MainActivity.class);
        openIntent.putExtra("notif_url", url);
        openIntent.addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        int flags = PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE;
        PendingIntent pi = PendingIntent.getActivity(this, notifySeq.get(), openIntent, flags);

        android.app.Notification.Builder b = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O
            ? new android.app.Notification.Builder(this, CHANNEL_ID)
            : new android.app.Notification.Builder(this);

        b.setSmallIcon(android.R.drawable.stat_notify_more)
         .setContentTitle(title != null && !title.isEmpty() ? title : "KWHotspot Info")
         .setContentText(body != null ? body : "")
         .setAutoCancel(true)
         .setContentIntent(pi);

        nm.notify(notifySeq.incrementAndGet(), b.build());
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == REQ_FILE && filePathCallback != null) {
            Uri[] results = null;
            if (resultCode == RESULT_OK && data != null && data.getData() != null) {
                results = new Uri[] { data.getData() };
            }
            filePathCallback.onReceiveValue(results);
            filePathCallback = null;
        }
    }

    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
            return;
        }
        long now = System.currentTimeMillis();
        if (now - lastBackPressMs < 2000) {
            super.onBackPressed();
        } else {
            lastBackPressMs = now;
            Toast.makeText(this, "Tekan sekali lagi untuk keluar", Toast.LENGTH_SHORT).show();
        }
    }

    @Override
    protected void onDestroy() {
        executor.shutdownNow();
        if (webView != null) {
            webView.destroy();
            webView = null;
        }
        super.onDestroy();
    }

    final class NotificationBridge {
        @JavascriptInterface
        public void show(String title, String body, String url) {
            mainHandler.post(() -> showNativeNotification(title, body, url));
        }
    }
}
