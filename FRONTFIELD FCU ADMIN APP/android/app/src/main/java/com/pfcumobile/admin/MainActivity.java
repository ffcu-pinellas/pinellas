package com.pfcumobile.admin;

import android.webkit.WebView;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {

    @Override
    public void onResume() {
        super.onResume();

        // Force the WebView to refocus/redraw after resume (prevents a white-screen freeze).
        // Everything is guarded: the bridge or WebView may not be ready during early lifecycle.
        try {
            if (getBridge() != null && getBridge().getWebView() != null) {
                WebView webView = getBridge().getWebView();
                webView.requestFocus();
                webView.invalidate();
            }
        } catch (Throwable ignored) {
            // Never crash the app because of a cosmetic redraw.
        }
    }
}
