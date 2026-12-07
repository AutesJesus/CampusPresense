package com.campuspresense.user;

import android.Manifest;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.graphics.Insets;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.GeolocationPermissions;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.ProgressBar;
import android.widget.Toast;
import android.window.OnBackInvokedDispatcher;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;

/**
 * Campus Presence for students and employees: the user portal of the live site in a full-screen WebView.
 * Only user pages open here; staff pages (admin/) are blocked and lead back to the sign-in. Phone features
 * the portal uses are wired up: location (Route to safety), choosing photos (profile picture), call / text /
 * email links (hotlines), downloads, the back button, and an offline screen when the site can't be reached.
 * Campus alerts also arrive as push notifications (see PushService); tapping one opens its page here.
 */
public class MainActivity extends Activity {
    /** The site (res/values/strings.xml, set by build.ps1). The app is only a window around it, so site updates reach the app by themselves. */
    static String BASE;
    static String START;
    static String OFFLINE_START;
    static final int REQUEST_FILE = 1;
    static final int REQUEST_LOCATION = 2;
    static final int REQUEST_PRESENCE = 3;
    static final int REQUEST_NOTIFICATIONS = 4;
    static final int REQUEST_STARTUP = 5;
    static final int REQUEST_BACKGROUND = 6;
    /** The open app, so PushService can reach its page. */
    private static java.lang.ref.WeakReference<MainActivity> current = new java.lang.ref.WeakReference<>(null);
    /** This app launch already linked its push token to the signed-in account (reset when someone signs out). */
    private static volatile boolean pushLinked;

