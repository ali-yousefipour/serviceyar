<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Rebind an explicitly reconfirmed decision; never infer a replacement gross. */
final class PayrollAuthorizationReview
{
    public static function differences(?array $row,array $old):array
    {
        $changes=[];$expected=[];
        foreach($old['members'] as $member)$expected[$member['serviceId'].':'.$member['studentId']]=$member;
        if($row===null)return [['field'=>'driverMissing','before'=>true,'after'=>false]];
        if((string)$old['reference_share']!==(string)$row['earned'])$changes[]=['field'=>'referenceShare','before'=>$old['reference_share'],'after'=>$row['earned']];
        foreach($row['service_details'] as $service)foreach($service['members']??[] as $member){
            $key=$service['serviceId'].':'.$member['id'];$saved=$expected[$key]??null;
            $identity=['serviceId'=>(int)$service['serviceId'],'serviceName'=>$service['title']??'',
                'studentId'=>(int)$member['id'],'studentName'=>$member['name']??''];
            if(!$saved){$changes[]=$identity+['field'=>'memberAdded','before'=>false,'after'=>true];continue;}
            foreach(['earnedGross'=>'referenceEarned','activeDays'=>'activeDays','serviceDays'=>'serviceDays','periodDiscount'=>'periodDiscount','feeSource'=>'feeSource'] as $actual=>$field){
                if(!array_key_exists($actual,$member)||(string)($saved[$field]??'')!==(string)$member[$actual])
                    $changes[]=$identity+['field'=>$field,'before'=>$saved[$field]??null,'after'=>$member[$actual]??null];
            }
            unset($expected[$key]);
        }
        foreach($expected as $member)$changes[]=['serviceId'=>(int)$member['serviceId'],'studentId'=>(int)$member['studentId'],
            'field'=>'memberRemoved','before'=>true,'after'=>false];
        return $changes;
    }

