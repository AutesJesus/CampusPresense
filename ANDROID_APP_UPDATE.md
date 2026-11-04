# Android app 1.11: what changed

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
