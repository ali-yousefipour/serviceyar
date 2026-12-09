<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Auth\AuthException;

/** Calculation from the 1405 school transport workbook, amounts in IRR. */
final class SchoolServiceStatement
{
    /** Match the original Excel tariff table by class, distance and region. */
    public static function fromSchoolTariff(string $vehicleClass,mixed $distanceKm,string $region,int $serviceDays=30): array
    {
        $raw=SchoolStatement::calculate([
            'vehicleClass'=>$vehicleClass,'distanceKm'=>$distanceKm,
            'region'=>$region,'days'=>$serviceDays
        ])['amounts'];
        $r=array_map('floatval',$raw);
        return [
            'base_fee'=>$r['base'],'driver_fee'=>$r['work'],
            'oversight_3pct'=>$r['management'],
            'municipality_2_75pct'=>$r['municipality'],
            'municipality_vat_10pct'=>$r['vat'],
            'road_police_0_25pct'=>$r['police'],
            'education_1pct'=>$r['coordination'],
            'company_7pct'=>$r['company'],
            'statement_excluding_certificate_insurance'=>$r['statement'],
            'certificate_fee'=>$r['qualification'],
            'insurance_fee'=>$r['insurance'],
            'parent_total'=>$r['parent'],
            'service_days'=>$serviceDays,'nominal_days'=>30,
            'source'=>'school-workbook-rates-1405'
        ];
    }