    /** Read-only diagnosis: no guessed evidence and no preview-token insertion. */
    public static function diagnose(int $uid,int $aid,array $request):array
    {
        Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'finance.view');
        $from=$request['from']??null;$to=$request['to']??null;
        if(!is_string($from)||!is_string($to)||!OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to)
            throw new AuthException(422,'دوره معتبر الزامی است.','INVALID_AUTHORIZATION_REVIEW');
        $report=OperationsService::authorizedBasisReviewRows($uid,$aid,$from,$to);$rows=[];
        foreach($report['items'] as $row)$rows[(int)$row['id']]=$row;
        $approved=PayrollAuthorizedBasis::load(Connection::get(),$aid,$from,$to);$drivers=[];
        foreach($approved as $id=>$decision){
            $row=$rows[$id]??null;
            if(!PayrollAuthorizedBasis::staleConflicts($row?[$row]:[],[$id=>$decision]))continue;
            $changes=self::differences($row,$decision);$blocked=null;
            try{if(!$row)throw new AuthException(409,'راننده در دوره فعلی یافت نشد.','AUTHORIZATION_DRIVER_MISSING');self::proposal($row,$decision);}
            catch(AuthException $e){$blocked=$e->getMessage();}
            $drivers[]=['driverId'=>(int)$id,'driverName'=>trim(($row['first_name']??'').' '.($row['last_name']??'')),
                'changes'=>$changes,'canReconfirm'=>$blocked===null,'blockReason'=>$blocked,
                'basisReference'=>$decision['evidence_reference'],
                'remediationKind'=>$blocked===null?'documented_gross_reconfirmation':'historical_reconstruction_required',
                'requiresIndependentEvidence'=>true];
        }
        return ['from'=>$from,'to'=>$to,'drivers'=>$drivers,'readOnly'=>true];
    }

    public static function proposal(array $row,array $old):array
    {
        $members=[];$changes=[];$expected=[];
        if((string)$old['reference_share']!==(string)$row['earned'])$changes[]=[
            'serviceId'=>null,'studentId'=>null,'field'=>'referenceShare','before'=>$old['reference_share'],'after'=>$row['earned']];
        foreach($old['members'] as $member){
            $key=$member['serviceId'].':'.$member['studentId'];
            if(isset($expected[$key]))throw new AuthException(409,'مبنای مصوب تکراری است.','INVALID_AUTHORIZATION_MEMBERS');
            $expected[$key]=$member;
        }
        foreach($row['service_details'] as $service){
            if(count($service['members']??[])!==(int)$service['studentCount'])
                throw new AuthException(409,'شواهد اعضای دوره ناقص است.','INCOMPLETE_AUTHORIZATION_MEMBERS');
            foreach($service['members'] as $member){
                $key=$service['serviceId'].':'.$member['id'];$saved=$expected[$key]??null;
                if(!$saved)throw new AuthException(409,'اعضای دوره تغییر کرده‌اند؛ مبلغ مصوب برای عضو جدید موجود نیست. اصلاح خودکار مجاز نیست.','AUTHORIZATION_MEMBERS_CHANGED');
                $next=$saved;
                foreach(['earnedGross'=>'referenceEarned','activeDays'=>'activeDays','serviceDays'=>'serviceDays','periodDiscount'=>'periodDiscount','feeSource'=>'feeSource'] as $actual=>$field){
                    if(!array_key_exists($actual,$member))throw new AuthException(409,'شواهد دوره ناقص است.','INCOMPLETE_AUTHORIZATION_MEMBERS');
                    // A change in entitlement or deduction policy is not a tariff
                    // reference refresh. Never clear it by retaining the old gross.
                    if(in_array($field,['activeDays','serviceDays','periodDiscount','feeSource'],true)
                        &&(string)($saved[$field]??'')!==(string)$member[$actual])
                        throw new AuthException(409,'روزهای خدمت، تخفیف یا منبع کسورات تغییر کرده است؛ بازسازی تاریخی با مبلغ و سیاست مستند لازم است. تأیید مجدد با حفظ مبلغ قبلی مجاز نیست.','AUTHORIZATION_ENTITLEMENT_CHANGED');
                    $next[$field]=$member[$actual];
                    if((string)($saved[$field]??'')!==(string)$next[$field])$changes[]=[
                        'serviceId'=>(int)$service['serviceId'],'studentId'=>(int)$member['id'],
                        'field'=>$field,'before'=>$saved[$field]??null,'after'=>$next[$field]];
                }
                $members[]=$next;unset($expected[$key]);
            }
        }
        if($expected)throw new AuthException(409,'عضوی از مبنای مصوب در دوره فعلی وجود ندارد؛ تخصیص تاریخی باید مستند شود.','AUTHORIZATION_MEMBERS_CHANGED');
        $decision=['reference_share'=>$row['earned'],'members'=>$members,'evidence_reference'=>$old['evidence_reference']];
        $result=PayrollAuthorizedBasis::apply([$row],[(int)$row['id']=>$decision])[0];
        return ['decision'=>$decision,'changes'=>$changes,'grossRials'=>$result['gross_earned'],
            'deductionsRials'=>$result['total_deductions'],'netRials'=>$result['net_earned'],
            'paidRials'=>$result['paid'],'balanceRials'=>$result['balance'],'verified'=>true];
    }

    private static function build(int $uid,int $aid,array $request):array
    {
        Authorization::requireAgencyAccess($uid,$aid);
        Authorization::requirePermission($uid,'finance.manage');
        $driver=filter_var($request['driverId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $from=$request['from']??null;$to=$request['to']??null;$reason=$request['startReason']??null;
        if(!$driver||!is_string($from)||!is_string($to)||!OperationsService::validDate($from)||
            !OperationsService::validDate($to)||$from>$to||!is_string($reason)||trim($reason)===''||mb_strlen($reason)>250)
            throw new AuthException(422,'دوره، راننده و مستند تأیید مجدد (حداکثر ۲۵۰ نویسه) الزامی است.','INVALID_AUTHORIZATION_REVIEW');
        $old=PayrollAuthorizedBasis::load(Connection::get(),$aid,$from,$to)[$driver]??null;
        if(!$old)throw new AuthException(409,'مبنای مصوب دوره پیدا نشد.','STALE_AUTHORIZATION_REVIEW');
        $report=OperationsService::authorizedBasisReviewRows($uid,$aid,$from,$to);
        $row=null;foreach($report['items'] as $item)if((int)$item['id']===$driver)$row=$item;
        if(!$row||!PayrollAuthorizedBasis::staleConflicts([$row],[$driver=>$old]))
            throw new AuthException(409,'مغایرت دیگر فعال نیست یا راننده در دوره یافت نشد.','STALE_AUTHORIZATION_REVIEW');
        $plan=self::proposal($row,$old);
        $plan['decision']['evidence_reference']=trim($reason);
        $hash=hash('sha256',json_encode([$uid,$aid,$driver,$from,$to,$old,$row,$plan],JSON_THROW_ON_ERROR));
        return $plan+['before'=>$old,'driverId'=>$driver,'from'=>$from,'to'=>$to,'evidenceHash'=>$hash,
            'explanation'=>'ناخالص مصوب هر دانش‌آموز حفظ می‌شود. فقط ارتباط مبنای مصوب با شواهد جدید همین دوره، پس از تأیید مستند شما، تجدید می‌شود. تغییر نرخ امروز اثبات تغییر حقوق تاریخی نیست. اسناد صادرشده و پرداخت‌ها بازنویسی نمی‌شوند.'];
    }

    public static function preview(int $uid,int $aid,array $request):array
    {
        $plan=self::build($uid,$aid,$request);$token=bin2hex(random_bytes(32));
        Connection::get()->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$aid,$uid,$plan['evidenceHash']]);
        unset($plan['before'],$plan['decision']);
        return $plan+['previewVersion'=>$token];
    }

    public static function apply(int $uid,int $aid,array $request):array
    {
        if(($request['confirmed']??false)!==true||!is_string($request['previewVersion']??null)||!preg_match('/^[a-f0-9]{64}$/D',$request['previewVersion']))
            throw new AuthException(422,'پیش‌نمایش و تأیید صریح ضروری است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($uid,$aid,$request):array{
            Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'finance.manage');
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            $lock=$pdo->prepare('SELECT driver_id FROM payroll_authorized_gross WHERE agency_id=? FOR UPDATE');
            $lock->execute([$aid]);$lock->fetchAll(PDO::FETCH_COLUMN);
            $plan=self::build($uid,$aid,$request);$hash=hash('sha256',$request['previewVersion']);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE');
            $q->execute([$hash,$aid,$uid]);$saved=$q->fetchColumn();
            if(!is_string($saved)||!hash_equals($saved,$plan['evidenceHash']))
                throw new AuthException(409,'شواهد تغییر کرده یا پیش‌نمایش منقضی شده است؛ دوباره بررسی کنید.','STALE_AUTHORIZATION_REVIEW');
            FinancialDependencyReview::recordApproval($pdo,$uid,$aid,'payroll_authorized_gross',$plan['driverId'],[
                'reason'=>trim($request['startReason']),'affectedRecords'=>1,'changes'=>[
                    'periodFrom'=>$plan['from'],'periodTo'=>$plan['to'],'before'=>$plan['before'],'after'=>$plan['decision'],'differences'=>$plan['changes']]]);
            $pdo->prepare('UPDATE payroll_authorized_gross SET reference_share=?,members_json=?,evidence_reference=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
                ->execute([$plan['decision']['reference_share'],json_encode($plan['decision']['members'],JSON_THROW_ON_ERROR),$plan['decision']['evidence_reference'],$aid,$plan['from'],$plan['to'],$plan['driverId']]);
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
            return ['updated'=>true,'health'=>PayrollHealthCheck::report($uid,$aid,['from'=>$plan['from'],'to'=>$plan['to']])];
        });
    }
}