    private WebView web;
    private ProgressBar progress;
    private ValueCallback<Uri[]> fileCallback;
    private GeolocationPermissions.Callback locationCallback;
    private String locationOrigin;
    private String failedUrl;
    private int retries; // quiet retries of a page that failed to load (reset when a page loads)
    private boolean pageFailed;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        BASE = getString(R.string.server_url);
        START = BASE + "login.php";
        OFFLINE_START = BASE + "user/campus_map.php"; // opens without internet once saved on this phone
        // Test builds (pointing at a computer next to the phone) can be inspected from Chrome; the real app cannot.
        if (BASE.startsWith("http://localhost")) WebView.setWebContentsDebuggingEnabled(true);
        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.parseColor("#F5F4F2"));
        web = new WebView(this);
        progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setMax(100);
        progress.getProgressDrawable().setTint(Color.parseColor("#B4505A"));
        root.addView(web, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        FrameLayout.LayoutParams barParams = new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(3));
        root.addView(progress, barParams);
        setContentView(root);

        // Keep the page clear of the status bar, navigation bar and keyboard (Android draws edge to edge).
        if (Build.VERSION.SDK_INT >= 30) {
            root.setOnApplyWindowInsetsListener((view, insets) -> {
                Insets bars = insets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.ime() | WindowInsets.Type.displayCutout());
                view.setPadding(bars.left, bars.top, bars.right, bars.bottom);
                return WindowInsets.CONSUMED;
            });
        }

        WebSettings settings = web.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setGeolocationEnabled(true);
        settings.setLoadWithOverviewMode(true);
        settings.setUseWideViewPort(true);
        settings.setBuiltInZoomControls(false);
        settings.setMediaPlaybackRequiresUserGesture(true);
        settings.setAllowFileAccess(false);
        // The real version (versionName in app/build.gradle.kts): the site compares it with the uploaded APK's version
        // to show "Update available".
        String version = "1.0";
        try { version = getPackageManager().getPackageInfo(getPackageName(), 0).versionName; } catch (Exception ignored) { }
        settings.setUserAgentString(settings.getUserAgentString() + " CampusPresenseUser/" + version);
        CookieManager.getInstance().setAcceptCookie(true);
        // The "not a robot" check (Cloudflare Turnstile) runs in a frame from challenges.cloudflare.com and needs its
        // cookies there. The app only ever loads our own site, so allowing them is safe.
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, true);
        // Tells the site it's the app even for pages the site's offline helper fetches (those don't carry the
        // app's browser name), so saved and offline pages get the phone layout too.
        CookieManager.getInstance().setCookie(BASE, "campus_app=user; Max-Age=31536000; Path=/; SameSite=Lax");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                // Frames inside a page (the Cloudflare check) load where they are; only whole-page links are sorted out.
                if (!request.isForMainFrame()) return false;
                return handle(request.getUrl());
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                progress.setVisibility(View.GONE);
                if (!pageFailed && url != null && url.startsWith("http")) retries = 0;
                pageFailed = false;
                CookieManager.getInstance().flush();
                // Signed out (or about to sign in as someone else): link the push token again after the next sign-in.
                if (url != null && url.startsWith(BASE) && (url.contains("login.php") || url.contains("logout.php"))) pushLinked = false;
                if (url != null && url.startsWith(BASE + "user/")) { ensurePresenceDefault(); refreshPresenceConfig(); askBackgroundLocation(); }
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                android.util.Log.w("CampusPresense", "load error " + error.getErrorCode() + " " + error.getDescription() + " main=" + request.isForMainFrame() + " " + request.getUrl());
                if (!request.isForMainFrame()) return;
                pageFailed = true;
                String failed = request.getUrl().toString();
                // Right after the app starts, the first page can be tried before the site's offline helper
                // (service worker) is ready, so a saved page fails to open. Try again shortly before giving up.
                if (failed.startsWith(BASE + "user/") && retries < 2) {
                    retries++;
                    view.postDelayed(() -> view.loadUrl(failed), 600L * retries);
                    return;
                }
                showOffline(failed);
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                progress.setVisibility(newProgress < 100 ? View.VISIBLE : View.GONE);
                progress.setProgress(newProgress);
            }

            @Override
            public void onGeolocationPermissionsShowPrompt(String origin, GeolocationPermissions.Callback callback) {
                // Approximate-only location puts the map dot hundreds of metres off, so ask once per run to
                // upgrade to precise (Android 12+ shows its "Change to precise location" prompt).
                if (hasLocationPermission() && (hasPreciseLocation() || askedPrecise)) { callback.invoke(origin, true, false); return; }
                askedPrecise = true;
                locationOrigin = origin;
                locationCallback = callback;
                requestPermissions(new String[]{ Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION }, REQUEST_LOCATION);
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (fileCallback != null) fileCallback.onReceiveValue(null);
                fileCallback = callback;
                try {
                    startActivityForResult(params.createIntent(), REQUEST_FILE);
                } catch (ActivityNotFoundException e) {
                    fileCallback = null;
                    Toast.makeText(MainActivity.this, "No app found to choose a photo.", Toast.LENGTH_SHORT).show();
                    return false;
                }
                return true;
            }
        });
        // "Count me on campus" switch on the Profile page talks to the app through window.CampusApp.
        web.addJavascriptInterface(new AppBridge(), "CampusApp");
        web.setDownloadListener((url, userAgent, contentDisposition, mimeType, length) -> {
            try {
                DownloadManager.Request download = new DownloadManager.Request(Uri.parse(url));
                download.addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url));
                download.addRequestHeader("User-Agent", userAgent);
                String name = URLUtil.guessFileName(url, contentDisposition, mimeType);
                download.setTitle(name);
                download.setMimeType(mimeType);
                download.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                download.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
                lastDownload = ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(download);
                Toast.makeText(this, "Downloading " + name, Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                openOutside(Uri.parse(url));
            }
        });

        // Back: go back a page; at the first page, leave the app.
        if (Build.VERSION.SDK_INT >= 33) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(OnBackInvokedDispatcher.PRIORITY_DEFAULT, () -> {
                if (web.canGoBack()) web.goBack(); else finish();
            });
        }

        current = new java.lang.ref.WeakReference<>(this);
        PushService.createChannels(this);
        fetchPushToken();
        String pushLink = PushService.safeLink(getIntent().getStringExtra("link"));

        if (savedInstanceState != null) {
            web.restoreState(savedInstanceState);
        } else if (isOnline()) {
            // Opened from a push notification: go straight to its page (signing in first if needed).
            web.loadUrl(pushLink != null ? BASE + "user/" + pushLink : START);
        } else {
            // No internet: open the campus map saved on this phone (it was saved after signing in).
            web.loadUrl(OFFLINE_START);
            Toast.makeText(this, "You're offline. Showing the campus map saved on this phone.", Toast.LENGTH_LONG).show();
        }
        askStartupPermissionsOnce();
        // Was on before the app closed: keep counting (allowed while the app is open).
        if (PresenceService.isOn(this) && hasLocationPermission()) { startPresence(); CampusGeofence.register(this); }
    }

    // ---------- "Count me on campus" (inside / outside the fence on the account, see PresenceService) ----------

    /**
     * What the portal's pages can call: CampusApp.presenceOn(), CampusApp.setPresence(true|false) for "Count me on
     * campus", and the push-notification helpers (pushToken, pushRegistered, notificationsAllowed, allowNotifications,
     * askNotificationsOnce).
     */
    /** The last file the page downloaded (an app update), for its progress popup; -1 when none. */
    private volatile long lastDownload = -1;

    public class AppBridge {
        @android.webkit.JavascriptInterface
        public boolean presenceOn() { return PresenceService.isOn(MainActivity.this); }

        /**
         * App 1.11+: how the last download is going, for the download page's progress popup: 0–100 (percent),
         * 100 when it's complete, -1 while the size isn't known yet, -2 if it failed, -3 when there is no download.
         */
        @android.webkit.JavascriptInterface
        public int downloadProgress() {
            if (lastDownload < 0) return -3;
            DownloadManager manager = (DownloadManager) getSystemService(DOWNLOAD_SERVICE);
            try (android.database.Cursor row = manager.query(new DownloadManager.Query().setFilterById(lastDownload))) {
                if (row == null || !row.moveToFirst()) return -3;
                int status = row.getInt(row.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS));
                if (status == DownloadManager.STATUS_SUCCESSFUL) return 100;
                if (status == DownloadManager.STATUS_FAILED) return -2;
                long done = row.getLong(row.getColumnIndexOrThrow(DownloadManager.COLUMN_BYTES_DOWNLOADED_SO_FAR));
                long total = row.getLong(row.getColumnIndexOrThrow(DownloadManager.COLUMN_TOTAL_SIZE_BYTES));
                return total > 0 ? (int) Math.min(99, done * 100 / total) : -1;
            } catch (Exception e) {
                return -3;
            }
        }

        // No "Install now" (app 1.14): it needed the install-apps permission, which made Google Play Protect flag the app.
        // The person opens the downloaded update from the "Download complete" notification instead.

        @android.webkit.JavascriptInterface
        public void setPresence(boolean on) {
            // Remember a deliberate "off", so the app never switches it back on by itself.
            getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE).edit().putBoolean("presence_user_off", !on).apply();
            runOnUiThread(() -> { if (on) turnPresenceOn(); else turnPresenceOff(); });
        }

        /** This install's Firebase token, or "" when it isn't known yet or was already linked during this launch. */
        @android.webkit.JavascriptInterface
        public String pushToken() {
            if (pushLinked) return "";
            return getSharedPreferences(PushService.PREFS, MODE_PRIVATE).getString("token", "");
        }

        @android.webkit.JavascriptInterface
        public void pushRegistered() { pushLinked = true; }

        /** False when Android blocks this app's notifications (the Profile page then offers to allow them). */
        @android.webkit.JavascriptInterface
        public boolean notificationsAllowed() {
            android.app.NotificationManager manager = (android.app.NotificationManager) getSystemService(NOTIFICATION_SERVICE);
            return manager == null || manager.areNotificationsEnabled();
        }

        @android.webkit.JavascriptInterface
        public void allowNotifications() { runOnUiThread(MainActivity.this::allowNotificationsNow); }

        /**
         * App 1.13+: whether the quiet "Count me on campus" note shows. Android requires it while the app checks the
         * location in the background, but people may switch that one note off; counting carries on.
         */
        @android.webkit.JavascriptInterface
        public boolean countNoteShown() {
            if (android.os.Build.VERSION.SDK_INT < 26) return true;
            android.app.NotificationManager manager = (android.app.NotificationManager) getSystemService(NOTIFICATION_SERVICE);
            android.app.NotificationChannel channel = manager == null ? null : manager.getNotificationChannel(PresenceService.channel());
            return manager != null && manager.areNotificationsEnabled() && (channel == null || channel.getImportance() != android.app.NotificationManager.IMPORTANCE_NONE);
        }

        /** App 1.13+: opens Android's setting for just the "On-campus count" note, to switch it off (or back on). */
        @android.webkit.JavascriptInterface
        public void countNoteSettings() {
            runOnUiThread(() -> {
                try {
                    Intent intent = android.os.Build.VERSION.SDK_INT >= 26
                        ? new Intent(android.provider.Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS)
                            .putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, getPackageName())
                            .putExtra(android.provider.Settings.EXTRA_CHANNEL_ID, PresenceService.channel())
                        : new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()));
                    startActivity(intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
                } catch (Exception e) {
                    Toast.makeText(MainActivity.this, "Open Settings > Apps > Campus Presence > Notifications > On-campus count.", Toast.LENGTH_LONG).show();
                }
            });
        }

        @android.webkit.JavascriptInterface
        public void askNotificationsOnce() { runOnUiThread(MainActivity.this::askNotificationsOnceNow); }
    }

    // ---------- push notifications (see PushService) ----------

    /** Asks Firebase for this install's token; the open page links it to the account (campusPushReady). */
    private void fetchPushToken() {
        try {
            com.google.firebase.messaging.FirebaseMessaging.getInstance().getToken().addOnCompleteListener(task -> {
                if (!task.isSuccessful() || task.getResult() == null) return;
                String token = task.getResult();
                android.content.SharedPreferences prefs = getSharedPreferences(PushService.PREFS, MODE_PRIVATE);
                if (!token.equals(prefs.getString("token", ""))) {
                    prefs.edit().putString("token", token).apply();
                    pushLinked = false;
                }
                web.evaluateJavascript("window.campusPushReady && window.campusPushReady()", null);
            });
        } catch (Exception e) {
            android.util.Log.w("CampusPresense", "push token unavailable: " + e);
        }
    }

    /** Called by PushService when Firebase replaces the token. */
    static void pushTokenChanged() {
        pushLinked = false;
        MainActivity activity = current.get();
        if (activity != null) activity.runOnUiThread(() -> activity.web.evaluateJavascript("window.campusPushReady && window.campusPushReady()", null));
    }

    /** Called by PushService when a notification arrives while the app is open: update the bell now. */
    static void pushArrived() {
        MainActivity activity = current.get();
        if (activity != null) activity.runOnUiThread(() -> activity.web.evaluateJavascript("window.campusCheckNow && window.campusCheckNow()", null));
    }

    /** Android 13+ asks before an app may show notifications: ask once after signing in (if push is on in Profile). */
    private void askNotificationsOnceNow() {
        if (Build.VERSION.SDK_INT < 33 || checkSelfPermission("android.permission.POST_NOTIFICATIONS") == PackageManager.PERMISSION_GRANTED) return;
        android.content.SharedPreferences prefs = getSharedPreferences("campus", MODE_PRIVATE);
        if (prefs.getBoolean("asked_notifications", false)) return;
        prefs.edit().putBoolean("asked_notifications", true).apply();
        requestPermissions(new String[]{ "android.permission.POST_NOTIFICATIONS" }, REQUEST_NOTIFICATIONS);
    }

    /** "Allow notifications" on the Profile page: ask Android again, or open the app's notification settings. */
    private void allowNotificationsNow() {
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS") != PackageManager.PERMISSION_GRANTED
                && (!getSharedPreferences("campus", MODE_PRIVATE).getBoolean("asked_notifications", false) || shouldShowRequestPermissionRationale("android.permission.POST_NOTIFICATIONS"))) {
            getSharedPreferences("campus", MODE_PRIVATE).edit().putBoolean("asked_notifications", true).apply();
            requestPermissions(new String[]{ "android.permission.POST_NOTIFICATIONS" }, REQUEST_NOTIFICATIONS);
            return;
        }
        try {
            Intent settings = Build.VERSION.SDK_INT >= 26
                ? new Intent(android.provider.Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, getPackageName())
                : new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()));
            startActivity(settings);
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Open Settings > Apps > Campus Presence > Notifications.", Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        // A push notification was tapped while the app was already open.
        String link = PushService.safeLink(intent.getStringExtra("link"));
        if (link != null && web != null) web.loadUrl(BASE + "user/" + link);
    }

    @Override
    protected void onResume() {
        super.onResume();
        current = new java.lang.ref.WeakReference<>(this);
        if (web != null) web.evaluateJavascript("window.campusNotificationsChanged && window.campusNotificationsChanged()", null);
    }

    private void turnPresenceOn() {
        if (!hasLocationPermission()) {
            requestPermissions(new String[]{ Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION }, REQUEST_PRESENCE);
            return;
        }
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS") != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{ "android.permission.POST_NOTIFICATIONS" }, REQUEST_PRESENCE);
            // Counting works either way; the notification just stays hidden if this is refused.
        }
        final String cookies = CookieManager.getInstance().getCookie(BASE);
        final android.content.SharedPreferences prefs = getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE);
        final String device = prefs.getString("presence_device", "");
        new Thread(() -> {
            String error = null;
            try {
                java.net.HttpURLConnection http = (java.net.HttpURLConnection) new java.net.URL(BASE + "user/presence_token.php?consent=1" + (device.isEmpty() ? "" : "&device=" + device)).openConnection();
                http.setConnectTimeout(10000);
                http.setReadTimeout(10000);
                if (cookies != null) http.setRequestProperty("Cookie", cookies);
                int status = http.getResponseCode();
                if (status != 200) throw new Exception(status == 401 ? "Sign in first, then try again." : "The server said " + status);
                String body;
                try (InputStream in = http.getInputStream(); ByteArrayOutputStream out = new ByteArrayOutputStream()) {
                    byte[] buffer = new byte[4096];
                    int read;
                    while ((read = in.read(buffer)) > 0) out.write(buffer, 0, read);
                    body = out.toString(StandardCharsets.UTF_8.name());
                }
                org.json.JSONObject data = new org.json.JSONObject(body);
                prefs.edit()
                    .putString("presence_token", data.getString("token"))
                    .putString("presence_device", data.getString("device"))
                    .putString("presence_fence", data.getJSONArray("fence").toString())
                    .putString("presence_buildings", data.has("buildings") ? data.getJSONArray("buildings").toString() : "[]")
                    .putString("presence_grid", data.optJSONArray("grid") != null ? data.getJSONArray("grid").toString() : "[]")
                    .putFloat("presence_buffer", (float) data.optDouble("buffer", 0))
                    .putLong("presence_max_age", data.optLong("readingMaxAge", 86400))
                    .putLong("presence_config_at", System.currentTimeMillis())
                    .putString("presence_welcome", data.optString("welcome", "Welcome to EVSU!"))
                    .putString("presence_url", BASE + "presence_ping.php")
                    .putBoolean("presence_on", true)
                    .putBoolean("presence_linked", data.optBoolean("linked", false))
                    .apply();
            } catch (Exception e) {
                error = e.getMessage() == null ? "No connection" : e.getMessage();
            }
            final String problem = error;
            runOnUiThread(() -> {
                if (problem != null) {
                    Toast.makeText(this, "Couldn't turn it on: " + problem, Toast.LENGTH_LONG).show();
                    tellPage(false);
                    return;
                }
                startPresence();
                Toast.makeText(this, "On. Your phone now counts you in or out of campus.", Toast.LENGTH_SHORT).show();
                tellPage(true);
            });
        }).start();
    }

    private boolean presenceChecked;

    /**
     * "Count me on campus" is on by default in the app: once signed in, it is switched on (linked to the account) unless
     * the person turned it off themselves (presence_user_off). Installs still counting anonymously (before 1.7) are
     * re-linked. A one-time note says it is on and offers to turn it off.
     */
    private void ensurePresenceDefault() {
        android.content.SharedPreferences prefs = getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE);
        if (presenceChecked || prefs.getBoolean("presence_user_off", false) || !hasLocationPermission()) return;
        boolean on = PresenceService.isOn(this);
        if (on && prefs.getBoolean("presence_linked", false)) return;
        presenceChecked = true;
        if (on) stopService(new Intent(this, PresenceService.class)); // restarts fresh with the linked token
        turnPresenceOn();
        if (prefs.getBoolean("presence_default_noticed", false)) return;
        prefs.edit().putBoolean("presence_default_noticed", true).apply();
        new android.app.AlertDialog.Builder(this)
            .setTitle("Count me on campus is on")
            .setMessage("Your phone tells Campus Presence whether you're inside or outside the campus fence, so you're counted right even if you forget to scan in or out. It sends only inside or outside, the campus building you are in and a rough area of campus (about 25 m), never your exact location. You can turn it off any time in Profile.")
            .setPositiveButton("OK", null)
            .setNegativeButton("Turn it off", (d, w) -> { prefs.edit().putBoolean("presence_user_off", true).apply(); turnPresenceOff(); })
            .show();
    }

    private boolean configRefreshing, askedBackground;

    /**
     * Every few hours while signed in: the current fence, mapped buildings and area grid, so the phone's checks (and
     * Android's geofence around campus) follow changes to the campus map.
     */
    private void refreshPresenceConfig() {
        final android.content.SharedPreferences prefs = getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE);
        // Every 6 hours, or straight away after updating from an app without the buffer zone setting.
        if (configRefreshing || !PresenceService.isOn(this) || (prefs.contains("presence_buffer") && System.currentTimeMillis() - prefs.getLong("presence_config_at", 0) < 6 * 3600_000L)) return;
        configRefreshing = true;
        final String cookies = CookieManager.getInstance().getCookie(BASE);
        new Thread(() -> {
            try {
                java.net.HttpURLConnection http = (java.net.HttpURLConnection) new java.net.URL(BASE + "user/presence_config.php").openConnection();
                http.setConnectTimeout(10000);
                http.setReadTimeout(10000);
                if (cookies != null) http.setRequestProperty("Cookie", cookies);
                if (http.getResponseCode() == 200) {
                    String body;
                    try (InputStream in = http.getInputStream(); ByteArrayOutputStream out = new ByteArrayOutputStream()) {
                        byte[] buffer = new byte[4096];
                        int read;
                        while ((read = in.read(buffer)) > 0) out.write(buffer, 0, read);
                        body = out.toString(StandardCharsets.UTF_8.name());
                    }
                    org.json.JSONObject data = new org.json.JSONObject(body);
                    prefs.edit()
                        .putString("presence_fence", data.getJSONArray("fence").toString())
                        .putString("presence_buildings", data.getJSONArray("buildings").toString())
                        .putString("presence_grid", data.optJSONArray("grid") != null ? data.getJSONArray("grid").toString() : "[]")
                        .putFloat("presence_buffer", (float) data.optDouble("buffer", 0))
                        .putLong("presence_max_age", data.optLong("readingMaxAge", 86400))
                        .putLong("presence_config_at", System.currentTimeMillis())
                        .apply();
                    runOnUiThread(() -> { CampusGeofence.register(this); if (PresenceService.isOn(this)) startPresence(); });
                }
                http.disconnect();
            } catch (Exception ignored) { /* no connection: next time */ }
            configRefreshing = false;
        }).start();
    }

    /**
     * Android's geofence around campus only wakes the app in the background with "Allow all the time" location.
     * Explain once and ask (on Android 11+ this opens the app's location settings).
     */
    private void askBackgroundLocation() {
        if (Build.VERSION.SDK_INT < 29 || askedBackground || !PresenceService.isOn(this) || !hasLocationPermission()) return;
        if (checkSelfPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION) == PackageManager.PERMISSION_GRANTED) return;
        final android.content.SharedPreferences prefs = getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE);
        if (prefs.getBoolean("background_location_asked", false)) return;
        askedBackground = true;
        new android.app.AlertDialog.Builder(this)
            .setTitle("Allow location all the time?")
            .setMessage("So Campus Presence can notice when you enter or leave campus even while the app is closed, choose \"Allow all the time\" on the next screen. Your location is checked on your phone; only inside or outside, the building and a rough area of campus are sent.")
            .setPositiveButton("Continue", (d, w) -> { prefs.edit().putBoolean("background_location_asked", true).apply(); requestPermissions(new String[]{ Manifest.permission.ACCESS_BACKGROUND_LOCATION }, REQUEST_BACKGROUND); })
            .setNegativeButton("Not now", (d, w) -> prefs.edit().putBoolean("background_location_asked", true).apply())
            .show();
    }

    private void turnPresenceOff() {
        CampusGeofence.remove(this);
        getSharedPreferences(PresenceService.PREFS, MODE_PRIVATE).edit().putBoolean("presence_on", false).apply();
        stopService(new Intent(this, PresenceService.class));
        tellPage(false);
    }

    private void startPresence() {
        Intent service = new Intent(this, PresenceService.class);
        if (Build.VERSION.SDK_INT >= 26) startForegroundService(service); else startService(service);
    }

    private void tellPage(boolean on) {
        web.evaluateJavascript("window.campusPresenceChanged && window.campusPresenceChanged(" + on + ")", null);
    }

    private boolean isOnline() {
        android.net.ConnectivityManager connectivity = (android.net.ConnectivityManager) getSystemService(CONNECTIVITY_SERVICE);
        if (connectivity == null) return true;
        android.net.Network network = connectivity.getActiveNetwork();
        android.net.NetworkCapabilities caps = network == null ? null : connectivity.getNetworkCapabilities(network);
        return caps != null && caps.hasCapability(android.net.NetworkCapabilities.NET_CAPABILITY_INTERNET);
    }

    /**
     * Right after installing (first launch), explain what the app needs and ask for all of it in one go:
     * notifications (campus alerts and emergencies, on by default) and precise location (Route to safety, the
     * welcome on arrival, "Count me on campus"). Each is asked once; an update asks only for what's still missing.
     * Location stays on this phone.
     */
    private void askStartupPermissionsOnce() {
        android.content.SharedPreferences prefs = getSharedPreferences("campus", MODE_PRIVATE);
        java.util.List<String> needed = new java.util.ArrayList<>();
        StringBuilder why = new StringBuilder("Campus Presence works best with these turned on:\n");
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS") != PackageManager.PERMISSION_GRANTED
                && !prefs.getBoolean("asked_notifications", false)) {
            needed.add("android.permission.POST_NOTIFICATIONS");
            why.append("\n• Notifications: campus alerts, emergencies and updates on your reports, even when the app is closed.\n");
        }
        if (!hasPreciseLocation() && !prefs.getBoolean("asked_location", false)) {
            needed.add(Manifest.permission.ACCESS_FINE_LOCATION);
            needed.add(Manifest.permission.ACCESS_COARSE_LOCATION);
            why.append("\n• Precise location: \"Route to safety\" on the campus map and knowing when you arrive on campus. It stays on this phone and is never sent or saved.\n");
        }
        if (needed.isEmpty()) return;
        why.append("\nYou can change these anytime in your phone's settings.");
        final String[] ask = needed.toArray(new String[0]);
        Runnable remember = () -> prefs.edit().putBoolean("asked_notifications", true).putBoolean("asked_location", true).apply();
        new android.app.AlertDialog.Builder(this)
            .setTitle("Allow notifications and location")
            .setMessage(why.toString())
            .setCancelable(false)
            .setPositiveButton("Continue", (dialog, which) -> { remember.run(); requestPermissions(ask, REQUEST_STARTUP); })
            .setNegativeButton("Not now", (dialog, which) -> remember.run())
            .show();
    }

    /** Decides where a link may go. Returns true when the app handled it (the WebView must not load it). */
    private boolean handle(Uri uri) {
        String scheme = uri.getScheme() == null ? "" : uri.getScheme();
        String url = uri.toString();
        if (scheme.equals("tel") || scheme.equals("sms") || scheme.equals("smsto") || scheme.equals("mailto") || scheme.equals("geo")) {
            openOutside(uri);
            return true;
        }
        if (!url.startsWith(BASE)) {
            if (scheme.equals("http") || scheme.equals("https")) openOutside(uri);
            return true;
        }
        String path = url.substring(BASE.length());
        if (path.startsWith("admin/")) {
            Toast.makeText(this, "Staff use the Campus Presence Staff app.", Toast.LENGTH_LONG).show();
            web.loadUrl(START);
            return true;
        }
        if (path.isEmpty() || path.startsWith("index.php") || path.startsWith("?")) {
            web.loadUrl(START);
            return true;
        }
        return false;
    }

    private void openOutside(Uri uri) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri));
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "No app on this phone can open that.", Toast.LENGTH_SHORT).show();
        }
    }

    /** When the site can't be reached and no saved copy exists: a friendly page with Try again. */
    private void showOffline(String url) {
        failedUrl = url;
        String page = readAsset("offline.html").replace("{{RETRY}}", url.startsWith(BASE) ? url : START);
        web.loadDataWithBaseURL(BASE, page, "text/html", "UTF-8", url);
    }

    private String readAsset(String name) {
        try (InputStream in = getAssets().open(name); ByteArrayOutputStream out = new ByteArrayOutputStream()) {
            byte[] buffer = new byte[4096];
            int read;
            while ((read = in.read(buffer)) > 0) out.write(buffer, 0, read);
            return out.toString(StandardCharsets.UTF_8.name());
        } catch (Exception e) {
            return "<p>You're offline. <a href='{{RETRY}}'>Try again</a></p>";
        }
    }

    private boolean askedPrecise = false;

    private boolean hasPreciseLocation() {
        return checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED;
    }

    private boolean hasLocationPermission() {
        return checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
            || checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED;
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] results) {
        if (requestCode == REQUEST_STARTUP) {
            web.evaluateJavascript("window.campusNotificationsChanged && window.campusNotificationsChanged()", null);
            if (hasLocationPermission() && !hasPreciseLocation()) {
                Toast.makeText(this, "Location is set to approximate, so your dot may be far off. Turn on Precise location in the app's permissions.", Toast.LENGTH_LONG).show();
            }
            return;
        }
        if (requestCode == REQUEST_NOTIFICATIONS) {
            web.evaluateJavascript("window.campusNotificationsChanged && window.campusNotificationsChanged()", null);
            return;
        }
        if (requestCode == REQUEST_LOCATION && locationCallback != null) {
            locationCallback.invoke(locationOrigin, hasLocationPermission(), false);
            locationCallback = null;
            if (hasLocationPermission() && !hasPreciseLocation()) {
                Toast.makeText(this, "Location is set to approximate, so your dot may be far off. Turn on Precise location in the app's permissions.", Toast.LENGTH_LONG).show();
            }
        }
        if (requestCode == REQUEST_PRESENCE && permissions.length > 0 && permissions[0].contains("LOCATION")) {
            if (hasLocationPermission()) turnPresenceOn();
            else { Toast.makeText(this, "Counting needs location. It stays on this phone.", Toast.LENGTH_LONG).show(); tellPage(false); }
            return;
        }
        if (requestCode == REQUEST_LOCATION && !hasLocationPermission()) {
            Toast.makeText(this, "Location is off. On the map you can still tap where you are to get a route.", Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        if (requestCode == REQUEST_FILE && fileCallback != null) {
            fileCallback.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            fileCallback = null;
            return;
        }
        super.onActivityResult(requestCode, resultCode, data);
    }

    @Override
    @SuppressWarnings("deprecation")
    public void onBackPressed() {
        if (web.canGoBack()) web.goBack(); else super.onBackPressed();
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        super.onSaveInstanceState(outState);
        web.saveState(outState);
    }

    @Override
    protected void onPause() {
        super.onPause();
        CookieManager.getInstance().flush();
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }
}
