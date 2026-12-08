package com.pfcumobile.app;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.Context;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.os.Build;
import android.os.Bundle;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.View;
import android.view.Window;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.WebSettings;
import android.webkit.WebView;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.WebViewListener;

public class MainActivity extends BridgeActivity {

    public class NativeShellBridge {
        @JavascriptInterface
        public boolean isPushReady() {
            try {
                int senderId = getResources().getIdentifier("gcm_defaultSenderId", "string", getPackageName());
                if (senderId == 0) return false;
                Class<?> fbClass = Class.forName("com.google.firebase.FirebaseApp");
                Object apps = fbClass.getMethod("getApps", android.content.Context.class).invoke(null, MainActivity.this);
                return apps instanceof java.util.List && !((java.util.List<?>) apps).isEmpty();
            } catch (Throwable ignored) {
                return false;
            }
        }

        @JavascriptInterface
        public String getAppId() {
            try {
                return getPackageName();
            } catch (Throwable ignored) {
                return "";
            }
        }

        @JavascriptInterface
        public String getAppName() {
            try {
                return getString(R.string.app_name);
            } catch (Throwable ignored) {
                return "";
            }
        }

        @JavascriptInterface
        public void printPage() {
            try {
                final WebView webView = getBridge() != null ? getBridge().getWebView() : null;
                if (webView == null) return;
                ((BridgeActivity) MainActivity.this).runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        try {
                            PrintManager pm = (PrintManager) getSystemService(Context.PRINT_SERVICE);
                            if (pm == null) return;
                            String jobName = getAppName() + " Receipt";
                            PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter(jobName);
                            pm.print(jobName, adapter, new PrintAttributes.Builder().build());
                        } catch (Throwable ignored) {
                        }
                    }
                });
            } catch (Throwable ignored) {
            }
        }
    }

    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        configureSystemBarsAndInsets();
        configureWebView();
        requestNativeRuntimePermissions();
    }

    private void requestNativeRuntimePermissions() {
        try {
            if (Build.VERSION.SDK_INT >= 33) {
                if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS)
                        != PackageManager.PERMISSION_GRANTED) {
                    ActivityCompat.requestPermissions(
                        this,
                        new String[]{Manifest.permission.POST_NOTIFICATIONS},
                        1001
                    );
                }
            }
        } catch (Throwable ignored) {
        }
    }

    @Override
    public void onResume() {
        super.onResume();
        try {
            if (getBridge() != null && getBridge().getWebView() != null) {
                WebView webView = getBridge().getWebView();
                webView.requestFocus();
                webView.invalidate();
            }
            CookieManager.getInstance().flush();
        } catch (Throwable ignored) {
        }
    }

    @SuppressWarnings("deprecation")
    private void configureSystemBarsAndInsets() {
        try {
            Window window = getWindow();
            int statusColor = resolveColorSafely(R.color.colorPrimaryDark, Color.parseColor("#003A6B"));
            int navColor = resolveColorSafely(R.color.nav_bar_color, Color.parseColor("#0F172A"));

            WindowCompat.setDecorFitsSystemWindows(window, false);
            window.setStatusBarColor(statusColor);
            window.setNavigationBarColor(navColor);

            WindowInsetsControllerCompat controller =
                WindowCompat.getInsetsController(window, window.getDecorView());
            if (controller != null) {
                controller.setAppearanceLightStatusBars(false);
                controller.setAppearanceLightNavigationBars(false);
            }

            View content = findViewById(android.R.id.content);
            if (content != null) {
                content.setBackgroundColor(statusColor);
                ViewCompat.setOnApplyWindowInsetsListener(content, (view, windowInsets) -> {
                    Insets sys = windowInsets.getInsets(
                        WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout()
                    );
                    Insets ime = windowInsets.getInsets(WindowInsetsCompat.Type.ime());
                    int bottomInset = Math.max(sys.bottom, ime.bottom);
                    view.setPadding(sys.left, sys.top, sys.right, bottomInset);
                    return WindowInsetsCompat.CONSUMED;
                });
                ViewCompat.requestApplyInsets(content);
            }
        } catch (Throwable ignored) {
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void configureWebView() {
        try {
            if (getBridge() == null || getBridge().getWebView() == null) return;
            WebView webView = getBridge().getWebView();

            webView.setOverScrollMode(View.OVER_SCROLL_NEVER);
            webView.setVerticalScrollBarEnabled(false);
            webView.setHorizontalScrollBarEnabled(false);

            WebSettings settings = webView.getSettings();
            if (settings != null) {
                settings.setJavaScriptEnabled(true);
                settings.setDomStorageEnabled(true);
                settings.setDatabaseEnabled(true);
                settings.setCacheMode(WebSettings.LOAD_DEFAULT);
                settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    settings.setSafeBrowsingEnabled(true);
                }
            }

            CookieManager cookies = CookieManager.getInstance();
            cookies.setAcceptCookie(true);
            cookies.setAcceptThirdPartyCookies(webView, true);

            webView.addJavascriptInterface(new NativeShellBridge(), "NativeShell");

            getBridge().addWebViewListener(new WebViewListener() {
                @Override
                public boolean onRenderProcessGone(WebView view, RenderProcessGoneDetail detail) {
                    try {
                        if (view != null) {
                            view.post(() -> {
                                try {
                                    view.reload();
                                } catch (Throwable ignored) {
                                }
                            });
                            return true;
                        }
                    } catch (Throwable ignored) {
                    }
                    return false;
                }
            });
        } catch (Throwable ignored) {
        }
    }

    private int resolveColorSafely(int resId, int fallback) {
        try {
            return ContextCompat.getColor(this, resId);
        } catch (Throwable ignored) {
            return fallback;
        }
    }
}
