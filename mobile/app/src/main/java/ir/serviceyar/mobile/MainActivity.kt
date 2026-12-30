package ir.serviceyar.mobile

import android.os.Bundle
import android.content.Intent
import android.net.Uri
import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import android.app.NotificationChannel
import android.app.NotificationManager
import androidx.activity.ComponentActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.lightColorScheme
import androidx.compose.ui.graphics.Color
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.setValue
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import androidx.core.content.ContextCompat.startForegroundService
import androidx.core.app.NotificationCompat
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONObject

class MainActivity : ComponentActivity() {
    private val api = ServiceYarApi()
    private lateinit var vault: TokenVault

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        vault = TokenVault(this)
        setContent {
            MaterialTheme(colorScheme = lightColorScheme(
                primary = Color(0xFF005B35), onPrimary = Color.White,
                secondary = Color(0xFF936B00), background = Color(0xFFF5F8F5),
                surface = Color.White, surfaceVariant = Color(0xFFEAF2EC),
                error = Color(0xFF9A2E3E)
            )) {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) {
                    Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) {
                        MobileApp(api, vault)
                    }
                }
            }
        }
    }
}

@Composable
private fun MobileApp(api: ServiceYarApi, vault: TokenVault) {
    val scope = rememberCoroutineScope()
    var sessionText by remember { mutableStateOf(vault.read()) }
    var identities by remember { mutableStateOf<List<PortalIdentity>>(emptyList()) }
    var selected by remember { mutableStateOf<PortalIdentity?>(null) }
    var dashboard by remember { mutableStateOf<JSONObject?>(null) }
    var parentLocation by remember { mutableStateOf<JSONObject?>(null) }
    var previouslyNearby by remember { mutableStateOf(false) }
    var driverServices by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var username by remember { mutableStateOf("") }
    var password by remember { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf("") }
    val context = androidx.compose.ui.platform.LocalContext.current
    val locationPermission = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { }
    val notificationPermission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { }

    fun run(action: suspend () -> Unit) {
        scope.launch {
            busy = true; error = ""
            try { action() } catch (e: Exception) { error = e.message ?: "درخواست انجام نشد." }
            finally { busy = false }
        }
    }

    val stored = remember(sessionText) {
        runCatching { sessionText?.let { JSONObject(it) } }.getOrNull()
    }
    val token = stored?.optString("token")?.takeIf(String::isNotBlank)

    LaunchedEffect(token, selected?.type, selected?.agencyId, selected?.partyId) {
        if (token != null && selected?.type == "parent") {
            while (true) {
                try {
                    val latest = withContext(Dispatchers.IO) { api.parentLocation(token, selected!!) }
                    parentLocation = latest
                    val nearby = latest.optBoolean("active") && latest.optBoolean("fresh") && latest.optBoolean("nearby")
                    if (nearby && !previouslyNearby) postNearbyNotification(context, latest.optInt("distanceMeters"))
                    previouslyNearby = nearby
                } catch (_: Exception) { parentLocation = null }
                delay(20_000)
            }
        } else { parentLocation = null; previouslyNearby = false }
    }

    androidx.compose.foundation.layout.Box(Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 18.dp)
            .padding(bottom = 16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.fillMaxWidth().padding(18.dp), verticalArrangement = Arrangement.spacedBy(5.dp)) {
                    Text("سرویس‌یار", style = MaterialTheme.typography.headlineMedium, color = MaterialTheme.colorScheme.primary)
                    Text("پنل امن رانندگان و اولیای دانش‌آموزان", style = MaterialTheme.typography.bodyMedium)
                }
            }

            if (token == null) {
                OutlinedTextField(username, { username = it }, Modifier.fillMaxWidth(), label = { Text("نام کاربری یا شماره همراه") }, singleLine = true)
                OutlinedTextField(password, { password = it }, Modifier.fillMaxWidth(), label = { Text("رمز عبور") }, singleLine = true, visualTransformation = PasswordVisualTransformation())
                Button(onClick = {
                    run {
                        val signedIn = withContext(Dispatchers.IO) { api.login(username.trim(), password) }
                        val encrypted = JSONObject().put("token", signedIn.token).put("csrf", signedIn.csrf).toString()
                        vault.write(signedIn.token, signedIn.csrf)
                        sessionText = encrypted
                        identities = withContext(Dispatchers.IO) { api.memberships(signedIn.token) }
                    }
                }, enabled = !busy && username.isNotBlank() && password.isNotEmpty(), modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("ورود") }
            } else if (selected == null) {
                Text("حساب‌های مجاز", style = MaterialTheme.typography.titleLarge, color = MaterialTheme.colorScheme.primary)
                if (identities.isEmpty()) {
                    Card(Modifier.fillMaxWidth()) {
                        Column(Modifier.fillMaxWidth().padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                            Text("حساب راننده یا ولیِ مرتبط با این شماره پیدا نشد.")
                            Button(onClick = { run { identities = withContext(Dispatchers.IO) { api.memberships(token) } } },
                                enabled = !busy, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("دریافت دوبارهٔ حساب‌ها") }
                        }
                    }
                }
                identities.forEach { identity ->
                    Card(Modifier.fillMaxWidth()) {
                        Row(Modifier.fillMaxWidth().padding(16.dp), horizontalArrangement = Arrangement.SpaceBetween, verticalAlignment = Alignment.CenterVertically) {
                            Column { Text(if (identity.type == "driver") "راننده" else "ولی دانش‌آموز"); Text(identity.agencyName) }
                            Button(modifier = Modifier.height(48.dp), onClick = {
                                selected = identity
                                run {
                                    dashboard = withContext(Dispatchers.IO) { api.dashboard(token, identity) }
                                    if (identity.type == "driver") driverServices = withContext(Dispatchers.IO) { api.driverServices(token) }
                                }
                            }) { Text("ورود به پنل") }
                        }
                    }
                }
                OutlinedButton(onClick = {
                    run {
                        val csrf = stored?.optString("csrf").orEmpty()
                        withContext(Dispatchers.IO) { api.logout(token, csrf) }
                        vault.clear(); sessionText = null; identities = emptyList()
                    }
                }, enabled = !busy) { Text("خروج امن") }
            } else {
                Text(if (selected?.type == "driver") "پنل راننده" else "پنل ولی", style = MaterialTheme.typography.titleLarge)
                Text(selected?.agencyName.orEmpty())
                dashboard?.let { PortalSummary(it, selected?.type == "driver") }
                if (selected?.type == "driver") {
                    Text("سرویس‌های من", style = MaterialTheme.typography.titleMedium)
                    driverServices.forEach { service ->
                        val serviceId = service.optInt("id")
                        val active = service.optInt("trackingSessionId") > 0
                        Card(Modifier.fillMaxWidth()) {
                            Column(Modifier.fillMaxWidth().padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                Text(service.optString("title", "سرویس"), style = MaterialTheme.typography.titleSmall)
                                Text("مدرسه: ${service.optString("schoolName", "ثبت نشده")}")
                                Text("دانش‌آموزان سرویس: ${service.optInt("studentCount").toPersianDigits()}")
                                Button(enabled = !busy && serviceId > 0, onClick = {
                                    if (!active && ContextCompat.checkSelfPermission(context, Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
                                        val permissions = mutableListOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)
                                        if (Build.VERSION.SDK_INT >= 33) permissions.add(Manifest.permission.POST_NOTIFICATIONS)
                                        locationPermission.launch(permissions.toTypedArray())
                                    } else run {
                                        val csrf = stored?.optString("csrf").orEmpty()
                                        if (active) {
                                            withContext(Dispatchers.IO) { api.stopService(token, csrf, serviceId) }
                                            context.stopService(Intent(context, TrackingForegroundService::class.java))
                                        } else {
                                            withContext(Dispatchers.IO) { api.startService(token, csrf, serviceId) }
                                            val tracking = Intent(context, TrackingForegroundService::class.java)
                                                .putExtra(TrackingForegroundService.EXTRA_SERVICE_ID, serviceId)
                                                .putExtra(TrackingForegroundService.EXTRA_TOKEN, token)
                                                .putExtra(TrackingForegroundService.EXTRA_CSRF, csrf)
                                            startForegroundService(context, tracking)
                                        }
                                        driverServices = withContext(Dispatchers.IO) { api.driverServices(token) }
                                    }
                                }, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text(if (active) "پایان سرویس" else "روشن‌کردن سرویس") }
                            }
                        }
                    }
                    if (driverServices.isEmpty()) Card(Modifier.fillMaxWidth()) {
                        Text("سرویس فعالی به این راننده اختصاص داده نشده است.", Modifier.padding(14.dp))
                    }
                    val students = dashboard?.optJSONArray("students") ?: JSONArray()
                    if (students.length() > 0) Text("دانش‌آموزان سرویس و مسیر", style = MaterialTheme.typography.titleMedium)
                    for (index in 0 until students.length()) {
                        val student = students.optJSONObject(index) ?: continue
                        val studentId = student.optInt("studentId")
                        val serviceId = student.optInt("id")
                        val name = "${student.optString("first_name")} ${student.optString("last_name")}".trim()
                        Card(Modifier.fillMaxWidth()) {
                            Column(Modifier.fillMaxWidth().padding(14.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                                Text(name, style = MaterialTheme.typography.titleSmall)
                                Text(student.optString("pickup_address", "نشانی ثبت نشده"))
                                OutlinedButton(enabled = !busy && studentId > 0 && serviceId > 0, onClick = {
                                    run {
                                        val point = withContext(Dispatchers.IO) { api.driverPickupLocation(token, serviceId, studentId) }
                                        openNeshan(context, point.getDouble("latitude"), point.getDouble("longitude"), name)
                                    }
                                }) { Text("مسیریابی با نشان") }
                            }
                        }
                    }
                } else if (selected?.type == "parent") {
                    Text("موقعیت سرویس فرزند", style = MaterialTheme.typography.titleMedium)
                    Button(enabled = !busy, onClick = {
                        if (Build.VERSION.SDK_INT >= 33 && ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                            notificationPermission.launch(Manifest.permission.POST_NOTIFICATIONS)
                        }
                        run {
                            val identity = selected ?: return@run
                            val csrf = stored?.optString("csrf").orEmpty()
                            withContext(Dispatchers.IO) { api.savePickupConsent(token, csrf, identity) }
                            parentLocation = withContext(Dispatchers.IO) { api.parentLocation(token, identity) }
                            val firebase = FirebaseBootstrap.initialize(context)
                            if (firebase != null) {
                                com.google.firebase.messaging.FirebaseMessaging.getInstance().token
                                    .addOnSuccessListener { fcmToken ->
                                        scope.launch {
                                            try { withContext(Dispatchers.IO) { api.registerDevice(token, csrf, identity, fcmToken) } }
                                            catch (_: Exception) { error = "ثبت اعلان خودکار انجام نشد؛ اتصال اعلان بررسی شود." }
                                        }
                                    }
                            } else error = "تنظیم Firebase موجود نیست؛ اعلان تا زمان پیکربندی FCM فعال نخواهد شد."
                        }
                    }, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("رضایت و فعال‌سازی محدودهٔ ۵۰۰ متری") }
                    OutlinedButton(enabled = !busy, onClick = {
                        run {
                            val identity = selected ?: return@run
                            val csrf = stored?.optString("csrf").orEmpty()
                            withContext(Dispatchers.IO) { api.revokePickupConsent(token, csrf, identity) }
                            parentLocation = null
                            previouslyNearby = false
                        }
                    }, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("لغو اشتراک موقعیت و اعلان‌ها") }
                    parentLocation?.let { current ->
                        Text(when {
                            !current.optBoolean("active") -> "برای این دانش‌آموز رضایت موقعیت یا سرویس فعال وجود ندارد."
                            !current.optBoolean("fresh") -> "موقعیت خودرو تازه نیست؛ آخرین زمان دریافت را بررسی کنید."
                            current.optBoolean("nearby") -> "خودرو نزدیک محل سوارشدن است (${current.optInt("distanceMeters")} متر)."
                            else -> "موقعیت سرویس فعال است؛ فاصله: ${current.optInt("distanceMeters")} متر."
                        })
                    }
                }
                OutlinedButton(onClick = { selected = null; dashboard = null }, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("بازگشت به حساب‌ها") }
                OutlinedButton(onClick = {
                    run {
                        val csrf = stored?.optString("csrf").orEmpty()
                        withContext(Dispatchers.IO) { api.logout(token, csrf) }
                        vault.clear(); sessionText = null; identities = emptyList(); selected = null; dashboard = null
                    }
                }, enabled = !busy, modifier = Modifier.fillMaxWidth().height(48.dp)) { Text("خروج امن") }
            }
            if (error.isNotBlank()) Card(Modifier.fillMaxWidth()) { Text(error, Modifier.padding(14.dp), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium) }
            if (busy) { Spacer(Modifier.height(8.dp)); CircularProgressIndicator(Modifier.align(Alignment.CenterHorizontally)); Text("در حال دریافت اطلاعات…", Modifier.align(Alignment.CenterHorizontally), style = MaterialTheme.typography.bodySmall) }
            Text("موقعیت زنده فقط در مرحلهٔ سرویس فعال به اشتراک گذاشته خواهد شد.", style = MaterialTheme.typography.bodySmall)
        }
    }
}

