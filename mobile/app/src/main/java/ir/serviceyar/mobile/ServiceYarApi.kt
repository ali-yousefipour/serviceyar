package ir.serviceyar.mobile

import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.io.IOException
import java.util.concurrent.TimeUnit

data class PortalIdentity(val type: String, val agencyId: Int, val partyId: Int, val agencyName: String)
data class MobileSession(val token: String, val csrf: String, val roles: List<String>)

class ServiceYarApi {
    private val client = OkHttpClient.Builder()
        .connectTimeout(12, TimeUnit.SECONDS).readTimeout(20, TimeUnit.SECONDS)
        .callTimeout(25, TimeUnit.SECONDS).build()
    private val jsonType = "application/json; charset=utf-8".toMediaType()
    private val base = BuildConfig.API_BASE_URL.trimEnd('/')

    fun login(username: String, password: String): MobileSession {
        val body = JSONObject().put("username", username).put("password", password)
        val data = call("POST", "/api/v1/mobile/auth/login", null, body).getJSONObject("data")
        return MobileSession(data.getString("accessToken"), data.getString("csrfToken"),
            data.getJSONArray("portalRoles").strings())
    }

    fun memberships(token: String): List<PortalIdentity> = call("GET", "/api/v1/portal/memberships", token)
        .getJSONArray("data").objects().mapNotNull { item ->
            val type = item.optString("portalType")
            val agency = item.optInt("agencyId", 0); val party = item.optInt("partyId", 0)
            if (type !in listOf("parent", "driver") || agency < 1 || party < 1) null
            else PortalIdentity(type, agency, party, item.optString("agencyName"))
        }

    fun dashboard(token: String, identity: PortalIdentity): JSONObject = call("GET",
        "/api/v1/portal/${identity.type}/${identity.agencyId}/${identity.partyId}", token)
        .getJSONObject("data")

    fun driverServices(token: String): List<JSONObject> = call("GET", "/api/v1/mobile/driver/services", token)
        .getJSONArray("data").objects()

    fun driverPickupLocation(token: String, serviceId: Int, studentId: Int): JSONObject = call("GET",
        "/api/v1/mobile/driver/services/$serviceId/students/$studentId/pickup-location", token).getJSONObject("data")

    fun startService(token: String, csrf: String, serviceId: Int): JSONObject = call("POST",
        "/api/v1/mobile/driver/services/$serviceId/start", token, JSONObject(), csrf).getJSONObject("data")

    fun stopService(token: String, csrf: String, serviceId: Int): JSONObject = call("POST",
        "/api/v1/mobile/driver/services/$serviceId/stop", token, JSONObject(), csrf).getJSONObject("data")

    fun recordLocation(token: String, csrf: String, serviceId: Int, latitude: Double, longitude: Double, accuracy: Float) {
        call("POST", "/api/v1/mobile/driver/services/$serviceId/location", token,
            JSONObject().put("latitude", latitude).put("longitude", longitude).put("accuracy", accuracy.toDouble()), csrf)
    }

    fun parentLocation(token: String, identity: PortalIdentity): JSONObject = call("GET",
        "/api/v1/mobile/parent/${identity.agencyId}/students/${identity.partyId}/pickup-location", token).getJSONObject("data")

    fun savePickupLocation(token: String, csrf: String, identity: PortalIdentity, latitude: Double, longitude: Double) {
        call("PUT", "/api/v1/mobile/parent/${identity.agencyId}/students/${identity.partyId}/pickup-location", token,
            JSONObject().put("latitude", latitude).put("longitude", longitude).put("consent", true), csrf)
    }

    fun savePickupConsent(token: String, csrf: String, identity: PortalIdentity) {
        call("PUT", "/api/v1/mobile/parent/${identity.agencyId}/students/${identity.partyId}/pickup-location", token,
            JSONObject().put("consent", true), csrf)
    }

    fun revokePickupConsent(token: String, csrf: String, identity: PortalIdentity) {
        call("DELETE", "/api/v1/mobile/parent/${identity.agencyId}/students/${identity.partyId}/pickup-location", token,
            JSONObject(), csrf)
    }

    fun registerDevice(token: String, csrf: String, identity: PortalIdentity, fcmToken: String) {
        call("POST", "/api/v1/mobile/parent/${identity.agencyId}/students/${identity.partyId}/device-token", token,
            JSONObject().put("fcmToken", fcmToken), csrf)
    }

    fun logout(token: String, csrf: String) {
        call("POST", "/api/v1/auth/logout", token, JSONObject(), csrf)
    }

    private fun call(method: String, path: String, token: String?, payload: JSONObject? = null, csrf: String? = null): JSONObject {
        val builder = Request.Builder().url(base + path).header("Accept", "application/json")
        token?.let { builder.header("Authorization", "Bearer $it") }
        csrf?.let { builder.header("X-CSRF-Token", it) }
        when(method) {
            "POST" -> builder.post((payload ?: JSONObject()).toString().toRequestBody(jsonType))
            "PUT" -> builder.put((payload ?: JSONObject()).toString().toRequestBody(jsonType))
            else -> builder.get()
        }
        client.newCall(builder.build()).execute().use { response ->
            val text = response.body?.string().orEmpty()
            if (!response.isSuccessful) {
                val message = runCatching { JSONObject(text).getJSONObject("error").optString("message") }.getOrNull()
                throw IOException(message?.takeIf(String::isNotBlank) ?: "ارتباط با سرویس‌یار ناموفق بود (${response.code}).")
            }
            return JSONObject(text)
        }
    }

    private fun JSONArray.strings(): List<String> = (0 until length()).mapNotNull { optString(it).takeIf(String::isNotBlank) }
    private fun JSONArray.objects(): List<JSONObject> = (0 until length()).mapNotNull { optJSONObject(it) }
}
