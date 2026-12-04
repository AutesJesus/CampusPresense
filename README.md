# CampusPresence

**CampusPresence: Smart Campus Presence and Access Management System with RFID Verification, Occupancy Intelligence, Emergency Accountability and Executive Analytics**

Capstone Project and Research 2 (IT 433), Eastern Visayas State University – Ormoc Campus.
Researchers: Cyrel D. Nieva, Sidnhy A. Tuazon, Jesus Autes. Adviser: Joseph Jaymel Morpos.

- Live system: https://evsu-campuspresence.duckdns.org/CampusPresense_2.0/
- Staff sign-in: https://evsu-campuspresence.duckdns.org/CampusPresense_2.0/admin/login.php
- Android app download: https://evsu-campuspresence.duckdns.org/CampusPresense_2.0/download.php

## What it does

| Module | Summary |
|---|---|
| RFID gate verification | Card taps at the gate are matched to a person and logged as entry or exit; the registered photo is shown for comparison. Works offline and syncs later. |
| Campus presence | Who is on campus, from each person's latest tap (entries expire after 16 hours). |
| Building-area occupancy | Estimated counts per building from the Android app's geofence check (counts only, no exact coordinates stored). |
| Emergency accountability | Emergency mode, counts saved every 5 minutes, a locked roll call, Drill Report with headcount comparison. |
| Alerts and notifications | Campus alerts in the app, push notifications (Firebase), and email; missing-card alerts to the owner. |
| Safety map and routing | Safe areas, hazards, closures; shortest safe route (Dijkstra) to the nearest safe area. |
| Executive analytics | Peak hours, busiest days, card-match rate, heat map, printable overall report. |
| Accounts and roles | Admin, Security, DRRM, Scanner, Adviser (view only), Student, Employee; server-side permission checks; audit log. |

## Tech stack

