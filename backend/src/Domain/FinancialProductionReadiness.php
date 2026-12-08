<?php
declare(strict_types=1);
namespace ServiceYar\Domain;

use PDO;

/** Read-only structural preflight; never implies data reconciliation or migration execution. */
final class FinancialProductionReadiness
{
    private const REQUIRED=[
        'school_service_change_events'=>['id','agency_id'],
        'school_service_identity_periods'=>['id','agency_id','student_id','service_id','driver_id','vehicle_id','effective_from','effective_to'],
        'school_service_change_adjustments'=>['id','agency_id'],
        'service_student_temporary_drivers'=>['id','agency_id'],
        'service_driver_transitions'=>['old_last_service_date'],
        'service_assignment_effective_dates'=>['service_id','student_id','effective_from','effective_to'],
        'vehicle_class_changes'=>['id','agency_id','decision_snapshot'],
        'vehicle_class_rate_periods'=>['id','agency_id','effective_date','old_monthly_irr','new_monthly_irr','applied_at'],
        'vehicle_class_contract_appendices'=>['id'],
        'vehicle_class_debt_adjustments'=>['id'],
        'student_discounts'=>['id','status'],
        'student_discount_audit_logs'=>['id'],
        'student_discount_financial_effects'=>['id'],
        'student_discount_contract_appendices'=>['id'],
        'financial_reconstruction_runs'=>['id','agency_id','source_type','status','options_json','preview_json'],
        'financial_reconstruction_lines'=>['id','run_id','agency_id','effective_from','effective_to','parent_delta_irr','payroll_gross_irr','evidence_json'],
        'financial_reconstruction_contract_amendments'=>['id','run_id','change_snapshot'],
        'financial_reconstruction_student_debt_adjustments'=>['id','run_id','amount_irr'],
        'financial_reconstruction_invoice_adjustments'=>['id','run_id','amount_irr'],
        'financial_reconstruction_payroll_adjustments'=>['id','run_id','gross_irr'],
        'financial_reconstruction_audit'=>['id','run_id','action'],
        'financial_reconstruction_finalized_payroll_deltas'=>['id','run_id','document_id','net_delta_irr'],
        'payroll_approved_deduction_policies'=>['id','line_fingerprint','rates_json'],
        'historical_assignment_tariff_archives'=>['id','sheet_json','evidence_hash'],
        'finalized_payroll_adjustment_settlements'=>['id','adjustment_id','amount_irr'],
        'historical_distance_batches'=>['id','request_hash','preview_hash','result_json'],
    ];

    public static function inspect(PDO $pdo):array
    {
        $q=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()");
        $columns=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$columns[$r['TABLE_NAME']][$r['COLUMN_NAME']]=true;
        $missing=[];
        foreach(self::REQUIRED as $table=>$fields){
            if(!isset($columns[$table])){$missing[$table]=['missing_table'];continue;}
            $absent=array_values(array_filter($fields,static fn($field)=>!isset($columns[$table][$field])));
            if($absent)$missing[$table]=$absent;
        }
        $enabled=filter_var($_ENV['SERVICEYAR_FINANCIAL_RECONSTRUCTION']??(getenv('SERVICEYAR_FINANCIAL_RECONSTRUCTION')?:'0'),FILTER_VALIDATE_BOOLEAN);
        return ['schemaReady'=>!$missing,'enabled'=>$enabled,'ready'=>!$missing&&$enabled,'missing'=>$missing];
    }
}
