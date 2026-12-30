<?php
declare(strict_types=1);

namespace ServiceYar\Auth;

use ServiceYar\Database\Connection;
use PDO;

final class AuthService
{
    private const DEFAULT_SESSION_LIFETIME = 604800;

    public function login(string $username, string $password, bool $includeAccessToken = false): array
    {
        // Usernames can be Iranian mobile numbers typed using Persian/Arabic digits.
        // Normalize the username only; passwords must remain byte-exact.
        $username = strtr(trim($username), [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
        ]);
        if ($username === '' || $password === '') {
            throw new AuthException(422, 'نام کاربری و رمز عبور الزامی است.', 'VALIDATION_ERROR');
        }

        $pdo = Connection::get();
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $rate = $pdo->prepare('SELECT COUNT(*) FROM auth_login_attempts WHERE username=:u AND ip_address=:ip AND succeeded=0 AND attempted_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)');
        $rate->execute(['u'=>$username,'ip'=>$ip]);
        if ((int)$rate->fetchColumn() >= 10) throw new AuthException(429, 'تعداد تلاش‌های ورود بیش از حد مجاز است. بعداً دوباره تلاش کنید.', 'LOGIN_RATE_LIMITED');
        $stmt = $pdo->prepare('SELECT id, uuid, username, password_hash, first_name, last_name, is_active FROM users WHERE username = :username LIMIT 1');
        $stmt->execute(['username' => $username]);
        $user = $stmt->fetch();

        if (!$user) {
            $pdo->prepare('INSERT INTO auth_login_attempts(username,ip_address,succeeded) VALUES(:u,:ip,0)')->execute(['u'=>$username,'ip'=>$ip]);
            $this->audit(null, 'auth.login_failed', null, null);
            throw new AuthException(401, 'نام کاربری واردشده در سامانه ثبت نشده است.', 'INVALID_USERNAME');
        }
        if (!(bool)$user['is_active'] || !password_verify($password, $user['password_hash'])) {
            $pdo->prepare('INSERT INTO auth_login_attempts(username,ip_address,succeeded) VALUES(:u,:ip,0)')->execute(['u'=>$username,'ip'=>$ip]);
            $this->audit(null, 'auth.login_failed', null, null);
            throw new AuthException(401, 'رمز عبور واردشده صحیح نیست یا حساب کاربری غیرفعال است.', 'INVALID_PASSWORD');
        }

        \ServiceYar\Monitoring\AuditContext::actor((int)$user['id']);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')->execute(['hash' => $hash, 'id' => $user['id']]);
        }

        $pdo->prepare('INSERT INTO auth_login_attempts(username,ip_address,succeeded) VALUES(:u,:ip,1)')->execute(['u'=>$username,'ip'=>$ip]);
        $pdo->prepare('DELETE FROM auth_login_attempts WHERE attempted_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)')->execute();

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $csrf = bin2hex(random_bytes(32));
        $lifetime=max(300,(int)config('SESSION_LIFETIME',self::DEFAULT_SESSION_LIFETIME));
        $expires = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+' . $lifetime . ' seconds')->format('Y-m-d H:i:s');

        $pdo->prepare('INSERT INTO user_sessions (user_id, token_hash, csrf_token, ip_address, user_agent, expires_at) VALUES (:uid,:token,:csrf,:ip,:ua,:expires)')
            ->execute([
                'uid'=>$user['id'], 'token'=>$tokenHash, 'csrf'=>$csrf,
                'ip'=>substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                'ua'=>substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
                'expires'=>$expires
            ]);

        $pdo->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id')->execute(['id'=>$user['id']]);
        $this->audit((int)$user['id'], 'auth.login', 'user', (string)$user['id']);

