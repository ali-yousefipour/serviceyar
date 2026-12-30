package ir.serviceyar.mobile

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Service
import android.content.Context
import android.content.Intent
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Build
import android.os.Bundle
import android.os.IBinder
import androidx.core.app.NotificationCompat
import org.json.JSONObject
import java.util.concurrent.Executors

/** Started only from the visible driver UI after an explicit service-start action. */
class TrackingForegroundService : Service(), LocationListener {
    private val worker = Executors.newSingleThreadExecutor()
    private lateinit var manager: LocationManager
    private var serviceId = 0
    private var token = ""
    private var csrf = ""

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        serviceId = intent?.getIntExtra(EXTRA_SERVICE_ID, 0) ?: 0
        token = intent?.getStringExtra(EXTRA_TOKEN).orEmpty()
        csrf = intent?.getStringExtra(EXTRA_CSRF).orEmpty()
        if (serviceId < 1 || token.isBlank()) { stopSelf(); return START_NOT_STICKY }
        createChannel()
        startForeground(NOTIFICATION_ID, notification("سرویس فعال است؛ موقعیت با شرکت و اولیای مجاز به اشتراک گذاشته می‌شود."))
        manager = getSystemService(Context.LOCATION_SERVICE) as LocationManager
        try {
            manager.requestLocationUpdates(LocationManager.GPS_PROVIDER, 10_000L, 15f, this)
        } catch (_: SecurityException) {
            stopSelf()
        } catch (_: Exception) {
            stopSelf()
        }
        return START_NOT_STICKY
    }

    override fun onLocationChanged(location: Location) {
        if (location.accuracy > 150f) return
        val lat = location.latitude; val lon = location.longitude; val accuracy = location.accuracy
        worker.execute {
            try { ServiceYarApi().recordLocation(token, csrf, serviceId, lat, lon, accuracy) }
            catch (_: Exception) { updateNotification("ارسال موقعیت قطع شده است؛ اتصال اینترنت را بررسی کنید.") }
        }
    }

    override fun onProviderDisabled(provider: String) { updateNotification("مکان‌یاب خاموش است؛ ارسال موقعیت انجام نمی‌شود.") }
    override fun onProviderEnabled(provider: String) { updateNotification("مکان‌یاب روشن است؛ موقعیت سرویس بررسی می‌شود.") }
    @Deprecated("Required by LocationListener on supported Android versions")
    override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) = Unit

    override fun onDestroy() {
        if (::manager.isInitialized) runCatching { manager.removeUpdates(this) }
        worker.shutdownNow()
        super.onDestroy()
    }

    private fun createChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(CHANNEL_ID, "وضعیت سرویس راننده", NotificationManager.IMPORTANCE_LOW)
            getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        }
    }
    private fun notification(text: String): Notification = NotificationCompat.Builder(this, CHANNEL_ID)
        .setSmallIcon(android.R.drawable.ic_menu_mylocation).setContentTitle("سرویس‌یار · سرویس فعال")
        .setContentText(text).setOngoing(true).setOnlyAlertOnce(true).build()
    private fun updateNotification(text: String) {
        getSystemService(NotificationManager::class.java).notify(NOTIFICATION_ID, notification(text))
    }

    companion object {
        private const val CHANNEL_ID = "serviceyar_driver_tracking"
        private const val NOTIFICATION_ID = 7105
        const val EXTRA_SERVICE_ID = "service_id"
        const val EXTRA_TOKEN = "access_token"
        const val EXTRA_CSRF = "csrf_token"
    }
}