private fun postNearbyNotification(context: android.content.Context, distance: Int) {
    if (Build.VERSION.SDK_INT >= 33 && ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return
    val manager = context.getSystemService(NotificationManager::class.java)
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
        manager.createNotificationChannel(NotificationChannel("serviceyar_parent_nearby", "نزدیک‌شدن سرویس", NotificationManager.IMPORTANCE_HIGH))
    }
    val notification = NotificationCompat.Builder(context, "serviceyar_parent_nearby")
        .setSmallIcon(android.R.drawable.ic_dialog_info).setContentTitle("سرویس‌یار · خودروی سرویس نزدیک است")
        .setContentText("خودرو در محدودهٔ ۵۰۰ متری محل سوارشدن قرار دارد؛ فاصلهٔ تقریبی $distance متر است.")
        .setAutoCancel(true).build()
    manager.notify(5200, notification)
}

private fun openNeshan(context: android.content.Context, latitude: Double, longitude: Double, label: String) {
    val uri = Uri.parse("geo:$latitude,$longitude?q=$latitude,$longitude(${Uri.encode(label)})")
    val neshan = Intent(Intent.ACTION_VIEW, uri).setPackage("org.rajman.neshan.traffic.tehran.navigator")
    try { context.startActivity(neshan) }
    catch (_: android.content.ActivityNotFoundException) {
        context.startActivity(Intent.createChooser(Intent(Intent.ACTION_VIEW, uri), "بازکردن مسیر با نقشه"))
    }
}

