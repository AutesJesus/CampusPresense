# Builds the Campus Presense user app (Android APK) with Gradle, the Android SDK and the Java that comes with
# Android Studio. Output: dist\CampusPresense.apk (signed, installable).
# Usage: powershell -ExecutionPolicy Bypass -File build.ps1
#        build.ps1 -Test -Server http://localhost/CampusPresense_2.0/   (test build: dist\CampusPresense-test.apk, allows http)
# Push notifications use Firebase: app\google-services.json must be here (from the Firebase console).
# Keep signing\ safe: future updates must be signed with the same key, or phones refuse to update.
param([string]$Server = '', [switch]$Test)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$dist = Join-Path $root 'dist'
$env:JAVA_HOME = 'C:\Program Files\Android\Android Studio\jbr'
$env:ANDROID_HOME = Join-Path $env:LOCALAPPDATA 'Android\Sdk'
$env:Path = "$env:JAVA_HOME\bin;$env:Path"
# The project's Gradle wrapper (gradlew.bat) downloads the right Gradle version by itself the first time.
$gradle = Get-Item (Join-Path $root 'gradlew.bat')
if (-not (Test-Path (Join-Path $root 'app\google-services.json'))) { throw 'app\google-services.json is missing (Firebase console > Project settings > Your apps).' }

$arguments = @('-p', $root, 'assembleRelease', '--console=plain', '-q')
if ($Server) { $arguments += "-PserverUrl=$Server" }
if ($Test) { $arguments += '-PtestBuild=true' }
& $gradle.FullName @arguments
if ($LASTEXITCODE) { throw 'Gradle build failed' }

New-Item -ItemType Directory -Force $dist | Out-Null
$name = if ($Test) { 'CampusPresense-test.apk' } else { 'CampusPresense.apk' }
Copy-Item (Join-Path $root 'app\build\outputs\apk\release\app-release.apk') (Join-Path $dist $name) -Force
Write-Host "Built $dist\$name"
