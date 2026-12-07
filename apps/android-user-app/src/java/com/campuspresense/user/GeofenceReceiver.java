package com.campuspresense.user;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.location.Location;
import android.os.Build;

import com.google.android.gms.location.GeofencingEvent;

/**
 * Android saw the phone cross the circle around campus (CampusGeofence). Wakes PresenceService (Android allows
 * starting it after a geofence event) and gives it the location that triggered the event, so it decides at once,
 * with the exact fence shape, whether the person is inside or has left.
 */
public class GeofenceReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        if (!PresenceService.isOn(context)) return;
        GeofencingEvent event = GeofencingEvent.fromIntent(intent);
        if (event == null || event.hasError()) return;
        Intent service = new Intent(context, PresenceService.class);
        Location where = event.getTriggeringLocation();
        if (where != null) {
            service.putExtra("trigger_lat", where.getLatitude())
                .putExtra("trigger_lng", where.getLongitude())
                .putExtra("trigger_accuracy", where.hasAccuracy() ? where.getAccuracy() : -1f)
                .putExtra("trigger_time", where.getTime());
        }
        try {
            if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(service); else context.startService(service);
        } catch (Exception e) {
            android.util.Log.w("CampusPresense", "could not wake the on-campus count: " + e);
        }
    }
}