private fun Int.toPersianDigits(): String = toString().toPersianDigits()
private fun String.toPersianDigits(): String = map { char -> if (char in '0'..'9') ('۰'.code + (char.code - '0'.code)).toChar() else char }.joinToString("")

@Composable
private fun PortalSummary(data: JSONObject, driver: Boolean) {
    val primary = data.optJSONObject(if (driver) "driver" else "student") ?: JSONObject()
    val fullName = listOf(primary.optString("first_name"), primary.optString("last_name"))
        .filter(String::isNotBlank).joinToString(" ")
    if (fullName.isNotBlank()) Text(fullName, style = MaterialTheme.typography.titleMedium)
    primary.optString("national_code").takeIf(String::isNotBlank)?.let { Text("کد ملی: ${it.toPersianDigits()}") }
    val services = data.optJSONArray(if (driver) "services" else "services") ?: JSONArray()
    Text("سرویس‌های ثبت‌شده: ${services.length().toPersianDigits()}")
    for (index in 0 until minOf(services.length(), 30)) {
        val service = services.optJSONObject(index) ?: continue
        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(5.dp)) {
                Text(service.optString("title", service.optString("code", "سرویس")), style = MaterialTheme.typography.titleSmall)
                service.optString("driverFirstName").takeIf(String::isNotBlank)?.let { Text("راننده: $it ${service.optString("driverLastName")}") }
                service.optString("pickup_address").takeIf(String::isNotBlank)?.let { Text("نشانی سوارشدن: $it") }
            }
        }
    }
}
