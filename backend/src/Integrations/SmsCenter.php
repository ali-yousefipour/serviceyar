<?php
declare(strict_types=1);
namespace ServiceYar\Integrations;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\StudentDebtors;
use ServiceYar\Reports\ExcelLocalization;

final class SmsCenter
{
    public static function debtors(int $uid,int $aid,array $filter): array
    {
        Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'messages.manage');
        return StudentDebtors::report($uid,$aid,$filter);
    }

    public static function queueDebtors(int $uid,int $aid,array $input): array
    {
        Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'messages.manage');
        Authorization::requirePermission($uid,'finance.view');Authorization::requirePermission($uid,'students.view');
        if(NeginSms::agencyCredentials($aid)===null)throw new AuthException(409,'درگاه پیامک نگین برای شرکت جاری فعال و تنظیم نشده است.','SMS_NOT_CONFIGURED');
        $year=$input['academicYear']??null;$ids=$input['studentIds']??null;
        if(!is_string($year)||!is_array($ids)||count($ids)<1||count($ids)>500)
            throw new AuthException(422,'سال تحصیلی و یک تا ۵۰۰ دانش‌آموز بدهکار را انتخاب کنید.','VALIDATION_ERROR');
        $template=trim((string)($input['template']??'سلام {name}، مانده بدهی سرویس مدرسه شما برای سال تحصیلی {year} مبلغ {debt} ریال است. برای پیگیری با شرکت تماس بگیرید.'));
        if(strlen($template)>1000||$template==='')throw new AuthException(422,'قالب پیام معتبر نیست.','VALIDATION_ERROR');
        $report=StudentDebtors::report($uid,$aid,['academicYear'=>$year]);$wanted=[];
        foreach($ids as $id){if((!is_int($id)&&!is_string($id))||!ctype_digit((string)$id)||(int)$id<1)throw new AuthException(422,'شناسه دانش‌آموز معتبر نیست.','VALIDATION_ERROR');$wanted[(int)$id]=true;}
        $rows=[];foreach($report['items'] as $row){$id=(int)$row['id'];if(isset($wanted[$id])&&(float)($row['debt']??0)>0)$rows[$id]=$row;}
        if(count($rows)!==count($wanted))throw new AuthException(409,'برخی انتخاب‌ها بدهکار معتبر این شرکت و سال تحصیلی نیستند؛ فهرست را تازه‌سازی کنید.','DEBTOR_SELECTION_STALE');
        $pdo=Connection::get();$queued=0;$skipped=[];$pdo->beginTransaction();
        try{foreach($rows as $id=>$row){$mobile=self::mobile((string)($row['guardian_mobile']??''));if($mobile===''){$skipped[]=(int)$id;continue;}
            $body=strtr($template,['{name}'=>trim((string)($row['student']??'دانش‌آموز')),'{year}'=>$year,'{debt}'=>self::faNumber((string)$row['debt'])]);
            $pdo->prepare("INSERT INTO messages(agency_id,channel,recipient_type,recipient_id,recipient_mobile,subject,body,status) VALUES(?,'sms','student',?,?,?,?,'queued')")
                ->execute([$aid,$id,$mobile,'یادآوری بدهی سرویس',$body]);$queued++;}
            $pdo->commit();
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        return ['queued'=>$queued,'skippedNoMobile'=>count($skipped),'skippedStudentIds'=>$skipped,'delivery'=>'pending_provider'];
    }

    /** Queue a receipt notification inside the same transaction that creates its ledger entry. */
    public static function queueLedgerReceipt(PDO $pdo,int $aid,int $entryId): void
    {
        if(NeginSms::agencyCredentials($aid)===null)throw new AuthException(409,'برای ارسال رسید، ابتدا پیامک نگین شرکت را در مرکز پیامک فعال کنید.','SMS_NOT_CONFIGURED');
        $q=$pdo->prepare("SELECT le.party_type,le.party_id,le.direction,le.amount,le.entry_date,
          CASE le.party_type WHEN 'student' THEN st.mobile WHEN 'driver' THEN dr.mobile ELSE NULL END mobile,
          CASE le.party_type WHEN 'student' THEN CONCAT_WS(' ',st.first_name,st.last_name) WHEN 'driver' THEN CONCAT_WS(' ',dr.first_name,dr.last_name) ELSE 'کاربر' END party_name
          FROM ledger_entries le LEFT JOIN students st ON le.party_type='student' AND st.id=le.party_id AND st.agency_id=le.agency_id
          LEFT JOIN drivers dr ON le.party_type='driver' AND dr.id=le.party_id AND dr.agency_id=le.agency_id
          WHERE le.id=? AND le.agency_id=?");$q->execute([$entryId,$aid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new AuthException(500,'رکورد مالی برای اعلان رسید پیدا نشد.','RECEIPT_SMS_TARGET_MISSING');
        if(!in_array((string)$row['party_type'],['student','driver'],true))throw new AuthException(422,'ارسال رسید پیامکی فقط برای دانش‌آموز یا راننده پشتیبانی می‌شود.','RECEIPT_SMS_TARGET_UNSUPPORTED');
        $mobile=self::mobile((string)($row['mobile']??''));
        if($mobile==='')throw new AuthException(422,'برای این طرف حساب شماره همراه معتبر ثبت نشده است؛ اعلان پیامکی صف نشد.','RECEIPT_SMS_MOBILE_MISSING');
        $kind=$row['direction']==='receipt'?'دریافت':'پرداخت';
        $body='سلام '.trim((string)$row['party_name']).'، '.$kind.' مبلغ '.self::faNumber((string)$row['amount']).' ریال در سرویس‌یار ثبت شد. تاریخ: '.ExcelLocalization::jalali((string)$row['entry_date']).'.';
        $pdo->prepare("INSERT INTO messages(agency_id,channel,recipient_type,recipient_id,recipient_mobile,subject,body,status) VALUES(?,'sms',?,?,?, ?,?,'queued')")
            ->execute([$aid,$row['party_type'],$row['party_id'],$mobile,'رسید '.$kind,$body]);
    }

    private static function mobile(string $value): string
    {
        $value=strtr(trim($value),['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        if(str_starts_with($value,'+98'))$value='0'.substr($value,3);elseif(str_starts_with($value,'98')&&strlen($value)===12)$value='0'.substr($value,2);
        return preg_match('/^09\d{9}$/D',$value)?$value:'';
    }

    private static function faNumber(string $value): string
    { return strtr($value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
}
