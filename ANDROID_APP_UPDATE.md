# Android app: changes for the next build

The server side of these is done and tested (`tests/presence.php`, `tests/mobile_app.php`). The app needs the
changes below in its native background check (the part that runs while the app is closed). The pages inside the app
already have them.

Upload the new APK in **Advanced settings → Android app** with a higher version number, signed with **the same key**
as before. People on the old version then see "Update available" inside the app.

## 1. Buffer zone outside the fence

The token response (`user/presence_token.php`) and `user/presence_config.php` now include `buffer` (metres, now 20).

- Inside the fence: **inside**, as now.
- Outside the fence but within `buffer` metres of it: **can't tell**. Send nothing and keep the last side.
- Farther out: **outside** (send `why=left` as now).

The buffer is the fence pushed out by `buffer` metres with the same corners. `assets/js/fence-buffer.js`
(`fenceBufferRing`) has the exact shape the web uses: port it, or test the distance to the fence edge. Read
`buffer` from the server every time, so it can change without a new build.

## 2. Readings made without mobile data

GPS works offline, so the phone still knows when it crosses the fence. Today that reading is lost or sent late, and
the server logs it at the time it arrives.

- When the side changes, **save the reading on the phone** with the time it happened: `inside`, `why`, and the time
  in unix seconds.
- When there is a connection, **send the saved readings oldest first** to `presence_ping.php` with the extra field
  `at=<unix seconds>`. Remove each one only after an `ok` answer, and keep trying while offline.
- The token response includes `readingMaxAge` (seconds, now 86400). Drop saved readings older than that; the server
  answers `too_old` for them anyway.

The server logs the entry or exit at `at`. It ignores a reading older than something it already knows (a newer
reading or a card tap), and a late reading never counts toward the live "on campus now" number. Pings without `at`
work as before, so old app versions keep working.

## 3. Say the app version

Keep `CampusPresenseUser/<version>` in the WebView's browser name (user agent), with the **same version** you type when
uploading (for example `CampusPresenseUser/1.11`). The "Update available" bar compares the two.

## Before uploading: test on a phone

1. Walk out through the gate with mobile data **off**, wait 10 minutes, turn data back on. In **Scan History** the
   phone exit ("Last seen outside (phone)") shows the time you crossed, not the time data came back.
2. Stand just outside the fence (within the buffer) for 10 minutes. You stay **on campus**.
3. Walk well past the buffer. You are logged as **out**.
4. On a phone with the old app, after uploading: the **Update available** bar shows, and **Update** downloads the new
   APK.
