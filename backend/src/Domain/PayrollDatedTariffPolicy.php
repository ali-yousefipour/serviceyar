<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;

/** Explicit, audited retirement of fixed estimates in favour of dated tariffs.
 * Original member approvals remain in their row, never deleted or rescaled.
 * Posted documents and payments are never modified by this policy. */
final class PayrollDatedTariffPolicy
{
    private const KEY='payroll_dated_tariff_policy_v1';

    private static function enabledFrom(PDO $pdo,int $agency):?string
    {
        $q=$pdo->prepare('SELECT setting_value FROM agency_settings WHERE agency_id=? AND setting_key=?');
        $q->execute([$agency,self::KEY]);$raw=$q->fetchColumn();
        if($raw===false)return null;
        $config=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($config)||!OperationsService::validDate($config['from']??''))
            throw new AuthException(409,'سیاست محاسبه تاریخ‌دار شرکت معتبر نیست.','INVALID_DATED_PAYROLL_POLICY');
        return $config['from'];
    }

    /** Pure comparison; the existing engine supplies exact dated settlement. */
    public static function proposals(array $rows,array $approved,array $reconfirmed=[]):array
    {
        $byId=[];foreach($rows as $row)$byId[(int)$row['id']]=$row;
        $plans=[];
        foreach($approved as $id=>$old){
            if(!empty($old['retired_to_dated_tariff']))continue;
            $row=$byId[(int)$id]??null;
            if(!PayrollAuthorizedBasis::staleConflicts($row?[$row]:[],[$id=>$old])&&!in_array((int)$id,$reconfirmed,true))continue;
            if(!$row)throw new AuthException(409,'سابقه راننده برای محاسبه بازه کامل نیست.','DATED_PAYROLL_DRIVER_MISSING');
            $before=0;
            foreach($old['members'] as $member)$before=\ServiceYar\Domain\Math\FractionOverflowGuard::add($before,(int)$member['gross']);
            $plans[]=['driverId'=>(int)$id,'driverName'=>trim(($row['first_name']??'').' '.($row['last_name']??'')),
                'beforeGrossRials'=>$before,'grossRials'=>$row['gross_earned'],'deductionsRials'=>$row['total_deductions'],
                'netRials'=>$row['net_earned'],'paidRials'=>$row['paid'],'balanceRials'=>$row['balance'],
                'deductionOrigin'=>$row['deduction_origin']??null,
                'previouslyReconfirmed'=>in_array((int)$id,$reconfirmed,true),
                'changes'=>PayrollAuthorizationReview::differences($row,$old),
                'before'=>$old,'after'=>$row];
        }
        return $plans;
    }

    private static function periodPlan(int $uid,int $aid,string $from,string $to):array
    {
        $pdo=Connection::get();
        $approved=PayrollAuthorizedBasis::load($pdo,$aid,$from,$to);
        if(!array_filter($approved,static fn($a)=>empty($a['retired_to_dated_tariff'])))return [];
        $report=OperationsService::authorizedBasisReviewRows($uid,$aid,$from,$to);
        // A prior gross-preserving reconfirmation can hide the original stale
        // reference without implementing the requested tariff calculation.
        // Include only documented reconfirmations of this exact tenant/period.
        $q=$pdo->prepare("SELECT DISTINCT entity_id FROM financial_dependency_change_audit
            WHERE agency_id=? AND entity_type='payroll_authorized_gross'
              AND JSON_UNQUOTE(JSON_EXTRACT(changes_snapshot,'$.periodFrom'))=?
              AND JSON_UNQUOTE(JSON_EXTRACT(changes_snapshot,'$.periodTo'))=?
              AND JSON_LENGTH(JSON_EXTRACT(changes_snapshot,'$.differences'))>0");
        $q->execute([$aid,$from,$to]);$reconfirmed=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $plans=self::proposals($report['items'],$approved,$reconfirmed);
        if($plans){
            $q=$pdo->prepare("SELECT id FROM payroll_documents WHERE agency_id=? AND status='approved' AND date_from<=? AND date_to>=? LIMIT 1");
            $q->execute([$aid,$to,$from]);
            if($q->fetchColumn())throw new AuthException(409,'سند قطعی هم‌پوشان وجود دارد؛ از مسیر تعدیل مستقل سند قطعی استفاده کنید.','DATED_PAYROLL_POSTED_ADJUSTMENT_REQUIRED');
        }
        return $plans;
    }

    private static function build(int $uid,int $aid,array $request):array
    {
        Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'finance.manage');
        $from=$request['from']??null;$to=$request['to']??null;$reason=$request['reason']??null;
        if(!is_string($from)||!is_string($to)||!OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to
            ||!is_string($reason)||trim($reason)===''||mb_strlen($reason)>500)
            throw new AuthException(422,'بازه و مستند تغییر مبنای محاسبه (حداکثر ۵۰۰ نویسه) الزامی است.','INVALID_DATED_PAYROLL_REQUEST');
        $plans=self::periodPlan($uid,$aid,$from,$to);
        $enabled=self::enabledFrom(Connection::get(),$aid);
        $plan=['from'=>$from,'to'=>$to,'reason'=>trim($reason),'drivers'=>$plans,
            'effectiveFrom'=>$enabled===null?$from:min($enabled,$from),
            'explanation'=>'مبنای ثابت قدیمی با تمام اعضا و مستندات آرشیو می‌شود. از نرخ مستقل راننده، تاریخ مؤثر نرخ/خودرو/راننده و بازه واقعی عضویت، روزشمار محاسبه می‌شود. کسورات مطابق منبع نرخ و تنظیمات شرکت فقط یک بار محاسبه می‌شوند؛ سهم تاکسیرانی که از قبل مستقل است دوباره مشمول کسورات نمی‌شود. ارقام جدید ممکن است با ناخالص و کسورات مبنای قدیمی متفاوت باشند. سند قطعی و پرداخت‌ها تغییر نمی‌کنند. پیش‌نویس صادرشده قبلی نیز خودسرانه بازنویسی نمی‌شود و پیش از تأیید، باید از مسیر بازسازی پیش‌نویس با نتیجه جدید تطبیق داده شود.'];
        return $plan+['evidenceHash'=>hash('sha256',json_encode([$uid,$aid,$enabled,$plan],JSON_THROW_ON_ERROR))];
    }

    public static function preview(int $uid,int $aid,array $request):array
    {
        $plan=self::build($uid,$aid,$request);$token=bin2hex(random_bytes(32));
        Connection::get()->prepare('INSERT INTO payroll_remediation_previews(token_hash,agency_id,user_id,evidence_hash,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')
            ->execute([hash('sha256',$token),$aid,$uid,$plan['evidenceHash']]);
        foreach($plan['drivers'] as &$driver)unset($driver['before'],$driver['after']);unset($driver);
        return $plan+['previewVersion'=>$token,'verified'=>true];
    }

    private static function retire(PDO $pdo,int $uid,int $aid,string $from,string $to,array $plans,string $reason):void
    {
        foreach($plans as $plan){
            $archive=['mode'=>'dated_tariff_v1','archivedDecision'=>$plan['before'],'transitionReason'=>$reason];
            FinancialDependencyReview::recordApproval($pdo,$uid,$aid,'payroll_dated_tariff',$plan['driverId'],[
                'reason'=>$reason,'affectedRecords'=>1,'changes'=>['from'=>$from,'to'=>$to,'before'=>$plan['before'],'datedCalculation'=>$plan['after']]]);
            $pdo->prepare('UPDATE payroll_authorized_gross SET members_json=? WHERE agency_id=? AND period_from=? AND period_to=? AND driver_id=?')
                ->execute([json_encode($archive,JSON_THROW_ON_ERROR),$aid,$from,$to,$plan['driverId']]);
        }
    }

    public static function apply(int $uid,int $aid,array $request):array
    {
        if(($request['confirmed']??false)!==true||!is_string($request['previewVersion']??null)||!preg_match('/^[a-f0-9]{64}$/D',$request['previewVersion']))
            throw new AuthException(422,'پیش‌نمایش و تأیید صریح الزامی است.','INVALID_REMEDIATION_CONFIRMATION');
        return OperationsService::transaction(static function(PDO $pdo)use($uid,$aid,$request):array{
            Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'finance.manage');
            $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
            $q=$pdo->prepare('SELECT driver_id FROM payroll_authorized_gross WHERE agency_id=? ORDER BY period_from,driver_id FOR UPDATE');$q->execute([$aid]);$q->fetchAll();
            $plan=self::build($uid,$aid,$request);
            $hash=hash('sha256',$request['previewVersion']);
            $q=$pdo->prepare('SELECT evidence_hash FROM payroll_remediation_previews WHERE token_hash=? AND agency_id=? AND user_id=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE');
            $q->execute([$hash,$aid,$uid]);$saved=$q->fetchColumn();
            if(!is_string($saved)||!hash_equals($saved,$plan['evidenceHash']))throw new AuthException(409,'پیش‌نمایش منقضی شده یا شواهد تغییر کرده است.','STALE_DATED_PAYROLL_PREVIEW');
            self::retire($pdo,$uid,$aid,$plan['from'],$plan['to'],$plan['drivers'],$plan['reason']);
            FinancialDependencyReview::recordApproval($pdo,$uid,$aid,'agency_settings',$aid,[
                'reason'=>$plan['reason'],'affectedRecords'=>count($plan['drivers']),
                'changes'=>['settingKey'=>self::KEY,'before'=>self::enabledFrom($pdo,$aid),'after'=>$plan['effectiveFrom']]]);
            $pdo->prepare('INSERT INTO agency_settings(agency_id,setting_key,setting_value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
                ->execute([$aid,self::KEY,json_encode(['from'=>$plan['effectiveFrom'],'reason'=>$plan['reason'],'approvedBy'=>$uid],JSON_THROW_ON_ERROR)]);
            $pdo->prepare('UPDATE payroll_remediation_previews SET consumed_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
            return ['updated'=>true,'transitionedDrivers'=>count($plan['drivers']),'health'=>PayrollHealthCheck::report($uid,$aid,['from'=>$plan['from'],'to'=>$plan['to']])];
        });
    }

    /** Called only after a real dated change, inside its original transaction. */
    public static function reconcile(PDO $pdo,int $uid,int $aid,?string $effectiveFrom=null):array
    {
        $from=self::enabledFrom($pdo,$aid);if($from===null)return [];
        if($effectiveFrom!==null&&!OperationsService::validDate($effectiveFrom))
            throw new AuthException(422,'تاریخ اثر بازبینی حقوق معتبر نیست.','INVALID_DATED_PAYROLL_POLICY');
        if(!$pdo->inTransaction())throw new \LogicException('Dated payroll reconciliation requires a transaction');
        $pdo->prepare('SELECT id FROM agencies WHERE id=? FOR UPDATE')->execute([$aid]);
        $lock=$pdo->prepare('SELECT driver_id FROM payroll_authorized_gross WHERE agency_id=? ORDER BY period_from,driver_id FOR UPDATE');
        $lock->execute([$aid]);$lock->fetchAll();
        // A dated change cannot affect payroll periods that ended before its
        // effective date. Do not let unrelated old conflicts block this write.
        $periodSql='SELECT DISTINCT period_from,period_to FROM payroll_authorized_gross WHERE agency_id=? AND period_from>=?';
        $periodParams=[$aid,$from];
        if($effectiveFrom!==null){$periodSql.=' AND period_to>=?';$periodParams[]=$effectiveFrom;}
        $q=$pdo->prepare($periodSql.' ORDER BY period_from LIMIT 25');
        $q->execute($periodParams);$periods=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($periods)>24)throw new AuthException(409,'تعداد دوره‌های تاریخی نیازمند بازبینی مستقل است.','DATED_PAYROLL_PERIOD_REVIEW_REQUIRED');
        $result=[];
        foreach($periods as $period){
            $plans=self::periodPlan($uid,$aid,$period['period_from'],$period['period_to']);
            self::retire($pdo,$uid,$aid,$period['period_from'],$period['period_to'],$plans,'محاسبه خودکار تاریخ‌دار پس از تغییر مؤثر خدمت؛ مطابق سیاست تأییدشده شرکت');
            foreach($plans as $plan)$result[]=['driverId'=>$plan['driverId'],'from'=>$period['period_from'],'to'=>$period['period_to'],'grossRials'=>$plan['grossRials'],'netRials'=>$plan['netRials']];
        }
        return $result;
    }
}
