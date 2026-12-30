package ir.serviceyar.mobile

import android.content.Context
import com.google.firebase.FirebaseApp
import com.google.firebase.FirebaseOptions

object FirebaseBootstrap {
    fun initialize(context: Context): FirebaseApp? {
        FirebaseApp.getApps(context).firstOrNull()?.let { return it }
        val values = listOf(BuildConfig.FCM_PROJECT_ID, BuildConfig.FCM_APP_ID, BuildConfig.FCM_SENDER_ID, BuildConfig.FCM_API_KEY)
        if (values.any(String::isBlank)) return null
        return runCatching {
            FirebaseApp.initializeApp(context, FirebaseOptions.Builder()
                .setProjectId(BuildConfig.FCM_PROJECT_ID)
                .setApplicationId(BuildConfig.FCM_APP_ID)
                .setGcmSenderId(BuildConfig.FCM_SENDER_ID)
                .setApiKey(BuildConfig.FCM_API_KEY)
                .build())
        }.getOrNull()
    }
}