    public static function fromWorkbookRate(string $baseFee, int $serviceDays, bool $certificate = true, bool $insured = true): array
    {
        if (!is_numeric($baseFee) || !is_finite((float)$baseFee) || (float)$baseFee<0 || (float)$baseFee>1000000000000 || $serviceDays<0 || $serviceDays>30) {
            throw new AuthException(422,'مبلغ پایه یا تعداد روزهای خدمت نامعتبر است.','VALIDATION_ERROR');
        }
        $fee=(float)$baseFee*$serviceDays/30;
        $certificateFee=($certificate&&$fee>0)?115741.0:0.0;
        $insuranceFee=$insured?($fee*1.11+$certificateFee)*0.078:0.0;
        return self::calculate((string)$fee,(string)$certificateFee,(string)$insuranceFee)
            +['base_fee'=>(float)$baseFee,'service_days'=>$serviceDays,'nominal_days'=>30];
    }
    /** Source-backed, read-only preview; imported fees are not settled transactions. */
    public static function importedReport(int $userId, int $agencyId, string $period = 'Mehr', ?string $from = null, ?string $to = null): array
    {
        Authorization::requirePermission($userId, 'finance.view');
        Authorization::requireAgencyAccess($userId, $agencyId);
        if ($period !== 'Mehr') throw new AuthException(422,'برای این دوره اطلاعات صورت‌وضعیت وارد نشده است.','VALIDATION_ERROR');
        if (($from===null)!==($to===null) || ($from!==null && (!OperationsService::validDate($from) || !OperationsService::validDate($to) || $from>$to))) {
            throw new AuthException(422,'بازه دریافت معتبر نیست.','VALIDATION_ERROR');
        }
        $pdo=Connection::get();
        $params=['agency'=>$agencyId,'match_agency'=>$agencyId,'period'=>$period];
        // Preserve each imported source row exactly once. A non-unique national
        // code is not evidence of a specific current student or receipt.
        $joins=" LEFT JOIN (SELECT national_code,MIN(id) id,COUNT(*) match_count FROM students
            WHERE agency_id=:match_agency GROUP BY national_code) m ON m.national_code=f.student_national_code";
        $student="CASE WHEN m.match_count=1 THEN m.id ELSE NULL END";
        $received='NULL';$remaining='NULL';
        if($from!==null){
            $joins.=" LEFT JOIN (SELECT i.party_id,SUM(p.amount) received
                FROM payments p JOIN invoices i ON i.id=p.invoice_id AND i.agency_id=p.agency_id
                WHERE p.agency_id=:receipt_agency AND i.party_type='student' AND p.payment_date BETWEEN :receipt_from AND :receipt_to
                GROUP BY i.party_id) cash ON cash.party_id=m.id AND m.match_count=1";
            $params+=['receipt_agency'=>$agencyId,'receipt_from'=>$from,'receipt_to'=>$to];
            $received='COALESCE(cash.received,0)';$remaining="(COALESCE(f.parent_total,0)-$received)";
        }
        $fields=['driver_fee','oversight_fee','municipality_fee','municipality_vat','road_police_fee','education_fee','company_fee','certificate_fee','insurance_fee','parent_total','statement_total'];
        $groupFields=['driver_fee','oversight_fee','education_fee','company_fee','statement_total','parent_total'];
        $name="COALESCE(NULLIF(TRIM(f.driver_name),''),'راننده نامشخص')";
        $groupKey="CASE WHEN f.driver_id IS NOT NULL THEN CONCAT('id:',f.driver_id) ELSE CONCAT('name:',$name) END";
        $select=['f.*',"$student AS student_id","$received AS received","$remaining AS remaining",
            'CASE WHEN f.service_days>0 THEN CAST(COALESCE(f.driver_fee,0)*30/f.service_days AS DECIMAL(38,8)) ELSE 0 END AS reference_monthly_rate',
            '(COALESCE(f.oversight_fee,0)+COALESCE(f.municipality_fee,0)+COALESCE(f.municipality_vat,0)+COALESCE(f.road_police_fee,0)+COALESCE(f.education_fee,0)+COALESCE(f.company_fee,0)) AS statutory_shares_total',
            "$groupKey AS __driver_group","$name AS __driver_name",'COUNT(*) OVER () AS __student_count',
            "COUNT($student) OVER () AS __matched_students",
            'SUM(CASE WHEN m.match_count>1 THEN 1 ELSE 0 END) OVER () AS __ambiguous_students',
            "COUNT(*) OVER (PARTITION BY $groupKey) AS __group_students",
            "SUM($received) OVER () AS __received","SUM($remaining) OVER () AS __remaining",
            "SUM($received) OVER (PARTITION BY $groupKey) AS __group_received",
            "SUM($remaining) OVER (PARTITION BY $groupKey) AS __group_remaining",
            'ROUND(SUM(COALESCE(f.statement_total,0)-COALESCE(f.driver_fee,0)-COALESCE(f.oversight_fee,0)-COALESCE(f.education_fee,0)-COALESCE(f.company_fee,0)) OVER (),2) AS __formula_difference'];
        foreach($fields as $field)$select[]="SUM(COALESCE(f.$field,0)) OVER () AS __total_$field";
        foreach($groupFields as $field)$select[]="SUM(COALESCE(f.$field,0)) OVER (PARTITION BY $groupKey) AS __group_$field";
        // Exact DECIMAL aggregation in one database statement: no PHP floating
        // point, repeated queries per student or duplicated historical amounts.
        $query=$pdo->prepare('SELECT '.implode(',',$select).' FROM school_service_import_fees f'.$joins.
            " WHERE f.agency_id=:agency AND f.academic_year='1405-1406' AND f.period=:period ORDER BY f.driver_name,f.student_name");
        $query->execute($params);
        $totals=array_fill_keys($fields,'0.00')+['student_count'=>0,'matched_students'=>0,'ambiguous_students'=>0,'received'=>$from===null?null:'0.00','remaining'=>$from===null?null:'0.00','formula_difference'=>'0.00'];
        $byDriver=[];$items=[];$first=true;
        while($row=$query->fetch(\PDO::FETCH_ASSOC)){
            if($first){
                foreach($fields as $field)$totals[$field]=(string)$row['__total_'.$field];
                foreach(['student_count','matched_students','ambiguous_students'] as $field)$totals[$field]=(int)$row['__'.$field];
                foreach(['received','remaining','formula_difference'] as $field)$totals[$field]=$row['__'.$field]===null?null:(string)$row['__'.$field];
                $first=false;
            }
            $driver=(string)$row['__driver_group'];
            if(!isset($byDriver[$driver])){
                $group=['driver'=>(string)$row['__driver_name'],'driver_id'=>$row['driver_id'],'students'=>(int)$row['__group_students']];
                foreach([...$groupFields,'received','remaining'] as $field)$group[$field]=$row['__group_'.$field]===null?null:(string)$row['__group_'.$field];
                $byDriver[$driver]=$group;
            }
            foreach(array_keys($row) as $field)if(str_starts_with($field,'__'))unset($row[$field]);
            $items[]=$row;
        }
        return ['period'=>$period,'academicYear'=>'1405-1406','source'=>'workbook','isActualPayment'=>false,'receiptScope'=>$from===null?null:['from'=>$from,'to'=>$to,'source'=>'registered_invoice_payments_only'],'totals'=>$totals,'drivers'=>array_values($byDriver),'items'=>$items];
    }

    public static function calculate(string $driverFee, string $certificateFee = '0', string $insuranceFee = '0'): array
    {
        foreach ([$driverFee, $certificateFee, $insuranceFee] as $value) {
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
                throw new \InvalidArgumentException('Invalid nonnegative amount');
            }
        }
        $fee=(float)$driverFee;
        $oversight=$fee*0.03;
        $municipality=$fee*0.0275;
        $roadPolice=$fee*0.0025;
        $municipalityVat=$municipality*0.10;
        $education=$fee*0.01;
        $company=$fee*0.07;
        $statement=$fee+$oversight+$education+$company;
        $parentDue=$statement+(float)$certificateFee+(float)$insuranceFee;
        return [
            'driver_fee'=>$fee,'oversight_3pct'=>$oversight,
            'municipality_2_75pct'=>$municipality,'road_police_0_25pct'=>$roadPolice,
            'municipality_vat_10pct'=>$municipalityVat,'education_1pct'=>$education,
            'company_7pct'=>$company,'statement_excluding_certificate_insurance'=>$statement,
            'certificate_fee'=>(float)$certificateFee,'insurance_fee'=>(float)$insuranceFee,
            'parent_total'=>$parentDue,
        ];
    }
}
