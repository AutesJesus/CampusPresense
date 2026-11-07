# Android app 1.11: what changed

## Staff sign-in compatibility (website update; existing APKs supported)

The Android WebView intentionally blocks `/admin/` navigation. Staff entering their normal staff credentials on the
user sign-in form now continue through `/user/staff_profile.php`, `/user/staff_verify.php` and, when a temporary password
must be changed, `/user/staff_password.php`. These reuse the existing staff authentication and personal-profile mapping.
Remembered staff sign-ins also return to the user portal. No APK rebuild is required for this fix; deploy the website changes.

The user app's source is in `C:\xampp\campus-user-app` (build with `build.ps1`; keep `signing\` safe, every update must be
signed with that key). Version 1.11 (versionCode 12) adds three things to the background check
(`PresenceService.java`) and the app's settings (`MainActivity.java`):

1. **Buffer zone outside the fence.** The app reads `buffer` (metres, now 20) from `user/presence_token.php` and
   `user/presence_config.php`. Inside the fence counts as inside. Just outside, within the buffer, the phone keeps its
   last side and sends no "left". The shape is the fence pushed out with the same corners: the same as
   `assets/js/fence-buffer.js` (checked: identical to 0 m on the real fence).
2. **Arrivals and departures without mobile data.** They are saved on the phone with the time they happened and sent
   later, oldest first, with `at=<unix seconds>`. Each one stays saved until the server answers. Readings older than
   `readingMaxAge` (a day) are dropped. The server logs them at that time.
3. **Its real version** in the browser name (`CampusPresenseUser/1.11`), for the "Update available" bar.

Tested on the emulator against the local server: the arrival was logged at the time the phone saw it; 2 minutes in the
buffer zone logged no exit; and an exit made offline was kept on the phone and logged at its real time after
reconnecting.

## Releasing

1. Upload `dist\CampusPresense.apk` in **Advanced settings → Android app** with version **1.11**.
2. People on older versions see "Update available" inside the app and install it over the old one.
3. Keep an eye on the first day: in Scan History, phone exits ("Last seen outside (phone)") should show the time
   people crossed the fence.

## 1.12 (versionCode 13)

- Ignores old saved locations (more than 2 minutes old). Android hands one over when the check starts; its out-of-date
  "left" was ignored by the server, and the app then never sent the real one, so people stayed "on campus".
- In the buffer zone it sends nothing at all (no "still here" either), so the server keeps what it knows, including a
  card tap-out at the gate.
- The download page's popup shows the real download progress and an "Install now" button (`CampusApp.downloadProgress`,
  `CampusApp.installDownload`; the app asks Android for permission to install updates).

Upload `dist\CampusPresense.apk` in **Advanced settings → Android app** as version **1.12**.

## 1.13 (versionCode 14)

- Settings › "On-campus notification": Android requires a notification while an app checks the location in the background,
  and an app can't start it hidden (tested on Android 17: a note created silent was still shown). People can switch off
  just that one ("On-campus count"): the Hide button opens Android's setting for it (`CampusApp.countNoteSettings`), and
  the row shows whether it's shown (`CampusApp.countNoteShown`). Tested: with it switched off, counting carries on.
- The app's name is spelled "Campus Presence" (home screen, notifications, offline page).

Upload `dist\CampusPresense.apk` in **Advanced settings → Android app** as version **1.13**.

## 1.14 (versionCode 15): release this one

- Removed the install-apps permission (`REQUEST_INSTALL_PACKAGES`) and the "Install now" hook added in 1.12: Google Play
  Protect flagged the side-loaded app as harmful because of it. 1.14 asks for exactly the same permissions as 1.10.
- The download page's popup still shows the real progress; when it's complete it says to tap "Download complete" in the
  notifications, then Update (Android's own installer).
- Everything else from 1.11–1.13 stays: buffer zone, offline exit times, stuck-user fixes, "Hide the On-campus note",
  the name "Campus Presence". 1.12 and 1.13 were test builds only: don't upload them.

Upload `dist\CampusPresense.apk` in **Advanced settings → Android app** as version **1.14**.
