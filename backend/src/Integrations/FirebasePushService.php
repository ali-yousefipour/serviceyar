<?php
declare(strict_types=1);
namespace ServiceYar\Integrations;

/** Firebase HTTP v1 sender. Credentials are read only from a server-side file path. */
final class FirebasePushService {
    private static ?array $credential=null;
    private static bool $credentialsLoaded=false;
    private static ?string $oauthToken=null;
    private static int $oauthExpires=0;

    public static function configured(): bool { return self::credentials()!==null; }
    public static function nearby(string $token,int $distanceMeters,int $serviceId): bool {
        $credential=self::credentials();if(!$credential||!function_exists('curl_init'))return false;
        $access=self::accessToken($credential);if(!$access)return false;
        $url='https://fcm.googleapis.com/v1/projects/'.rawurlencode((string)$credential['project_id']).'/messages:send';
        $message=['message'=>['token'=>$token,'notification'=>[
            'title'=>'سرویس‌یار · خودروی سرویس نزدیک است',
            'body'=>'خودرو وارد محدودهٔ ۵۰۰ متری محل سوارشدن شد.'
        ],'data'=>['event'=>'service_nearby','serviceId'=>(string)$serviceId,'distanceMeters'=>(string)$distanceMeters],
            'android'=>['priority'=>'high','notification'=>['channel_id'=>'serviceyar_parent_nearby']]]];
        $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>8,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$access,'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($message,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        return is_string($body)&&$status>=200&&$status<300;
    }
    private static function credentials(): ?array {
        if(self::$credentialsLoaded)return self::$credential;
        self::$credentialsLoaded=true;
        $path=(string)config('FCM_SERVICE_ACCOUNT_FILE','');
        if($path===''||!is_file($path)||!is_readable($path))return null;
        $decoded=json_decode((string)file_get_contents($path),true);
        if(!is_array($decoded)||!filter_var($decoded['client_email']??null,FILTER_VALIDATE_EMAIL)
            ||!is_string($decoded['private_key']??null)||!str_contains($decoded['private_key'],'BEGIN PRIVATE KEY')
            ||!preg_match('/^[a-z0-9-]{3,100}$/D',(string)($decoded['project_id']??'')))return null;
        return self::$credential=$decoded;
    }
    private static function accessToken(array $credential): ?string {
        if(self::$oauthToken&&self::$oauthExpires>time()+60)return self::$oauthToken;
        $now=time();$header=self::base64Url(json_encode(['alg'=>'RS256','typ'=>'JWT'],JSON_THROW_ON_ERROR));
        $claims=self::base64Url(json_encode(['iss'=>$credential['client_email'],'scope'=>'https://www.googleapis.com/auth/firebase.messaging',
            'aud'=>$credential['token_uri']??'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now+3600],JSON_THROW_ON_ERROR));
        $unsigned=$header.'.'.$claims;$signature='';
        if(!openssl_sign($unsigned,$signature,(string)$credential['private_key'],OPENSSL_ALGO_SHA256))return null;
        $ch=curl_init((string)($credential['token_uri']??'https://oauth2.googleapis.com/token'));
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_POSTFIELDS=>http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$unsigned.'.'.self::base64Url($signature)])]);
        $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if(!is_string($body)||$status<200||$status>=300)return null;
        $data=json_decode($body,true);if(!is_array($data)||!is_string($data['access_token']??null))return null;
        self::$oauthToken=$data['access_token'];self::$oauthExpires=$now+(int)($data['expires_in']??3600);return self::$oauthToken;
    }
    private static function base64Url(string $value): string { return rtrim(strtr(base64_encode($value),'+/','-_'),'='); }
}
