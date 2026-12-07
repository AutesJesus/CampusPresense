package com.campuspresense.user;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.os.Build;

import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

import java.util.Map;

/**
 * Campus alerts as push notifications (Firebase Cloud Messaging). The site sends them (includes/push.php) to the
 * app installs whose token was linked to an account after signing in (user/push_register.php).
 * While the app is closed Android shows them by itself; while it's open they arrive here and are shown the same way.
 * Tapping one opens its page (Notifications, or the page it's about).
 */
public class PushService extends FirebaseMessagingService {
    static final String PREFS = "campus_push";
    static final String CHANNEL_ALERTS = "campus_alerts";
    static final String CHANNEL_EMERGENCY = "campus_emergency";

    /** The two kinds of notification people can tune in Android's settings. Safe to call again. */
    static void createChannels(Context context) {
        if (Build.VERSION.SDK_INT < 26) return;
        NotificationManager manager = context.getSystemService(NotificationManager.class);
        NotificationChannel alerts = new NotificationChannel(CHANNEL_ALERTS, "Campus alerts", NotificationManager.IMPORTANCE_HIGH);
        alerts.setDescription("Announcements, events, security advisories and updates on your reports.");
        alerts.setLightColor(Color.parseColor("#B4505A"));
        NotificationChannel emergency = new NotificationChannel(CHANNEL_EMERGENCY, "Emergency alerts", NotificationManager.IMPORTANCE_HIGH);
        emergency.setDescription("Urgent campus emergencies, such as evacuations.");
        emergency.enableVibration(true);
        emergency.setVibrationPattern(new long[]{ 0, 600, 250, 600, 250, 600 });
        emergency.setLightColor(Color.RED);
        emergency.enableLights(true);
        manager.createNotificationChannel(alerts);
        manager.createNotificationChannel(emergency);
    }

    /** A page of the user portal from a push ("notifications.php", "settings.php#missing-id-settings"), or null. */
    static String safeLink(String link) {
        return link != null && link.matches("[a-z_]+\\.php(\\?[A-Za-z0-9_=&%-]*)?(#[A-Za-z0-9_-]+)?") ? link : null;
    }

    @Override
    public void onNewToken(String token) {
        // Firebase replaced this install's token: keep it, and link it again the next time a signed-in page opens.
        getSharedPreferences(PREFS, MODE_PRIVATE).edit().putString("token", token).apply();
        MainActivity.pushTokenChanged();
    }

    @Override
    public void onMessageReceived(RemoteMessage message) {
        Map<String, String> data = message.getData();
        RemoteMessage.Notification shown = message.getNotification();
        String title = shown != null && shown.getTitle() != null ? shown.getTitle() : data.get("title");
        String body = shown != null && shown.getBody() != null ? shown.getBody() : data.get("body");
        if (title == null || title.isEmpty()) return;
        String channel = CHANNEL_EMERGENCY.equals(data.get("channel")) ? CHANNEL_EMERGENCY : CHANNEL_ALERTS;
        String link = safeLink(data.get("link"));
        createChannels(this);

        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        if (link != null) open.putExtra("link", link);
        int id = (int) (System.currentTimeMillis() & 0x7fffffff);
        PendingIntent tap = PendingIntent.getActivity(this, id, open, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder builder = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(this, channel) : new Notification.Builder(this);
        builder.setSmallIcon(R.drawable.ic_notify)
            .setColor(Color.parseColor("#B4505A"))
            .setContentTitle(title)
            .setContentText(body)
            .setStyle(new Notification.BigTextStyle().bigText(body))
            .setAutoCancel(true)
            .setContentIntent(tap)
            .setCategory(CHANNEL_EMERGENCY.equals(channel) ? Notification.CATEGORY_ALARM : Notification.CATEGORY_MESSAGE);
        if (Build.VERSION.SDK_INT < 26) builder.setPriority(Notification.PRIORITY_HIGH).setDefaults(Notification.DEFAULT_ALL);
        NotificationManager manager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        if (manager != null) manager.notify(id, builder.build());
        // The open app refreshes its bell count right away.
        MainActivity.pushArrived();
        sendReceipt(data);
    }

    /**
     * Tells the site this alert reached the phone (Analytics: "Push — reached phones"). Only the alert's own signed
     * fields and this install's token are sent. Runs on Firebase's background thread; failures are ignored.
     */
    private void sendReceipt(Map<String, String> data) {
        String aid = data.get("aid"), sent = data.get("sent"), sig = data.get("sig");
        String token = getSharedPreferences(PREFS, MODE_PRIVATE).getString("token", "");
        if (aid == null || sent == null || sig == null || token.isEmpty()) return;
        try {
            java.net.HttpURLConnection http = (java.net.HttpURLConnection) new java.net.URL(getString(R.string.server_url) + "push_receipt.php").openConnection();
            http.setConnectTimeout(8000);
            http.setReadTimeout(8000);
            http.setDoOutput(true);
            http.setRequestMethod("POST");
            http.setRequestProperty("Content-Type", "application/x-www-form-urlencoded");
            String body = "aid=" + java.net.URLEncoder.encode(aid, "UTF-8") + "&sent=" + java.net.URLEncoder.encode(sent, "UTF-8")
                + "&sig=" + java.net.URLEncoder.encode(sig, "UTF-8") + "&token=" + java.net.URLEncoder.encode(token, "UTF-8");
            try (java.io.OutputStream out = http.getOutputStream()) { out.write(body.getBytes(java.nio.charset.StandardCharsets.UTF_8)); }
            http.getResponseCode();
            http.disconnect();
        } catch (Exception e) {
            android.util.Log.w("CampusPresense", "push receipt not sent: " + e);
        }
    }
}
