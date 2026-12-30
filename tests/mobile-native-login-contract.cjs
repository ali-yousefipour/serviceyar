const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const auth = fs.readFileSync(path.join(root, 'backend/src/Auth/AuthService.php'), 'utf8');
const routes = fs.readFileSync(path.join(root, 'backend/public/index.php'), 'utf8');
const api = fs.readFileSync(path.join(root, 'mobile/app/src/main/java/ir/serviceyar/mobile/ServiceYarApi.kt'), 'utf8');
const vault = fs.readFileSync(path.join(root, 'mobile/app/src/main/java/ir/serviceyar/mobile/TokenVault.kt'), 'utf8');
const tracking = fs.readFileSync(path.join(root, 'backend/src/Domain/MobileTrackingService.php'), 'utf8');
const migration = fs.readFileSync(path.join(root, 'database/migrations/0210_mobile_tracking_foundation.sql'), 'utf8');
const push = fs.readFileSync(path.join(root, 'backend/src/Integrations/FirebasePushService.php'), 'utf8');
const queue = fs.readFileSync(path.join(root, 'backend/src/Domain/MobilePushQueue.php'), 'utf8');

if (!auth.includes('bool $includeAccessToken = false') || !auth.includes("$result['accessToken']=$rawToken"))
  throw new Error('Native login token remains opt-in at the AuthService boundary');
if (!routes.includes("$path==='/api/v1/mobile/auth/login'") || !routes.includes("'MOBILE_PORTAL_REQUIRED'"))
  throw new Error('Mobile login route must restrict sessions to portal roles');
if (!auth.includes('private function sessionToken(): ?string') || !auth.includes('HTTP_AUTHORIZATION') || !auth.includes('Bearer'))
  throw new Error('Existing server-side session validation must accept opaque Bearer sessions');
if (!api.includes('/api/v1/mobile/auth/login') || !api.includes('Authorization') || !api.includes('X-CSRF-Token'))
  throw new Error('Android client uses the dedicated login route and authenticated API requests');
if (!vault.includes('AndroidKeyStore') || !vault.includes('AES/GCM/NoPadding'))
  throw new Error('Native session material must be encrypted with an Android Keystore key');
if (!routes.includes('/api/v1/mobile/driver/services') || !routes.includes('/pickup-location'))
  throw new Error('Driver tracking and parent pickup-location APIs must be routed');
if (!tracking.includes('PortalService::requireDriverMembership') || !tracking.includes("PortalService::dashboard($uid,'parent'"))
  throw new Error('Tracking APIs must verify driver and parent membership on the server');
if (!tracking.includes("($body['consent']??null)!==true") || !migration.includes('mobile_parent_pickup_locations'))
  throw new Error('Pickup coordinates must require explicit parent consent and tenant scope');
if (!tracking.includes('function ensureSchema()') || !tracking.includes("database/migrations/0210_mobile_tracking_foundation.sql"))
  throw new Error('FTP-hosted releases need a bounded idempotent bootstrap for only the additive mobile schema');
if (!tracking.includes("$distance<=500") || !migration.includes('uq_mobile_live_service'))
  throw new Error('Nearby threshold and single active tracking session must be enforced');
if (!push.includes('FCM_SERVICE_ACCOUNT_FILE') || !push.includes('firebase.messaging') || !push.includes('CURLOPT_SSL_VERIFYPEER=>true'))
  throw new Error('Push delivery must use a server-side service account and verified TLS');
if (!migration.includes('mobile_parent_devices') || !migration.includes('mobile_nearby_events'))
  throw new Error('Push registrations and deduplicated nearby events must be tenant-scoped');
if (!migration.includes('mobile_push_queue') || !queue.includes('FOR UPDATE SKIP LOCKED') || !queue.includes('attempt>=5'))
  throw new Error('Push dispatch must use a bounded, retrying database outbox');
console.log('Native login, encrypted session, tenant-scoped tracking, consent, geofence and FCM contract: OK');

