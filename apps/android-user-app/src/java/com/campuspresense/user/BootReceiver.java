package com.campuspresense.user;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Build;

/**
 * After the phone restarts (or the app is updated), puts "Count me on campus" back: Android forgets geofences and
 * stops services on a restart.
 */
public class BootReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        String action = intent.getAction();
        if (!Intent.ACTION_BOOT_COMPLETED.equals(action) && !Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)) return;
        if (!PresenceService.isOn(context)) return;
        CampusGeofence.register(context);
        try {
            Intent service = new Intent(context, PresenceService.class);
            if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(service); else context.startService(service);
        } catch (Exception e) {
            // Some phones don't allow this after a restart; the geofence (or opening the app) starts it later.
            android.util.Log.w("CampusPresense", "on-campus count not restarted: " + e);
        }
    }
}
