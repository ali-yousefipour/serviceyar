package ir.serviceyar.mobile

import android.app.NotificationChannel
import android.app.NotificationManager
import android.os.Build
import androidx.core.app.NotificationCompat
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

class ServiceYarMessagingService : FirebaseMessagingService() {
    override fun onMessageReceived(message: RemoteMessage) {
        if (message.notification == null) return // notification payload is shown by FCM when the app is backgrounded
        val manager = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            manager.createNotificationChannel(NotificationChannel("serviceyar_parent_nearby", "نزدیک‌شدن سرویس", NotificationManager.IMPORTANCE_HIGH))
        }
        manager.notify(5200, NotificationCompat.Builder(this, "serviceyar_parent_nearby")
            .setSmallIcon(android.R.drawable.ic_dialog_info)
            .setContentTitle(message.notification?.title ?: "سرویس‌یار · خودروی سرویس نزدیک است")
            .setContentText(message.notification?.body ?: "خودروی سرویس به محدودهٔ سوارشدن نزدیک شده است.")
            .setAutoCancel(true).build())
    }
}
