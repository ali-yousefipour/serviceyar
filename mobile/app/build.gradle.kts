plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("org.jetbrains.kotlin.plugin.compose")
}

fun quotedGradleProperty(name: String): String {
    val value = providers.gradleProperty(name).orNull.orEmpty()
        .replace("\\", "\\\\").replace("\"", "\\\"")
    return "\"$value\""
}

android {
    namespace = "ir.serviceyar.mobile"
    compileSdk = 35
    defaultConfig {
        applicationId = "ir.serviceyar.mobile"
        minSdk = 23
        targetSdk = 35
        versionCode = 1
        versionName = "0.1.0"
        buildConfigField("String", "API_BASE_URL", "\"https://service-yar.ir\"")
        buildConfigField("String", "FCM_PROJECT_ID", quotedGradleProperty("fcmProjectId"))
        buildConfigField("String", "FCM_APP_ID", quotedGradleProperty("fcmAppId"))
        buildConfigField("String", "FCM_SENDER_ID", quotedGradleProperty("fcmSenderId"))
        buildConfigField("String", "FCM_API_KEY", quotedGradleProperty("fcmApiKey"))
    }
    buildFeatures { compose = true; buildConfig = true }
    compileOptions { sourceCompatibility = JavaVersion.VERSION_17; targetCompatibility = JavaVersion.VERSION_17 }
    kotlinOptions { jvmTarget = "17" }
}

dependencies {
    implementation(platform("androidx.compose:compose-bom:2025.05.01"))
    implementation("androidx.activity:activity-compose:1.10.1")
    implementation("androidx.core:core-ktx:1.16.0")
    implementation("androidx.compose.ui:ui")
    implementation("androidx.compose.ui:ui-tooling-preview")
    implementation("androidx.compose.material3:material3")
    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.10.2")
    implementation(platform("com.google.firebase:firebase-bom:35.1.0"))
    implementation("com.google.firebase:firebase-messaging")
    debugImplementation("androidx.compose.ui:ui-tooling")
}
