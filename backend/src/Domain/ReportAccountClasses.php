<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/** Explicit chart-of-accounts classification, not inferred from names/codes. */
final class ReportAccountClasses
{
    public const TYPES=['asset','cash_asset','liability','equity','income','expense'];
    private const KEY='report_account_classes';

    public static function get(int $uid,int $aid):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'finance.view');
        $p=Connection::get();
        $q=$p->prepare('SELECT setting_value FROM agency_settings WHERE agency_id=? AND setting_key=? AND is_secret=0');
        $q->execute([$aid,self::KEY]);$raw=json_decode((string)$q->fetchColumn(),true);
        $q=$p->prepare('SELECT id,code,title,is_active FROM accounting_accounts WHERE agency_id=? ORDER BY code,id');
        $q->execute([$aid]);$rows=$q->fetchAll(\PDO::FETCH_ASSOC);
        foreach($rows as &$row){
            $type=$raw[(string)$row['id']]??null;
            $row['classification']=in_array($type,self::TYPES,true)?$type:null;
        }
        unset($row);
        return $rows;
    }

    public static function save(int $uid,int $aid,array $body):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'finance.manage');
        $classes=$body['classes']??null;
        if(!is_array($classes)||count($classes)>20000)
            throw new AuthException(422,'طبقه‌بندی حساب‌ها معتبر نیست.','INVALID_ACCOUNT_CLASS');
        return OperationsService::transaction(function($p)use($uid,$aid,$classes){
            $q=$p->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');$q->execute([$aid]);$q->fetchColumn();
            $q=$p->prepare('SELECT id FROM accounting_accounts WHERE agency_id=?');$q->execute([$aid]);
            $allowed=array_fill_keys($q->fetchAll(\PDO::FETCH_COLUMN),true);$normalized=[];
            foreach($classes as $id=>$type){
                if(!ctype_digit((string)$id)||!isset($allowed[$id])||!in_array($type,self::TYPES,true))
                    throw new AuthException(422,'حساب یا طبقه‌بندی متعلق به شرکت نیست.','INVALID_ACCOUNT_CLASS');
                $normalized[(int)$id]=$type;
            }
            ksort($normalized);
            $p->prepare('INSERT INTO agency_settings(agency_id,setting_key,setting_value,is_secret) VALUES(?,?,?,0) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=0')
                ->execute([$aid,self::KEY,json_encode((object)$normalized,JSON_THROW_ON_ERROR)]);
            ReportingEvidence::recordClasses($p,$uid,$aid,$normalized);
            OperationsService::audit($uid,$aid,'classify_reporting_accounts','agency_settings',$aid);
            return self::get($uid,$aid);
        });
    }
}
