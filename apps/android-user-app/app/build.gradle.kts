// Campus Presense user app. Build with build.ps1 (it runs Gradle with the Java that comes with Android Studio).
//   -PserverUrl=â€¦   the site the app opens (default: the live site)
//   -PtestBuild=true allows http:// (for testing against a computer on the same network) and debugging
plugins {
    id("com.android.application")
    id("com.google.gms.google-services") // reads google-services.json (Firebase project) next to this file
}

val serverUrl = (findProperty("serverUrl") as String?)?.let { if (it.endsWith("/")) it else "$it/" }
    ?: "https://campus-presence.site/CampusPresense_2.0/"
val testBuild = findProperty("testBuild") == "true"
val signingDir = rootProject.file("signing")

android {
    namespace = "com.campuspresense.user"
    compileSdk = 36

    defaultConfig {
        applicationId = "com.campuspresense.user"
        minSdk = 24
        targetSdk = 36
        versionCode = 16
        versionName = "1.15"
        resValue("string", "server_url", serverUrl)
        manifestPlaceholders["cleartext"] = testBuild.toString()
    }

    signingConfigs {
        create("campus") {
            storeFile = File(signingDir, "campus-presense-user.keystore")
            storePassword = File(signingDir, "password.txt").readText().trim()
            keyAlias = "campuspresense"
            keyPassword = storePassword
        }
    }

    buildTypes {
        getByName("release") {
            isMinifyEnabled = false
            signingConfig = signingConfigs.getByName("campus")
        }
        getByName("debug") {
            signingConfig = signingConfigs.getByName("campus")
        }
    }

    sourceSets {
        getByName("main") {
            manifest.srcFile("../src/AndroidManifest.xml")
            java.setSrcDirs(listOf("../src/java"))
            res.setSrcDirs(listOf("../src/res"))
            assets.setSrcDirs(listOf("../src/assets"))
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    buildFeatures {
        resValues = true
    }
}

dependencies {
    implementation(platform("com.google.firebase:firebase-bom:34.19.0"))
    implementation("com.google.firebase:firebase-messaging")
    // Android's geofencing (wakes "Count me on campus" when the phone crosses the campus area).
    implementation("com.google.android.gms:play-services-location:21.3.0")
}
