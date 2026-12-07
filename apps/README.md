# CampusPresence apps (source code)

| Folder | App | Language |
|---|---|---|
| `android-user-app/` | CampusPresence user app for Android (sign-up, campus map and routes, GPS geofencing, push notifications) | Java, Gradle |
| `windows-staff-app/` | Campus Presense Staff, the Windows app for admins, Security and DRRM staff (opens the staff portal, offline gate scanning) | C# (.NET Framework 4.8, WebView2) |

## Not included, on purpose

- `android-user-app/signing/`: the keystore that signs the APK and its password. Every update must be signed with the same key, so it is kept offline.
- `android-user-app/app/google-services.json`: the Firebase configuration for push notifications (download it from the Firebase console).
- Build output (`build/`, `dist/`, `.gradle/`).

## Building

- Android: `powershell -ExecutionPolicy Bypass -File build.ps1` in `android-user-app/` (needs Android Studio's JDK and SDK, `app/google-services.json` and `signing/`). Output: `dist/CampusPresense.apk`.
- Windows: `powershell -ExecutionPolicy Bypass -File build.ps1` in `windows-staff-app/` (uses the C# compiler that comes with Windows). Output: `dist/` (Setup and Portable .exe). The script reads the icon from `..\htdocs\CampusPresense_2.0\assets\img\icon-512.png`, so it is meant to be run from `C:\xampp\campus-staff-app`.

The working copies are built from `C:\xampp\campus-user-app` and `C:\xampp\campus-staff-app`; these folders are copies of their source for the repository.

`apps/.htaccess` blocks web access, because the deploy copies the whole repository to the live site.
