<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;

/**
 * An atomic split/merge primitive for moving selected students from one
 * service to another. Each student retains its own immutable dated event,
 * contract, invoice and driver-payroll history. A batch has one replay key.
 */
final class SchoolServiceBatchTransfer
{
    private static function normalized(array $input,bool $commit):array
    {
        $service=filter_var($input['serviceId']??null,FILTER_VALIDATE_INT);
        $target=filter_var($input['targetServiceId']??null,FILTER_VALIDATE_INT);
        $students=$input['studentIds']??null;
        $date=$input['lastServiceDate']??null;
        $reason=$input['reason']??null;
        $cause=$input['cause']??'parent_request';
        if(!$service||!$target||$service===$target||!is_array($students)||
           !array_is_list($students)||count($students)<1||count($students)>100||
           !is_string($date)||!OperationsService::validDate($date)||
           !is_string($reason)||mb_strlen(trim($reason))<5||mb_strlen(trim($reason))>500||
           !in_array($cause,['parent_request','driver_resignation','vehicle_failure','other'],true))
            throw new AuthException(422,'سرویس مبدأ، مقصد، اعضای انتخابی، تاریخ واقعی و علت معتبر الزامی هستند.','SERVICE_BATCH_INVALID');
        $ids=[];
        foreach($students as $id){
            $val=filter_var($id,FILTER_VALIDATE_INT);
            if(!$val||$val<=0||isset($ids[$val]))
                throw new AuthException(422,'شناسه‌های دانش‌آموزان باید مثبت و بدون تکرار باشند.','SERVICE_BATCH_MEMBERS_INVALID');
            $ids[$val]=true;
        }
        $ids=array_keys($ids);sort($ids,SORT_NUMERIC);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        if($date>$today)
            throw new AuthException(422,'انتقال آینده باید زمان‌بندی شود؛ انتقال قطعی زودهنگام مجاز نیست.','SERVICE_BATCH_FUTURE_DATE');
        $key=$input['requestKey']??null;
        if($commit&&(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)))
            throw new AuthException(422,'شناسه یکتای انتقال گروهی الزامی است.','SERVICE_BATCH_KEY_REQUIRED');
        return ['serviceId'=>(int)$service,'targetServiceId'=>(int)$target,'studentIds'=>$ids,
            'lastServiceDate'=>$date,'reason'=>trim($reason),'cause'=>$cause,'requestKey'=>$key];
    }
    private static function memberRequest(array $batch,int $student,?string $key):array
    {
        return ['serviceId'=>$batch['serviceId'],'targetServiceId'=>$batch['targetServiceId'],
            'studentId'=>$student,'type'=>'transfer','from'=>$batch['lastServiceDate'],
            'reason'=>$batch['reason'],'cause'=>$batch['cause'],'requestKey'=>$key];
    }
    private static function scoped(int $user,int $agency,bool $write):PDO
    {
        Authorization::requireAgencyAccess($user,$agency);
        Authorization::requirePermission($user,'services.'.($write?'manage':'view'));
        if($write)Authorization::requirePermission($user,'finance.manage');
        return Connection::get();
    }
    public static function preview(int $user,int $agency,array $input):array
    {
        self::scoped($user,$agency,false);
        $batch=self::normalized($input,false);
        $rows=[];$cost=0;$gross=0;$grossComplete=true;
        foreach($batch['studentIds'] as $student){
            $data=SchoolServiceChangeCenter::preview($user,$agency,self::memberRequest($batch,$student,null));
            $rows[]=['studentId'=>$student,'previewFingerprint'=>$data['previewFingerprint'],
                'impact'=>$data['impact']];
            $cost+=(int)$data['impact']['parentMonthlyBasisIrr'];
            if($data['impact']['driverMonthlyBasisIrr']===null)$grossComplete=false;
            else $gross+=(int)$data['impact']['driverMonthlyBasisIrr'];
        }
        return ['type'=>'batch_transfer','serviceId'=>$batch['serviceId'],
            'targetServiceId'=>$batch['targetServiceId'],'lastServiceDate'=>$batch['lastServiceDate'],
            'memberCount'=>count($rows),'members'=>$rows,
            'totalMonthlyParentBasisIrr'=>$cost,'totalMonthlyDriverBasisIrr'=>$grossComplete?$gross:null,
            'contractChanged'=>false,'invoiceChanged'=>false,'requiresFinancialReconciliation'=>true,
            'description'=>'تمام جابه‌جایی‌ها فقط در یک تراکنش انجام می‌شوند؛ قرارداد و فاکتور قطعی مستقیماً تغییر نمی‌کنند.'];
    }
    public static function apply(int $user,int $agency,array $input):array
    {
        self::scoped($user,$agency,true);
        $batch=self::normalized($input,true);
        if(($input['confirmed']??false)!==true||!isset($input['members'])||
            !is_array($input['members'])||count($input['members'])!==count($batch['studentIds']))
            throw new AuthException(422,'تأیید آگاهانه و پیش‌نمایش تک‌تک دانش‌آموزان الزامی است.','SERVICE_BATCH_CONFIRMATION_REQUIRED');
        $fingerprints=[];
        foreach($input['members'] as $member){
            if(!is_array($member))throw new AuthException(422,'پیش‌نمایش نامعتبر است.','SERVICE_BATCH_PREVIEW_INVALID');
            $id=filter_var($member['studentId']??null,FILTER_VALIDATE_INT);
            $hash=$member['previewFingerprint']??null;
            if(!$id||!in_array($id,$batch['studentIds'],true)||isset($fingerprints[$id])||
               !is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))
                throw new AuthException(422,'اثر انگشت پیش‌نمایش اعضا نامعتبر است.','SERVICE_BATCH_PREVIEW_INVALID');
            $fingerprints[$id]=$hash;
        }
        if(count($fingerprints)!==count($batch['studentIds']))
            throw new AuthException(422,'پیش‌نمایش تمام اعضا لازم است.','SERVICE_BATCH_PREVIEW_INVALID');
        return OperationsService::transaction(static function(PDO $pdo)use($user,$agency,$batch,$fingerprints):array{
            // Same lock order as SchoolServiceChangeCenter::apply. All members
            // complete, or every earlier write is rolled back.
            $q=$pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE');
            $q->execute([$agency]);$q->fetchColumn();
            $events=[];$already=0;$summaryUpdated=[];$summaryNeedsReview=[];
            foreach($batch['studentIds'] as $student){
                $key=hash('sha256',$batch['requestKey'].'|school-service-batch|'.$student);
                $data=self::memberRequest($batch,$student,$key);
                $result=SchoolServiceChangeCenter::apply($user,$agency,$data+[
                    'previewFingerprint'=>$fingerprints[$student],'confirmed'=>true
                ]);
                $events[]=['studentId'=>$student,'eventId'=>(int)$result['id']];
                if(!empty($result['alreadyApplied']))$already++;
                foreach($result['serviceSummary']['updated']??[] as $id)$summaryUpdated[]=(int)$id;
                foreach($result['serviceSummary']['needsBasisReview']??[] as $id)$summaryNeedsReview[]=(int)$id;
            }
            if($already!==0&&$already!==count($batch['studentIds']))
                throw new AuthException(409,'بازاجرای ناقص انتقال گروهی شناسایی شد؛ بررسی حسابرسی لازم است.','SERVICE_BATCH_PARTIAL_REPLAY');
            OperationsService::audit($user,$agency,'school_service_batch_transfer','services',$batch['serviceId']);
            return ['moved'=>count($events),'alreadyApplied'=>$already===count($events),
                'events'=>$events,'serviceId'=>$batch['serviceId'],'targetServiceId'=>$batch['targetServiceId'],
                'serviceSummary'=>['updated'=>array_values(array_unique($summaryUpdated)),
                    'needsBasisReview'=>array_values(array_unique($summaryNeedsReview))]];
        });
    }
}
