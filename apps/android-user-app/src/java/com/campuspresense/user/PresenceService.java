package com.campuspresense.user;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;

import org.json.JSONArray;

import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;

/**
 * "Count me on campus" (opt-in, see Profile in the app). Runs in the background with a notification:
 * - checks the phone's location against the campus fence (on the phone; the location never leaves it);
 * - inside the fence: tells the server "still here" about once a minute, sending only a signed device token;
 * - outside: says "left" once, then checks only every few minutes (saves battery, sends nothing);
 * - no fresh location says "lost" (not counting, but not "left" either), turning it off says "off".
 * The token is linked to the account (app 1.7+): the server keeps only inside / outside and since when, and treats it
 * like a gate scan, so a missed exit or entry scan is still counted right.
 * App 1.10: "still here" also says which mapped building the phone is in and its ~25 m square of the campus grid
 * (worked out here; never coordinates), for Occupancy's heat maps. Android's own geofence (CampusGeofence) wakes this
 * service when the phone crosses into or out of the campus area, even when the app is asleep.
 * App 1.11: a buffer zone just outside the fence (the server's "buffer", metres) where the phone can't tell, so it keeps
 * its last side; and arrivals / departures seen without mobile data are saved here with the time they happened and sent
 * later (at=<unix seconds>), so the server logs them at the real time.
 */
public class PresenceService extends Service implements LocationListener {
    static final String PREFS = "campus";
    static final String CHANNEL = "presence_quiet"; // minimized: no sound, no status-bar icon (replaces the old "presence" channel)

    /**
     * The on-campus note's channel. It can't start hidden: Android shows a location service's note even on a channel
     * the app made silent (tested on Android 17). Only the person can switch it off (Settings › On-campus notification).
     */
    static String channel() { return CHANNEL; }
    static final int NOTIFICATION_ID = 7;
    static final long PING_EVERY_MS = 60_000L;
    static final long FAST_MS = 30_000L;      // location checks while on campus
    static final long SLOW_MS = 2 * 60_000L;  // and while away (arriving is noticed within ~2 minutes)
    static final long STALE_MS = 10 * 60_000L; // no fresh location for this long: stop counting

    private LocationManager locations;
    private final Handler handler = new Handler(Looper.getMainLooper());
    static final int QUEUE_MAX = 50;           // arrivals / departures kept while offline (oldest dropped first)

    private final List<double[][]> fence = new ArrayList<>();
    private final List<double[][]> outer = new ArrayList<>(); // the fence pushed out by the buffer: the buffer zone's outer edge
    // One network thread, so saved readings go out oldest first and never overlap.
    private final java.util.concurrent.ExecutorService net = java.util.concurrent.Executors.newSingleThreadExecutor();
    private final List<double[][]> buildingRings = new ArrayList<>(); // mapped buildings, same order as buildingIds
    private final List<Integer> buildingIds = new ArrayList<>();
    private double[] grid; // [lat0, lng0, dLat, dLng] of the ~25 m campus grid, or null
    private Location last;
    private boolean inside;
    private boolean fast = true;
    private boolean inBuffer;         // the latest location is in the buffer zone: send nothing until it's clearly in or out
    static final long STALE_FIX_MS = 2 * 60_000L; // a location older than this is ignored
    private long lastPing;
    private int told = -1;           // the side the server last heard: 1 inside, 0 outside, -1 not yet ("lost" changes nothing)
    private volatile boolean refused; // the server refused the token: send nothing more

    static boolean isOn(Context context) {
        return context.getSharedPreferences(PREFS, MODE_PRIVATE).getBoolean("presence_on", false);
    }

