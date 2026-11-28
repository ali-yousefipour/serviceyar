<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Auth\AuthException;

/**
 * Read-only payroll preflight using the exact payroll rules and permissions.
 * Existing payroll records and approved documents are never modified.
 */
final class PayrollHealthCheck
{
    public static function report(int $userId,int $agencyId,array $query): array
    {
        $query['calculationMode']='assignment_estimate';
        try {
            $estimate=OperationsService::payroll($userId,$agencyId,$query);
            return ['ready'=>true,'summary'=>['blocking'=>0,'services'=>0,'students'=>0],
                'groups'=>[],'conflicts'=>[],'period'=>[
                    'from'=>$estimate['from'],'to'=>$estimate['to']],
                'message'=>'اطلاعات موردنیاز برآورد این دوره معتبر است؛ تأیید کارکرد واقعی همچنان ضروری است.'];
        } catch (AuthException $e) {
            if ($e->status!==409 || $e->codeName!=='DRIVER_BASE_MONTHLY_REQUIRED' ||
                !is_array($e->context['conflicts']??null)) throw $e;
            $conflicts=$e->context['conflicts'];
            $groups=PayrollDataHealth::groups($conflicts);
            return ['ready'=>false,'summary'=>[
                'blocking'=>count($conflicts),'services'=>count($groups),
                'students'=>count(array_unique(array_map(
                    static fn(array $c): int=>(int)($c['studentId']??0),$conflicts)))
                ],'groups'=>$groups,'conflicts'=>$conflicts,
                'period'=>$e->context['period']??null,
                'message'=>'برای این دوره داده‌های نیازمند اصلاح یا تأیید تاریخی وجود دارد.'];
        }
    }
}
