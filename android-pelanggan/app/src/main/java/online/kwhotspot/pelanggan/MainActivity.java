package online.kwhotspot.pelanggan;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.Typeface;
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
import android.view.WindowManager;
import android.webkit.CookieManager;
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
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import java.net.HttpURLConnection;
import java.net.URL;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public class MainActivity extends Activity {
    private static final String[] SERVER_URLS = new String[] {
        "http://192.168.45.252/Pelanggan",
        "https://info.kwhotspot.online/Pelanggan"
    };
    private static final String[] SERVER_LABELS = new String[] {
        "Jaringan Lokal (Wi-Fi)",
        "Server Online"
    };
    private static final int[] SERVER_TIMEOUTS = new int[] {
        2500,
        5000
    };

    private static final String ADMIN_PHONE = "081328969125";
    private static final String ADMIN_WA    = "6281328969125";
    private static final int REQ_FILE       = 1002;

    private WebView webView;
    private LinearLayout loadingView;
    private TextView loadingStatus;
    private TextView loadingSub;
    private ScrollView errorView;
    private TextView errorTitle;
    private TextView errorDetail;
    private TextView errorHint;

    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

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
        getWindow().setStatusBarColor(Color.parseColor("#0F172A"));
        getWindow().setNavigationBarColor(Color.parseColor("#0F172A"));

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
        startSequentialConnect(0);
    }

    @SuppressLint("SetJavaScriptEnabled")
    @SuppressWarnings("deprecation")
    private void setupWebView() {
        webView.setBackgroundColor(Color.parseColor("#F1F5F9"));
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
        s.setSupportZoom(false);
        s.setBuiltInZoomControls(false);
        s.setDisplayZoomControls(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE);
        s.setCacheMode(WebSettings.LOAD_DEFAULT);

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
                Toast.makeText(this, "Gagal mengunduh file. Hubungi Admin " + ADMIN_PHONE, Toast.LENGTH_LONG).show();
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
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                if (request == null || request.getUrl() == null) return false;
                Uri uri = request.getUrl();
                String scheme = uri.getScheme() != null ? uri.getScheme().toLowerCase() : "";
                String host = uri.getHost() != null ? uri.getHost().toLowerCase() : "";
                if ("tel".equals(scheme) || "mailto".equals(scheme) || "whatsapp".equals(scheme)
                        || host.contains("wa.me") || host.contains("api.whatsapp.com")) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, uri));
                    } catch (Exception e) {
                        Toast.makeText(MainActivity.this, "Hubungi Admin: " + ADMIN_PHONE, Toast.LENGTH_SHORT).show();
                    }
                    return true;
                }
                return false;
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                if (url != null && url.startsWith("http")) {
                    CookieManager.getInstance().flush();
                    pageLoadedOnce = true;
                    loadingView.setVisibility(View.GONE);
                    errorView.setVisibility(View.GONE);
                }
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

    private void startSequentialConnect(int index) {
        if (index >= SERVER_URLS.length) {
            showAllFailedWarning();
            return;
        }
        currentServerIndex = index;
        pageLoadedOnce = false;
        final String target = SERVER_URLS[index];
        final String label = SERVER_LABELS[index];
        final int timeout = SERVER_TIMEOUTS[index];

        errorView.setVisibility(View.GONE);
        loadingView.setVisibility(View.VISIBLE);
        loadingStatus.setText("Menghubungkan ke " + label + "...");
        loadingSub.setText(index == 0 ? "Mencari jalur lokal tercepat" : "Mencoba jalur online cadangan");

        executor.execute(() -> {
            boolean reachable = probeUrl(target, timeout);
            mainHandler.post(() -> {
                if (isFinishing() || isDestroyed()) return;
                if (reachable) {
                    loadingStatus.setText("Memuat Portal Pelanggan...");
                    loadingSub.setText(label);
                    webView.loadUrl(target);
                } else {
                    startSequentialConnect(index + 1);
                }
            });
        });
    }

    private boolean probeUrl(String rawUrl, int timeoutMs) {
        HttpURLConnection conn = null;
        try {
            URL url = new URL(rawUrl);
            conn = (HttpURLConnection) url.openConnection();
            conn.setInstanceFollowRedirects(true);
            conn.setConnectTimeout(timeoutMs);
            conn.setReadTimeout(timeoutMs);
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
        errorTitle.setText("Oops! Koneksi Terputus");
        errorDetail.setText("Tidak dapat terhubung ke server lokal maupun online saat ini.");
        errorHint.setText("Pastikan HP terhubung ke Wi-Fi KWHotspot atau paket data aktif, lalu coba lagi.");
        errorView.setVisibility(View.VISIBLE);
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    private GradientDrawable roundRect(String fillHex, int radiusDp, String strokeHex, int strokeDp) {
        GradientDrawable gd = new GradientDrawable();
        gd.setColor(Color.parseColor(fillHex));
        gd.setCornerRadius(dp(radiusDp));
        if (strokeHex != null && strokeDp > 0) {
            gd.setStroke(dp(strokeDp), Color.parseColor(strokeHex));
        }
        return gd;
    }

    private LinearLayout buildLoadingOverlay() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(dp(28), dp(28), dp(28), dp(28));
        GradientDrawable bg = new GradientDrawable(
            GradientDrawable.Orientation.TOP_BOTTOM,
            new int[] { Color.parseColor("#0F172A"), Color.parseColor("#172554") }
        );
        box.setBackground(bg);

        LinearLayout iconWrap = new LinearLayout(this);
        iconWrap.setGravity(Gravity.CENTER);
        iconWrap.setBackground(roundRect("#1E3A8A", 22, "#38BDF8", 1));
        LinearLayout.LayoutParams iconLp = new LinearLayout.LayoutParams(dp(76), dp(76));
        iconLp.bottomMargin = dp(20);
        iconWrap.setLayoutParams(iconLp);

        TextView logo = new TextView(this);
        logo.setText("📶");
        logo.setTextSize(34f);
        logo.setGravity(Gravity.CENTER);
        iconWrap.addView(logo);
        box.addView(iconWrap);

        TextView brand = new TextView(this);
        brand.setText("KWHotspot Pelanggan");
        brand.setTextColor(Color.WHITE);
        brand.setTextSize(21f);
        brand.setTypeface(Typeface.DEFAULT_BOLD);
        brand.setGravity(Gravity.CENTER);
        brand.setPadding(0, 0, 0, dp(22));
        box.addView(brand);

        ProgressBar pb = new ProgressBar(this);
        box.addView(pb);

        loadingStatus = new TextView(this);
        loadingStatus.setTextColor(Color.parseColor("#E2E8F0"));
        loadingStatus.setTextSize(15f);
        loadingStatus.setTypeface(Typeface.DEFAULT_BOLD);
        loadingStatus.setGravity(Gravity.CENTER);
        loadingStatus.setPadding(0, dp(18), 0, dp(4));
        box.addView(loadingStatus);

        loadingSub = new TextView(this);
        loadingSub.setTextColor(Color.parseColor("#93C5FD"));
        loadingSub.setTextSize(12.5f);
        loadingSub.setGravity(Gravity.CENTER);
        box.addView(loadingSub);

        return box;
    }

    private ScrollView buildErrorOverlay() {
        ScrollView scroll = new ScrollView(this);
        scroll.setFillViewport(true);
        GradientDrawable bg = new GradientDrawable(
            GradientDrawable.Orientation.TOP_BOTTOM,
            new int[] { Color.parseColor("#0F172A"), Color.parseColor("#1E1B4B") }
        );
        scroll.setBackground(bg);

        LinearLayout outer = new LinearLayout(this);
        outer.setOrientation(LinearLayout.VERTICAL);
        outer.setGravity(Gravity.CENTER);
        outer.setPadding(dp(20), dp(28), dp(20), dp(28));

        LinearLayout card = new LinearLayout(this);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setGravity(Gravity.CENTER_HORIZONTAL);
        card.setPadding(dp(22), dp(26), dp(22), dp(24));
        card.setBackground(roundRect("#1E293B", 22, "#334155", 1));
        card.setElevation(dp(8));

        LinearLayout badgeWrap = new LinearLayout(this);
        badgeWrap.setGravity(Gravity.CENTER);
        badgeWrap.setBackground(roundRect("#450A0A", 99, "#EF4444", 1));
        LinearLayout.LayoutParams badgeLp = new LinearLayout.LayoutParams(dp(72), dp(72));
        badgeLp.bottomMargin = dp(16);
        badgeWrap.setLayoutParams(badgeLp);

        TextView icon = new TextView(this);
        icon.setText("⚠");
        icon.setTextColor(Color.parseColor("#FCA5A5"));
        icon.setTextSize(34f);
        icon.setGravity(Gravity.CENTER);
        badgeWrap.addView(icon);
        card.addView(badgeWrap);

        errorTitle = new TextView(this);
        errorTitle.setText("Oops! Koneksi Terputus");
        errorTitle.setTextColor(Color.WHITE);
        errorTitle.setTextSize(20f);
        errorTitle.setTypeface(Typeface.DEFAULT_BOLD);
        errorTitle.setGravity(Gravity.CENTER);
        card.addView(errorTitle);

        errorDetail = new TextView(this);
        errorDetail.setTextColor(Color.parseColor("#FCA5A5"));
        errorDetail.setTextSize(14f);
        errorDetail.setGravity(Gravity.CENTER);
        errorDetail.setPadding(0, dp(8), 0, dp(6));
        card.addView(errorDetail);

        errorHint = new TextView(this);
        errorHint.setTextColor(Color.parseColor("#94A3B8"));
        errorHint.setTextSize(12.5f);
        errorHint.setGravity(Gravity.CENTER);
        errorHint.setPadding(0, 0, 0, dp(18));
        card.addView(errorHint);

        // Kotak info kontak Admin
        LinearLayout adminBox = new LinearLayout(this);
        adminBox.setOrientation(LinearLayout.VERTICAL);
        adminBox.setGravity(Gravity.CENTER);
        adminBox.setPadding(dp(16), dp(12), dp(16), dp(12));
        adminBox.setBackground(roundRect("#0F172A", 14, "#2563EB", 1));
        LinearLayout.LayoutParams adminLp = new LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.WRAP_CONTENT
        );
        adminLp.bottomMargin = dp(18);
        adminBox.setLayoutParams(adminLp);

        TextView adminLbl = new TextView(this);
        adminLbl.setText("BUTUH BANTUAN? HUBUNGI ADMIN");
        adminLbl.setTextColor(Color.parseColor("#93C5FD"));
        adminLbl.setTextSize(11f);
        adminLbl.setTypeface(Typeface.DEFAULT_BOLD);
        adminLbl.setGravity(Gravity.CENTER);
        adminBox.addView(adminLbl);

        TextView adminNum = new TextView(this);
        adminNum.setText(ADMIN_PHONE);
        adminNum.setTextColor(Color.WHITE);
        adminNum.setTextSize(20f);
        adminNum.setTypeface(Typeface.MONOSPACE, Typeface.BOLD);
        adminNum.setGravity(Gravity.CENTER);
        adminNum.setPadding(0, dp(4), 0, 0);
        adminBox.addView(adminNum);
        card.addView(adminBox);

        Button waBtn = makeButton("💬 Chat WhatsApp Admin", "#16A34A", () -> {
            String text = Uri.encode("Halo Admin, aplikasi KWHotspot Pelanggan tidak bisa terhubung ke server.");
            Intent i = new Intent(Intent.ACTION_VIEW, Uri.parse("https://wa.me/" + ADMIN_WA + "?text=" + text));
            try {
                startActivity(i);
            } catch (Exception e) {
                startActivity(new Intent(Intent.ACTION_DIAL, Uri.parse("tel:" + ADMIN_PHONE)));
            }
        });
        card.addView(waBtn);

        Button callBtn = makeButton("📞 Telepon Admin " + ADMIN_PHONE, "#334155", () -> {
            startActivity(new Intent(Intent.ACTION_DIAL, Uri.parse("tel:" + ADMIN_PHONE)));
        });
        card.addView(callBtn);

        Button retryBtn = makeButton("🔄 Coba Hubungkan Lagi", "#2563EB", () -> startSequentialConnect(0));
        LinearLayout.LayoutParams rLp = (LinearLayout.LayoutParams) retryBtn.getLayoutParams();
        rLp.bottomMargin = 0;
        retryBtn.setLayoutParams(rLp);
        card.addView(retryBtn);

        outer.addView(card, new LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.WRAP_CONTENT
        ));
        scroll.addView(outer);
        return scroll;
    }

    private Button makeButton(String text, String hexColor, Runnable onClick) {
        Button btn = new Button(this);
        btn.setText(text);
        btn.setAllCaps(false);
        btn.setTextColor(Color.WHITE);
        btn.setTextSize(14.5f);
        btn.setTypeface(Typeface.DEFAULT_BOLD);
        btn.setPadding(dp(18), dp(14), dp(18), dp(14));
        btn.setBackground(roundRect(hexColor, 14, null, 0));
        btn.setOnClickListener(v -> onClick.run());
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.WRAP_CONTENT
        );
        lp.bottomMargin = dp(10);
        btn.setLayoutParams(lp);
        return btn;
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
}