    @Override
    public void onCreate() {
        super.onCreate();
        locations = (LocationManager) getSystemService(LOCATION_SERVICE);
        loadFence();
        NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        // Android requires a notification while the app counts in the background; this keeps it as quiet as allowed:
        // minimized at the bottom of the shade, no status-bar icon, not on the lock screen. People may switch it off.
        if (Build.VERSION.SDK_INT >= 26) manager.deleteNotificationChannel("presence_hidden"); // a 1.13 test build's channel
        if (Build.VERSION.SDK_INT >= 26 && manager.getNotificationChannel(channel()) == null) {
            manager.deleteNotificationChannel("presence");
            NotificationChannel channel = new NotificationChannel(channel(), "On-campus count", NotificationManager.IMPORTANCE_MIN);
            channel.setDescription("A quiet note while \"Count me on campus\" is on.");
            channel.setShowBadge(false);
            channel.setLockscreenVisibility(Notification.VISIBILITY_SECRET);
            manager.createNotificationChannel(channel);
        }
        Notification note = notification("Count me on campus is on");
        if (Build.VERSION.SDK_INT >= 29) startForeground(NOTIFICATION_ID, note, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
        else startForeground(NOTIFICATION_ID, note);
        listen(true);
        handler.postDelayed(tick, PING_EVERY_MS);
        CampusGeofence.register(this);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        loadFence();
        // Woken by the geofence: decide now with the location that triggered it (unless a newer one is already known).
        if (intent != null && intent.hasExtra("trigger_lat")) {
            Location where = new Location("geofence");
            where.setLatitude(intent.getDoubleExtra("trigger_lat", 0));
            where.setLongitude(intent.getDoubleExtra("trigger_lng", 0));
            float accuracy = intent.getFloatExtra("trigger_accuracy", -1f);
            if (accuracy >= 0) where.setAccuracy(accuracy);
            where.setTime(intent.getLongExtra("trigger_time", System.currentTimeMillis()));
            if (last == null || where.getTime() > last.getTime()) onLocationChanged(where);
        }
        return START_STICKY;
    }

    @Override
    public void onDestroy() {
        handler.removeCallbacks(tick);
        try { locations.removeUpdates(this); } catch (Exception ignored) { }
        // Turned off: the server forgets the inside / outside records. Stopped by Android: just stop counting.
        if (refused) { /* nothing to tell */ }
        else if (!isOn(this)) send(false, "off");
        else if (inside) send(false, "lost");
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) { return null; }

    /** Every minute: still inside with a recent location → "still here". */
    private final Runnable tick = new Runnable() {
        @Override
        public void run() {
            boolean fresh = last != null && System.currentTimeMillis() - last.getTime() < STALE_MS;
            // No fresh location (often deep inside a building): stop counting, but this is not "left campus".
            if (inside && !fresh) { inside = false; send(false, "lost"); update("Location unavailable · not counting"); }
            else if (inside && !inBuffer && System.currentTimeMillis() - lastPing >= PING_EVERY_MS - 5000) send(true, "");
            else net.execute(PresenceService.this::flush); // readings saved while offline: try again
            handler.postDelayed(this, PING_EVERY_MS);
        }
    };

    @Override
    public void onLocationChanged(Location location) {
        // An old saved location (Android hands one over when listening starts) says nothing about now: the server would
        // ignore its out-of-date time, and the real side change would never be sent.
        if (System.currentTimeMillis() - location.getTime() > STALE_FIX_MS) return;
        last = location;
        double lat = location.getLatitude(), lng = location.getLongitude();
        boolean fenced = insideFence(lat, lng);
        // Buffer zone: just outside the fence the phone can't tell for sure (GPS drifts), so it sends nothing at all and
        // the server keeps what it knows (including a card tap-out at the gate). Its "still here" pings pause too.
        inBuffer = !fenced && insideAny(outer, lat, lng);
        if (inBuffer) return;
        boolean now = fenced;
        if (now && !inside) welcome(location);
        if (now && (!inside || System.currentTimeMillis() - lastPing >= PING_EVERY_MS - 5000)) send(true, "", location.getTime());
        // Outside the fence: tell the server once, when leaving or on the first fix after starting (a missed exit scan).
        // Outside only when clearly so: past the buffer zone, and farther from the fence than the reading could be off.
        if (!now && told != 0 && (!location.hasAccuracy() || metresToFence(lat, lng) > location.getAccuracy())) send(false, "left", location.getTime());
        if (now != inside || fast != now) {
            inside = now;
            listen(now); // check often on campus, rarely away
            update(now ? "On campus · counted" : "Away from campus");
        }
    }

    @Override public void onProviderEnabled(String provider) { }
    @Override public void onProviderDisabled(String provider) { }
    @Override public void onStatusChanged(String provider, int status, Bundle extras) { }

    private void listen(boolean onCampus) {
        fast = onCampus;
        try {
            locations.removeUpdates(this);
            long every = onCampus ? FAST_MS : SLOW_MS;
            float meters = onCampus ? 0f : 50f;
            for (String provider : new String[]{ LocationManager.GPS_PROVIDER, LocationManager.NETWORK_PROVIDER }) {
                if (locations.isProviderEnabled(provider)) locations.requestLocationUpdates(provider, every, meters, this, Looper.getMainLooper());
            }
        } catch (SecurityException e) {
            update("Location permission is off · not counting");
        }
    }

    private void loadFence() {
        fence.clear();
        buildingRings.clear();
        buildingIds.clear();
        grid = null;
        SharedPreferences prefs = getSharedPreferences(PREFS, MODE_PRIVATE);
        try {
            JSONArray list = new JSONArray(prefs.getString("presence_buildings", "[]"));
            for (int b = 0; b < list.length(); b++) {
                JSONArray ring = list.getJSONObject(b).getJSONArray("ring");
                double[][] points = new double[ring.length()][2];
                for (int i = 0; i < ring.length(); i++) { points[i][0] = ring.getJSONArray(i).getDouble(0); points[i][1] = ring.getJSONArray(i).getDouble(1); }
                buildingRings.add(points);
                buildingIds.add(list.getJSONObject(b).getInt("id"));
            }
            JSONArray g = new JSONArray(prefs.getString("presence_grid", "[]"));
            if (g.length() == 4) grid = new double[]{ g.getDouble(0), g.getDouble(1), g.getDouble(2), g.getDouble(3) };
        } catch (Exception ignored) { }
        try {
            JSONArray rings = new JSONArray(prefs.getString("presence_fence", "[]"));
            for (int r = 0; r < rings.length(); r++) {
                JSONArray ring = rings.getJSONArray(r);
                double[][] points = new double[ring.length()][2];
                for (int i = 0; i < ring.length(); i++) {
                    points[i][0] = ring.getJSONArray(i).getDouble(0);
                    points[i][1] = ring.getJSONArray(i).getDouble(1);
                }
                fence.add(points);
            }
        } catch (Exception ignored) { }
        outer.clear();
        double buffer = prefs.getFloat("presence_buffer", 0f);
        if (buffer > 0) for (double[][] ring : fence) outer.add(bufferRing(ring, buffer));
    }

    /**
     * The fence ring pushed out by `metres`, with the same sharp corners (each edge moves out by the full distance).
     * The same shape as assets/js/fence-buffer.js on the website, so the app and Map Manager agree. Rings are [lat, lng].
     */
    static double[][] bufferRing(double[][] ring, double metres) {
        int n = ring.length;
        if (n > 1 && ring[0][0] == ring[n - 1][0] && ring[0][1] == ring[n - 1][1]) n--; // drop the repeated closing point
        if (n < 3) return ring;
        double lat0 = 0;
        for (int i = 0; i < n; i++) lat0 += ring[i][0];
        lat0 /= n;
        double kx = 111320.0 * Math.cos(Math.toRadians(lat0)), ky = 110574.0;
        double[][] xy = new double[n][2];
        double area = 0;
        for (int i = 0; i < n; i++) { xy[i][0] = ring[i][1] * kx; xy[i][1] = ring[i][0] * ky; }
        for (int i = 0; i < n; i++) { double[] p = xy[i], q = xy[(i + 1) % n]; area += p[0] * q[1] - q[0] * p[1]; }
        double side = area > 0 ? 1 : -1; // counter-clockwise: outside is to the right of each edge
        double[][] out = new double[n][2];
        for (int i = 0; i < n; i++) {
            double[] n1 = outward(xy[(i - 1 + n) % n], xy[i], side), n2 = outward(xy[i], xy[(i + 1) % n], side);
            double mx = n1[0] + n2[0], my = n1[1] + n2[1], ml = Math.hypot(mx, my);
            if (ml < 1e-9) { mx = n1[0]; my = n1[1]; } else { mx /= ml; my /= ml; }
            double d = metres / Math.max(0.35, mx * n1[0] + my * n1[1]); // capped so a very sharp corner can't spike
            out[i][0] = (xy[i][1] + my * d) / ky;
            out[i][1] = (xy[i][0] + mx * d) / kx;
        }
        return out;
    }

    private static double[] outward(double[] a, double[] b, double side) {
        double dx = b[0] - a[0], dy = b[1] - a[1], len = Math.hypot(dx, dy);
        if (len == 0) len = 1;
        return new double[]{ side * dy / len, -side * dx / len };
    }

    private static boolean insideAny(List<double[][]> rings, double lat, double lng) {
        for (double[][] ring : rings) if (insideRing(ring, lat, lng)) return true;
        return false;
    }

    /** Ray casting: is the point inside any ring of the fence ([lat, lng] points)? */
    /** Shortest distance in metres from a point to the fence line (flat local grid; exact enough at campus size). */
    private double metresToFence(double lat, double lng) {
        double best = Double.MAX_VALUE;
        double kx = 111320.0 * Math.cos(Math.toRadians(lat)), ky = 110574.0;
        for (double[][] ring : fence) {
            for (int i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                double ax = (ring[j][1] - lng) * kx, ay = (ring[j][0] - lat) * ky;
                double bx = (ring[i][1] - lng) * kx, by = (ring[i][0] - lat) * ky;
                double dx = bx - ax, dy = by - ay, len = dx * dx + dy * dy;
                double t = len == 0 ? 0 : Math.max(0, Math.min(1, -(ax * dx + ay * dy) / len));
                best = Math.min(best, Math.hypot(ax + t * dx, ay + t * dy));
            }
        }
        return best;
    }

    private boolean insideFence(double lat, double lng) {
        for (double[][] ring : fence) if (insideRing(ring, lat, lng)) return true;
        return false;
    }

    private static boolean insideRing(double[][] ring, double lat, double lng) {
        boolean in = false;
        for (int i = 0, j = ring.length - 1; i < ring.length; j = i++) {
            double yi = ring[i][0], xi = ring[i][1], yj = ring[j][0], xj = ring[j][1];
            if (((xi > lng) != (xj > lng)) && lat < (yj - yi) * (lng - xi) / (xj - xi) + yi) in = !in;
        }
        return in;
    }

    /** "&building=<id>&cell=<i>:<j>" for where on campus this location is (only the building's ID and a grid square). */
    private String whereOnCampus(Location location) {
        if (location == null) return "";
        double lat = location.getLatitude(), lng = location.getLongitude();
        StringBuilder out = new StringBuilder();
        for (int b = 0; b < buildingRings.size(); b++) {
            if (insideRing(buildingRings.get(b), lat, lng)) { out.append("&building=").append(buildingIds.get(b)); break; }
        }
        if (grid != null) out.append("&cell=").append((long) Math.floor((lat - grid[0]) / grid[2])).append(":").append((long) Math.floor((lng - grid[1]) / grid[3]));
        return out.toString();
    }

    private void send(boolean stillHere, String why) { send(stillHere, why, System.currentTimeMillis()); }

    /**
     * Sends "still here", or "not counting" and why (left, lost or off), with the token. Off the main thread.
     * An arrival (the first "still here" after being away) or a departure ("left") is saved first and sent with when it
     * happened (atMillis), so without mobile data it waits on the phone and the server still logs the real time.
     * Routine "still here" pings are not saved: missing one changes nothing.
     */
    private void send(boolean stillHere, String why, long atMillis) {
        boolean sideChange = stillHere ? told != 1 : why.equals("left");
        if (stillHere) lastPing = System.currentTimeMillis();
        if (stillHere) told = 1; else if (why.equals("left")) told = 0;
        String fields = "&inside=" + (stillHere ? "1" : "0") + (why.isEmpty() ? "" : "&why=" + why) + (stillHere ? whereOnCampus(last) : "");
        long at = Math.min(atMillis, System.currentTimeMillis()) / 1000;
        net.execute(() -> {
            if (sideChange) { save(fields, at); flush(); }
            else if (queue().length() == 0) post(fields); // up to date: just send it now
            else flush(); // saved arrivals / departures go first; this routine ping can be skipped
        });
    }

    /** Saved arrivals / departures not yet confirmed by the server, oldest first: [{"f": fields, "at": unix seconds}]. */
    private JSONArray queue() {
        try { return new JSONArray(getSharedPreferences(PREFS, MODE_PRIVATE).getString("presence_queue", "[]")); }
        catch (Exception e) { return new JSONArray(); }
    }

    private void save(String fields, long at) {
        JSONArray queue = queue();
        try { queue.put(new org.json.JSONObject().put("f", fields).put("at", at)); } catch (Exception ignored) { }
        JSONArray kept = new JSONArray();
        for (int i = Math.max(0, queue.length() - QUEUE_MAX); i < queue.length(); i++) kept.put(queue.opt(i));
        getSharedPreferences(PREFS, MODE_PRIVATE).edit().putString("presence_queue", kept.toString()).apply();
    }

    /** Sends the saved readings oldest first; each is removed once the server answers. Stops at the first failure. */
    private void flush() {
        JSONArray queue = queue();
        if (queue.length() == 0) return;
        long maxAge = getSharedPreferences(PREFS, MODE_PRIVATE).getLong("presence_max_age", 86400);
        long now = System.currentTimeMillis() / 1000;
        JSONArray rest = new JSONArray();
        boolean stopped = false;
        for (int i = 0; i < queue.length(); i++) {
            org.json.JSONObject item = queue.optJSONObject(i);
            if (item == null) continue;
            if (stopped) { rest.put(item); continue; }
            long at = item.optLong("at", now);
            if (now - at > maxAge) continue; // too old for the server: drop it
            int status = post(item.optString("f") + "&at=" + at);
            if (status == 200) continue; // logged (or answered too_old): done
            if (status == 403) return; // token refused: post() turned counting off
            stopped = true; // no connection or a server problem: keep it and the rest for the next try
            rest.put(item);
        }
        getSharedPreferences(PREFS, MODE_PRIVATE).edit().putString("presence_queue", rest.toString()).apply();
    }

    /** One POST to presence_ping.php on the network thread; the HTTP status, or -1 without a connection. */
    private int post(String fields) {
        SharedPreferences prefs = getSharedPreferences(PREFS, MODE_PRIVATE);
        String token = prefs.getString("presence_token", "");
        String url = prefs.getString("presence_url", "");
        if (token.isEmpty() || url.isEmpty() || refused) return -1;
        try {
            HttpURLConnection http = (HttpURLConnection) new URL(url).openConnection();
            http.setConnectTimeout(10000);
            http.setReadTimeout(10000);
            http.setRequestMethod("POST");
            http.setDoOutput(true);
            http.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
            byte[] body = ("token=" + URLEncoder.encode(token, "UTF-8") + fields).getBytes(StandardCharsets.UTF_8);
            try (OutputStream out = http.getOutputStream()) { out.write(body); }
            int status = http.getResponseCode();
            http.disconnect();
            if (status == 403) handler.post(() -> {
                refused = true;
                // The token was refused (expired): stop until it's turned on again in the app.
                prefs.edit().putBoolean("presence_on", false).putString("presence_queue", "[]").apply();
                update("Turn \"Count me on campus\" on again in the app");
                stopSelf();
            });
            return status;
        } catch (Exception e) {
            return -1; // no connection: saved readings wait for the next try
        }
    }

    static final String CHANNEL_WELCOME = "campus_welcome";
    static final int WELCOME_ID = 8;

    /**
     * "Welcome to EVSU, Mari!" the first time each day this phone finds itself inside the fence. Once a day, so
     * GPS wobble at the gate (or a restart of this service) never repeats it. Needs a reasonably sure location.
     */
    private void welcome(Location location) {
        if (location.hasAccuracy() && location.getAccuracy() > 80) return;
        SharedPreferences prefs = getSharedPreferences(PREFS, MODE_PRIVATE);
        String today = new java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.US).format(new java.util.Date());
        if (today.equals(prefs.getString("welcome_day", ""))) return;
        prefs.edit().putString("welcome_day", today).apply();

        NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        if (manager == null) return;
        if (Build.VERSION.SDK_INT >= 26 && manager.getNotificationChannel(CHANNEL_WELCOME) == null) {
            NotificationChannel channel = new NotificationChannel(CHANNEL_WELCOME, "Campus welcome", NotificationManager.IMPORTANCE_DEFAULT);
            channel.setDescription("A short hello the first time each day you arrive on campus.");
            channel.enableVibration(false);
            manager.createNotificationChannel(channel);
        }
        String body = "You're on campus. Have a great day! Tap to see the campus map.";
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP)
            .putExtra("link", "campus_map.php");
        PendingIntent tap = PendingIntent.getActivity(this, WELCOME_ID, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder builder = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(this, CHANNEL_WELCOME) : new Notification.Builder(this);
        builder.setSmallIcon(R.drawable.ic_notify)
            .setColor(android.graphics.Color.parseColor("#B4505A"))
            .setContentTitle(prefs.getString("presence_welcome", "Welcome to EVSU!"))
            .setContentText(body)
            .setAutoCancel(true)
            .setContentIntent(tap);
        if (Build.VERSION.SDK_INT >= 26) builder.setTimeoutAfter(2 * 60 * 60_000L); // tidies itself away after two hours
        manager.notify(WELCOME_ID, builder.build());
    }

    /** Changes the quiet note's text, unless the person swiped it away (then it stays away). */
    private void update(String text) {
        NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        boolean showing = false;
        for (android.service.notification.StatusBarNotification shown : manager.getActiveNotifications()) {
            if (shown.getId() == NOTIFICATION_ID) showing = true;
        }
        if (showing) manager.notify(NOTIFICATION_ID, notification(text));
    }

    private Notification notification(String text) {
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent tap = PendingIntent.getActivity(this, 0, open, PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
        Notification.Builder builder = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(this, channel()) : new Notification.Builder(this);
        return builder.setSmallIcon(R.drawable.ic_notify)
            .setContentTitle(text)
            .setShowWhen(false)
            .setOnlyAlertOnce(true)
            .setPriority(Notification.PRIORITY_MIN)
            .setVisibility(Notification.VISIBILITY_SECRET)
            // Android 13+ lets people swipe it away while counting goes on; older Android keeps it.
            .setOngoing(Build.VERSION.SDK_INT < 33)
            .setContentIntent(tap)
            .build();
    }
}