        setcookie('serviceyar_session', $rawToken, ['expires'=>strtotime($expires), 'path'=>'/', 'secure'=>config('APP_SECURE_COOKIE','0') === '1', 'httponly'=>true, 'samesite'=>'Lax']);
        $result=['csrfToken'=>$csrf, 'expiresAt'=>$expires, 'user'=>$this->publicUser((int)$user['id'])];
        // Native clients cannot read the HttpOnly browser cookie. Return the
        // same opaque session token only from the dedicated mobile login route.
        if($includeAccessToken)$result['accessToken']=$rawToken;
        return $result;
    }

    /** Session issuance only after a trusted, server-verified one-time Bale challenge. */
    public function loginTrustedUser(int $userId): array
    {
        $pdo=Connection::get();
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1');
        $q->execute([$userId]);
        if(!$q->fetchColumn())throw new AuthException(401,'حساب کاربری فعال نیست.','UNAUTHENTICATED');
        \ServiceYar\Monitoring\AuditContext::actor($userId);
        $rawToken=bin2hex(random_bytes(32));
        $csrf=bin2hex(random_bytes(32));
        $lifetime=max(300,(int)config('SESSION_LIFETIME',self::DEFAULT_SESSION_LIFETIME));
        $expires=(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->modify('+'.$lifetime.' seconds')->format('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO user_sessions (user_id,token_hash,csrf_token,ip_address,user_agent,expires_at) VALUES (?,?,?,?,?,?)')
            ->execute([$userId,hash('sha256',$rawToken),$csrf,substr((string)($_SERVER['REMOTE_ADDR']??''),0,45),substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500),$expires]);
        $pdo->prepare('UPDATE users SET last_login_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$userId]);
        $this->audit($userId,'auth.bale_login','user',(string)$userId);
        setcookie('serviceyar_session',$rawToken,['expires'=>strtotime($expires),'path'=>'/','secure'=>config('APP_SECURE_COOKIE','0')==='1','httponly'=>true,'samesite'=>'Lax']);
        return ['csrfToken'=>$csrf,'expiresAt'=>$expires,'user'=>$this->publicUser($userId)];
    }

    public function current(): array
    {
        $raw = $this->sessionToken();
        if ($raw === null) {
            throw new AuthException(401, 'نشست معتبر نیست.', 'UNAUTHENTICATED');
        }

        $hash = hash('sha256', $raw);
        $stmt = Connection::get()->prepare(
            'SELECT s.user_id, s.csrf_token, s.expires_at, u.uuid, u.username, u.first_name, u.last_name, u.is_active
             FROM user_sessions s JOIN users u ON u.id=s.user_id
             WHERE s.token_hash=:token AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->execute(['token'=>$hash]);
        $row=$stmt->fetch();

        if (!$row || !(bool)$row['is_active']) {
            if(\ServiceYar\Auth\AdminImpersonation::restoreAfterInvalidTarget($hash))
                return $this->current();
            throw new AuthException(401, 'نشست منقضی یا لغو شده است.', 'UNAUTHENTICATED');
        }

        Connection::get()->prepare('UPDATE user_sessions SET last_seen_at=CURRENT_TIMESTAMP WHERE token_hash=:token')->execute(['token'=>$hash]);

        $impersonation=\ServiceYar\Auth\AdminImpersonation::context($hash);
        \ServiceYar\Monitoring\AuditContext::actor((int)$row['user_id'],isset($impersonation['adminUserId'])?(int)$impersonation['adminUserId']:null);
        return [
            'id'=>(int)$row['user_id'], 'uuid'=>$row['uuid'], 'username'=>$row['username'],
            'firstName'=>$row['first_name'], 'lastName'=>$row['last_name'], 'csrfToken'=>$row['csrf_token'],
            'impersonation'=>$impersonation
        ];
    }

    public function logout(): void
    {
        $raw=$this->sessionToken();
        if ($raw===null) return;
        $hash=hash('sha256',$raw);
        $pdo=Connection::get();
        $stmt=$pdo->prepare('SELECT user_id FROM user_sessions WHERE token_hash=:token AND revoked_at IS NULL LIMIT 1');
        $stmt->execute(['token'=>$hash]);
        $uid=$stmt->fetchColumn();
        if($uid)\ServiceYar\Monitoring\AuditContext::actor((int)$uid);
        $pdo->prepare('UPDATE user_sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash=:token')->execute(['token'=>$hash]);
        if ($uid) $this->audit((int)$uid,'auth.logout',null,null);
        setcookie('serviceyar_session','',['expires'=>1,'path'=>'/','secure'=>config('APP_SECURE_COOKIE','0') === '1','httponly'=>true,'samesite'=>'Lax']);
        setcookie('serviceyar_admin_session','',['expires'=>1,'path'=>'/api/v1/admin/impersonation','secure'=>config('APP_SECURE_COOKIE','0') === '1','httponly'=>true,'samesite'=>'Strict']);
    }

    public function requireCsrf(array $session): void
    {
        $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method,['GET','HEAD','OPTIONS'],true)) return;
        $provided=(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($provided==='' || !hash_equals((string)$session['csrfToken'],$provided)) {
            throw new AuthException(419, 'توکن امنیتی درخواست معتبر نیست.', 'CSRF_MISMATCH');
        }
    }

    private function sessionToken(): ?string
    {
        $cookie=$_COOKIE['serviceyar_session'] ?? null;
        if (is_string($cookie) && preg_match('/^[A-Fa-f0-9]{64}$/',$cookie)) return $cookie;
        $header=(string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', $header, $m)) return $m[1];
        return null;
    }

    private function publicUser(int $id): array
    {
        $pdo=Connection::get();
        $s=$pdo->prepare('SELECT id, uuid, username, first_name, last_name, is_active FROM users WHERE id=:id');
        $s->execute(['id'=>$id]);
        $u=$s->fetch();
        if (!$u) throw new AuthException(500,'کاربر نشست پیدا نشد.','AUTH_STATE_ERROR');
        return ['id'=>(int)$u['id'],'uuid'=>$u['uuid'],'username'=>$u['username'],'firstName'=>$u['first_name'],'lastName'=>$u['last_name'],'isActive'=>(bool)$u['is_active']];
    }

    private function audit(?int $userId,string $action,?string $entityType,?string $entityId): void
    {
        try {
            Connection::get()->prepare('INSERT INTO audit_logs (uuid,user_id,action,entity_type,entity_id,ip_address,user_agent) VALUES (:uuid,:uid,:action,:type,:eid,:ip,:ua)')
                ->execute(['uuid'=>$this->uuid(),'uid'=>$userId,'action'=>$action,'type'=>$entityType,'eid'=>$entityId,'ip'=>substr((string)($_SERVER['REMOTE_ADDR']??''),0,45),'ua'=>substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);
        } catch (\Throwable) {}
    }

    private function uuid(): string
    {
        $d=random_bytes(16); $d[6]=chr((ord($d[6])&0x0f)|0x40); $d[8]=chr((ord($d[8])&0x3f)|0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($d),4));
    }
}