PHP 8 (no framework), MariaDB 10.11, Apache 2.4 with HTTPS, plain HTML/CSS/JavaScript, Leaflet maps,
sql.js + IndexedDB for the offline scanner, Firebase Cloud Messaging for push. Android app (Java, WebView)
and Windows staff app (C#, .NET Framework 4.8, WebView2) are separate projects that open these pages.

## Folder layout

```
admin/      staff pages (scanner, offline scanner, dashboard, occupancy, alerts, analytics, backup, ...)
user/       student and employee portal (also used inside the Android app)
includes/   shared PHP: database setup, sign-in, roles, scans, presence, occupancy, push, mail, backup
assets/     CSS, JavaScript, fonts, images, and vendored libraries (assets/vendor)
scripts/    command-line tools: bootstrap_admin.php, occupancy_history.php
tests/      automated test suites (synthetic data, run in CI)
storage/    runtime keys and backups (not in Git)
uploads/    profile photos and app files (not in Git)
```

## The deployed system

| | |
|---|---|
| Server | Amazon Lightsail, Singapore region |
| Software | Debian 12, Apache 2.4.71 with HTTPS (Let's Encrypt), PHP 8.5.11, MariaDB 10.11.19 |
| Address | https://evsu-campuspresence.duckdns.org/CampusPresense_2.0/ |
| Website folder | `/var/www/html/CampusPresense_2.0` |
| Private settings | `/etc/campuspresense/secrets.php` (readable only by root and the web server) |
| Upload limits | `upload_max_filesize = 1024M`, `post_max_size = 1100M` (for backups and app files) |

Required PHP extensions: mysqli, mbstring, openssl, curl, zip, zlib.

## Setting up a new server

1. Install Apache, MariaDB, PHP with the extensions above, Git, rsync and Certbot; turn on HTTPS with
   `sudo certbot --apache -d <domain>`.
2. Clone this repository to `/home/admin/campus-repo` and run `campus-deploy` (see Deployment) to copy it to
   `/var/www/html/CampusPresense_2.0`.
3. Write the private settings file (see Configuration) and add
   `SetEnv CAMPUSPRESENSE_PRIVATE_CONFIG /etc/campuspresense/secrets.php` to the Apache site; reload Apache.
4. Open the site once. The system creates the `campus_presense` database and all of its tables by itself.
5. Create the first administrator (there is no default admin/admin account). Starting the line with a
   space keeps the password out of the shell history:

   ```bash
    sudo -u www-data env CAMPUSPRESENSE_PRIVATE_CONFIG=/etc/campuspresense/secrets.php \
      CAMPUSPRESENSE_ADMIN_USERNAME=campus-admin CAMPUSPRESENSE_ADMIN_PASSWORD='<a unique password>' \
      php /var/www/html/CampusPresense_2.0/scripts/bootstrap_admin.php
   ```

6. Sign in at `/admin/login.php` and set up the campus map, buildings, gates and staff accounts
   (see the Administrator's Guide).

## Configuration

Settings are read from environment variables or from a private PHP file outside the website folder whose
path is given in `CAMPUSPRESENSE_PRIVATE_CONFIG` (on the server: `/etc/campuspresense/secrets.php`, set with
`SetEnv` in the Apache site). The file returns an array of the settings below. **Never commit it.**

| Setting | Purpose | Default |
|---|---|---|
| `CAMPUSPRESENSE_DB_HOST`, `_DB_USER`, `_DB_PASSWORD`, `_DB_NAME` | Database connection | `127.0.0.1`, `root`, empty, `campus_presense` |
| `CAMPUSPRESENSE_BASE_URL` | Address of the site, used in emails and links | must be set to the live address |
| `CAMPUSPRESENSE_TIMEZONE` | Campus time zone | `Asia/Manila` |
| `CAMPUSPRESENSE_SMTP_HOST`, `_PORT`, `_USER`, `_PASSWORD`, `_FROM_EMAIL`, `_FROM_NAME` | Email (SMTP) | |
| `CAMPUSPRESENSE_SES_SMTP_*`, `CAMPUSPRESENSE_SES_FROM_*`, `CAMPUSPRESENSE_AWS_REGION` | Email through Amazon SES instead | |
| `CAMPUSPRESENSE_FCM_SERVICE_ACCOUNT` | Firebase service account (push notifications) | |
| `CAMPUSPRESENSE_TURNSTILE_SITE_KEY`, `_SECRET_KEY` | Cloudflare Turnstile robot check after wrong passwords | off |
| `CAMPUSPRESENSE_SMS_GATEWAY_URL`, `_USER`, `_PASSWORD` | SMS Gateway for Android (optional) | off |

Which email service sends is chosen in **Advanced settings › Email service**. More detail: `SECURITY_SETUP.md`.

## Deployment

The live server keeps a clone in `/home/admin/campus-repo`. `campus-deploy` pulls the latest code, backs up
the database (keeps 10), saves the current site for rollback, copies the code (leaving out `tests/`, `*.md`,
`storage/`, `uploads/`), and reloads Apache. `campus-rollback` restores the previous code.

## Backup and restore (built into the system)

Backups are made and restored inside the system itself, on the deployed site, by an Admin:
**Advanced settings** (`/admin/backup.php`).

**Create a backup**
1. Sign in as Admin and open Advanced settings.
2. Under *Create a backup*, enter a backup password (at least 12 characters) twice.
3. Tick *Include profile and cover photos* to save the photos too.
4. Click *Download backup*. A `.cpbackup` file is downloaded. Keep it, and the password, somewhere safe.
   The password cannot be recovered; without it nobody can open the backup.

**Restore a backup**
1. Under *Restore from a backup*, choose the `.cpbackup` file (up to 1 GB) and enter its password.
   The system shows what is inside without changing anything.
2. Enter your own admin password, tick *Replace the current data with this backup*, and click *Restore backup*.
3. Before replacing anything, the system saves a safety copy of the current data on the server (the newest
   five are kept, listed under *Safety copies*). If the safety copy cannot be saved, the restore stops.

**What a backup holds:** accounts, staff, roles and permissions, settings, gate scans, temporary cards,
reports, tickets, notifications, alerts, map and emergency setup, buildings, hotlines, audit log, and
(optionally) profile photos. Sign-in codes, reset links, sign-in attempts and phone inside/outside readings
are not saved and are cleared on restore. Each file is compressed and encrypted with AES-256-GCM, with the
key made from the password by PBKDF2-SHA256 (600,000 rounds); a wrong password or an edited file is
rejected before anything is restored.

**Data reset** (*Advanced database settings*, same page) removes chosen data, for example before a new
pilot. It opens only after the admin password is entered (for 10 minutes), asks the admin to type `RESET`,
saves a safety copy first, and is recorded in the audit log.

## Tests

Every suite in `tests/` builds its own synthetic data inside rolled-back transactions:

```
php tests/scanner_pages.php        # one suite
for f in tests/*.php; do php "$f"; done
```

GitHub Actions (`.github/workflows/tests.yml`) runs all suites on each push to `main` with PHP 8.0 and 8.4
against a fresh MariaDB 10.11.

## Related projects

- Android app (`campus-user-app`): Java, WebView, Firebase Messaging, Google Play services location; min API 24, target 36. Notes: `ANDROID_APP_UPDATE.md`.
- Windows staff app (`campus-staff-app`): C# on .NET Framework 4.8 with Microsoft Edge WebView2.

## Privacy

Real people's photos, database dumps, backups and keys are excluded by `.gitignore`. The phone app sends
only inside/outside, the building area and an approximate 25 m square, never exact coordinates.
