package com.campuspresense.user;

import android.Manifest;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.os.Build;

import com.google.android.gms.location.Geofence;
import com.google.android.gms.location.GeofencingClient;
import com.google.android.gms.location.GeofencingRequest;
import com.google.android.gms.location.LocationServices;

import org.json.JSONArray;

/**
 * Android's own geofence around campus, as a wake-up call for "Count me on campus": the system notices the phone
 * crossing it even when the app is asleep or swiped away (Doze), and wakes GeofenceReceiver, which hands the location
 * to PresenceService. Android geofences are circles, so this is a circle around the whole fence; whether the phone is
 * really inside is still decided by the exact fence shape in PresenceService.
 * Needs Google Play services; in the background it needs "Allow all the time" location (asked for in MainActivity).
 */
final class CampusGeofence {
    private static final String ID = "campus";

    private CampusGeofence() { }

    private static PendingIntent intent(Context context) {
        Intent intent = new Intent(context, GeofenceReceiver.class);
        // Geofence events are added to this intent by the system, so it must be mutable (Android 12+).
        int flags = PendingIntent.FLAG_UPDATE_CURRENT | (Build.VERSION.SDK_INT >= 31 ? PendingIntent.FLAG_MUTABLE : 0);
        return PendingIntent.getBroadcast(context, 0, intent, flags);
    }

    /** (Re)registers the circle around the saved fence. Safe to call often: the same ID replaces the old one. */
    static void register(Context context) {
        if (context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) return;
        SharedPreferences prefs = context.getSharedPreferences(PresenceService.PREFS, Context.MODE_PRIVATE);
        double[] circle = circleAround(prefs.getString("presence_fence", "[]"));
        if (circle == null) return;
        try {
            GeofencingClient client = LocationServices.getGeofencingClient(context);
            Geofence fence = new Geofence.Builder()
                .setRequestId(ID)
                .setCircularRegion(circle[0], circle[1], (float) circle[2])
                .setExpirationDuration(Geofence.NEVER_EXPIRE)
                .setTransitionTypes(Geofence.GEOFENCE_TRANSITION_ENTER | Geofence.GEOFENCE_TRANSITION_EXIT)
                .setNotificationResponsiveness(60_000)
                .build();
            GeofencingRequest request = new GeofencingRequest.Builder()
                .setInitialTrigger(GeofencingRequest.INITIAL_TRIGGER_ENTER | GeofencingRequest.INITIAL_TRIGGER_EXIT)
                .addGeofence(fence)
                .build();
            client.addGeofences(request, intent(context))
                .addOnSuccessListener((ok) -> android.util.Log.i("CampusPresense", "campus geofence ready (" + Math.round(circle[2]) + " m)"))
                .addOnFailureListener((error) -> android.util.Log.w("CampusPresense", "geofence not added: " + error));
        } catch (SecurityException | IllegalStateException e) {
            android.util.Log.w("CampusPresense", "geofence not added: " + e);
        }
    }

    static void remove(Context context) {
        try { LocationServices.getGeofencingClient(context).removeGeofences(intent(context)); } catch (Exception ignored) { }
    }

    /** [lat, lng, radius in metres]: the middle of the fence and the farthest corner plus a margin (at least 150 m). */
    static double[] circleAround(String fenceJson) {
        try {
            JSONArray rings = new JSONArray(fenceJson);
            double sumLat = 0, sumLng = 0;
            int count = 0;
            for (int r = 0; r < rings.length(); r++) {
                JSONArray ring = rings.getJSONArray(r);
                for (int i = 0; i < ring.length(); i++) { sumLat += ring.getJSONArray(i).getDouble(0); sumLng += ring.getJSONArray(i).getDouble(1); count++; }
            }
            if (count == 0) return null;
            double lat = sumLat / count, lng = sumLng / count, far = 0;
            float[] result = new float[1];
            for (int r = 0; r < rings.length(); r++) {
                JSONArray ring = rings.getJSONArray(r);
                for (int i = 0; i < ring.length(); i++) {
                    android.location.Location.distanceBetween(lat, lng, ring.getJSONArray(i).getDouble(0), ring.getJSONArray(i).getDouble(1), result);
                    far = Math.max(far, result[0]);
                }
            }
            return new double[]{ lat, lng, Math.max(150, far + 40) };
        } catch (Exception e) {
            return null;
        }
    }
}
